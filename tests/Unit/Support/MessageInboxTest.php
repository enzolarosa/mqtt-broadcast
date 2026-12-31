<?php

declare(strict_types=1);

use enzolarosa\MqttBroadcast\Events\MqttMessageReceived;
use enzolarosa\MqttBroadcast\Support\MessageInbox;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

beforeEach(function () {
    queueTheMessages();
    $this->confirmed = [];
    $this->inbox = new MessageInbox('default');
    $this->receive = fn (string $message) => $this->inbox->receive('test', $message, function () use ($message) {
        $this->confirmed[] = $message;
    });
});

test('it confirms a message once it is in the queue', function () {
    ($this->receive)('one');
    ($this->receive)('two');
    $this->inbox->release();

    expect($this->confirmed)->toBe([])->and($this->inbox->count())->toBe(2);

    createJobsTable();
    ($this->receive)('three');
    $this->inbox->release();
    ($this->receive)('four');

    expect($this->confirmed)->toBe(['one', 'two', 'three', 'four'])
        ->and(queuedMessages())->toBe($this->confirmed)
        ->and($this->inbox->count())->toBe(0);
});

test('the error of a listener does not hold up messages', function () {
    createJobsTable();
    Event::listen(MqttMessageReceived::class, fn () => throw new RuntimeException('A bug'));

    ($this->receive)('one');

    expect($this->confirmed)->toBe(['one'])->and($this->inbox->count())->toBe(0);
});

test('a message that the queue refuses does not hold up the others', function () {
    createJobsTable();
    DB::statement("create trigger refuse before insert on jobs when new.payload like '%".base64_encode('too large')."%' begin select raise(abort, 'too large'); end");

    ($this->receive)('too large');
    $this->inbox->release();
    expect($this->inbox->count())->toBe(1);

    ($this->receive)('two');
    ($this->receive)('three');
    $this->inbox->release();

    expect($this->inbox->count())->toBe(0)
        ->and(queuedMessages())->toEqualCanonicalizing(['two', 'three'])
        ->and($this->confirmed)->toContain('too large');
});

test('listeners do not get a message again and again while the queue is down', function () {
    $calls = 0;
    Event::forget(MqttMessageReceived::class);
    Event::listen(MqttMessageReceived::class, function () use (&$calls) {
        $calls++;
    });
    queueTheMessages();

    ($this->receive)('one');
    foreach (range(1, 5) as $pass) {
        $this->inbox->release();
    }

    expect($calls)->toBe(1);
});

test('a message that the broker sends again after a new connection is kept once', function (bool $resends, int $kept) {
    ($this->receive)('one');
    $this->inbox->reconnected($resends);
    ($this->receive)('one');
    expect($this->inbox->count())->toBe($kept);

    createJobsTable();
    $this->inbox->release();

    // Only the message of the new connection can be confirmed
    expect($this->confirmed)->toBe(['one'])->and(queuedMessages())->toHaveCount($kept);
})->with([
    'the broker keeps the session' => [true, 1],
    'another message with the same text' => [false, 2],
]);

test('messages without a confirmation are kept up to a limit', function () {
    foreach (range(1, 12) as $i) {
        $this->inbox->receive('test', str_repeat('x', 1024 * 1024), null);
    }

    expect($this->inbox->count())->toBe(10);
});
