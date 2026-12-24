<?php

declare(strict_types=1);

use enzolarosa\MqttBroadcast\Events\AlertTriggered;
use enzolarosa\MqttBroadcast\Models\BrokerProcess;
use enzolarosa\MqttBroadcast\Models\FailedMqttJob;
use enzolarosa\MqttBroadcast\Support\AlertMonitor;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Sleep;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['mqtt-broadcast.env' => 'local', 'mqtt-broadcast.alerts.silent.default' => ['machines/+/status' => 5]]);
    $this->freezeSecond();
    $this->process = BrokerProcess::factory()->create([
        'connection' => 'default', 'working' => true, 'started_at' => now()->subHour(), 'last_heartbeat_at' => now(),
    ]);

    $this->alerts = [];
    Event::listen(AlertTriggered::class, function (AlertTriggered $event) {
        $this->alerts[] = [$event->problems, $event->recovered];
    });

    // One minute later, with a heartbeat unless the process is stopped
    $this->check = function (bool $heartbeat = true) {
        $this->travel(1)->minutes();

        if ($heartbeat) {
            $this->process->update(['last_heartbeat_at' => now()]);
        }

        $this->artisan('mqtt-broadcast:alert')->assertExitCode(0);

        return $this->alerts;
    };
    $this->message = fn (string $topic, int $minutesAgo) => DB::table('mqtt_topics')->updateOrInsert(
        ['connection' => 'default', 'topic' => $topic],
        ['last_message_at' => now()->subMinutes($minutesAgo)]
    );
});

test('a lost connection alerts once, and once more when it is back', function () {
    ($this->check)();
    $this->process->update(['last_heartbeat_at' => now()->subMinutes(5)]);

    expect(($this->check)(false))->toBe([])
        ->and(($this->check)(false))->toBe([[['default is not receiving messages.'], []]])
        ->and(($this->check)(false))->toHaveCount(1)
        ->and(($this->check)())->toHaveCount(2)
        ->and($this->alerts[1])->toBe([[], ['default is receiving messages again.']])
        ->and(($this->check)())->toHaveCount(2);
});

test('a short restart does not alert', function () {
    $this->process->delete();
    ($this->check)(false);
    $this->process = BrokerProcess::factory()->create(['connection' => 'default', 'working' => true, 'started_at' => now(), 'last_heartbeat_at' => now()]);
    ($this->check)();

    expect(($this->check)())->toBe([]);
});

test('two servers that check in the same minute do not confirm the problem of each other', function () {
    $this->process->delete();
    ($this->check)(false);
    $this->artisan('mqtt-broadcast:alert');

    expect($this->alerts)->toBe([]);
});

test('a silent topic alerts once, and once more when it is back', function () {
    ($this->message)('machines/1/status', 10);
    ($this->message)('machines/2/status', 0);
    ($this->message)('removed/filter', 60);

    ($this->check)();
    expect(($this->check)())->toHaveCount(1)
        ->and($this->alerts[0][0])->toHaveCount(1)
        ->and($this->alerts[0][0][0])->toStartWith('machines/1/status on default has been silent since')
        ->and(($this->check)())->toHaveCount(1);

    ($this->message)('machines/1/status', 0);
    expect(($this->check)()[1])->toBe([[], ['machines/1/status on default has messages again.']]);
});

test('topics are not silent while nobody listens', function () {
    ($this->message)('machines/1/status', 60);
    $this->process->update(['working' => false]);
    ($this->check)();
    expect(($this->check)())->toBe([]);

    // The time of the pause does not count
    $this->process->update(['working' => true, 'started_at' => now()]);
    ($this->check)();
    expect(($this->check)())->toBe([]);

    $this->travel(5)->minutes();
    ($this->check)();
    expect(($this->check)())->toHaveCount(1);
});

test('a lost connection does not make its topics recover', function () {
    ($this->message)('machines/1/status', 10);
    ($this->check)();
    ($this->check)();

    $this->process->update(['last_heartbeat_at' => now()->subMinutes(5)]);
    ($this->check)(false);

    expect(($this->check)(false))->toHaveCount(2)
        ->and($this->alerts[1])->toBe([['default is not receiving messages.'], []]);
});

test('failed messages alert once until no more of them fail', function () {
    $fail = fn () => FailedMqttJob::create(['broker' => 'default', 'topic' => 'a', 'message' => 'x', 'exception' => 'x', 'failed_at' => now()]);
    $fail();
    ($this->check)();
    $fail();

    expect(($this->check)())->toBe([[['2 messages could not be published on default.'], []]]);

    $this->travel(20)->minutes();
    expect(($this->check)())->toHaveCount(1);

    $fail();
    ($this->check)();
    expect(($this->check)())->toHaveCount(2);
});

test('it sends mail and Slack messages', function () {
    config(['app.name' => 'Plant', 'mqtt-broadcast.alerts.mail' => 'a@example.com, b@example.com', 'mqtt-broadcast.alerts.slack' => 'https://hooks.example.com/x', 'mail.default' => 'array']);
    Http::fake();

    app(AlertMonitor::class)->send(['<!channel> on default has been silent.', 'Second.']);

    $mail = Mail::mailer('array')->getSymfonyTransport()->messages()->sole()->getOriginalMessage();

    expect($mail->getSubject())->toBe('Plant: <!channel> on default has been silent. (and 1 more)')
        ->and(array_map(fn ($address) => $address->getAddress(), $mail->getTo()))->toBe(['a@example.com', 'b@example.com'])
        ->and($mail->getTextBody())->toContain('Second.')->toContain('/mqtt-broadcast');
    Http::assertSent(fn (Request $request) => str_contains($request['text'], '&lt;!channel&gt;') && str_contains($request['text'], '*Plant*'));
});

test('a channel that fails does not stop the others', function () {
    config(['mqtt-broadcast.alerts.slack' => 'https://hooks.example.com/x']);
    Sleep::fake();
    Exceptions::fake();
    Http::fake(['*' => Http::response(status: 500)]);

    $this->artisan('mqtt-broadcast:alert', ['--test' => true])->assertExitCode(0);

    expect($this->alerts)->toBe([[['This is a test alert.'], []]]);
    Http::assertSentCount(3);
    Exceptions::assertReportedCount(1);
});

test('the check is scheduled once, and only when somebody receives the alerts', function (array $alerts, bool $listener, int $count) {
    config(['mqtt-broadcast.alerts' => $alerts]);
    Event::forget(AlertTriggered::class);

    if ($listener) {
        Event::listen(AlertTriggered::class, fn () => null);
    }

    $this->app->forgetInstance(Schedule::class);
    $commands = collect($this->app->make(Schedule::class)->events())->filter(fn ($event) => str_contains((string) $event->command, 'mqtt-broadcast:alert'));

    expect($commands)->toHaveCount($count);
})->with([
    'nothing' => [['mail' => null, 'slack' => null, 'silent' => []], false, 0],
    'mail' => [['mail' => 'a@example.com'], false, 1],
    'event listener' => [['mail' => null], true, 1],
]);
