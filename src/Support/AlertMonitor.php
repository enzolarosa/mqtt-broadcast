<?php

declare(strict_types=1);

namespace enzolarosa\MqttBroadcast\Support;

use enzolarosa\MqttBroadcast\Events\AlertTriggered;
use enzolarosa\MqttBroadcast\Models\BrokerProcess;
use enzolarosa\MqttBroadcast\Models\FailedMqttJob;
use enzolarosa\MqttBroadcast\Repositories\BrokerRepository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Finds problems and tells about each of them once, when it starts and when it is over.
 *
 * @phpstan-type Problem array{connection: string, problem: string, recovered: ?string, silent: bool}
 */
class AlertMonitor
{
    protected const CACHE_KEY = 'mqtt-broadcast:alerts';

    /**
     * Seconds that a problem must last, so that a deploy does not cause an alert.
     */
    protected const CONFIRM_AFTER = 50;

    /**
     * Minutes without a new failure after which failed messages can cause an alert again.
     */
    protected const FAILED_WINDOW = 15;

    public function __construct(protected BrokerRepository $brokers) {}

    public function check(): void
    {
        // Several servers can run the scheduler
        Cache::lock(self::CACHE_KEY.':lock', 60)->get(function () {
            $known = Cache::get(self::CACHE_KEY, []);
            $states = $this->brokers->connectionStates();
            $current = [...$this->down(), ...$this->failed(), ...$this->silent($states)];
            $problems = $recovered = [];

            foreach ($current as $key => $problem) {
                $since = $known[$key]['since'] ?? now()->getTimestamp();
                $alerted = $known[$key]['alerted'] ?? false;

                if (! $alerted && now()->getTimestamp() - $since >= self::CONFIRM_AFTER) {
                    $problems[] = $problem['problem'];
                    $alerted = true;
                }

                $current[$key] = [...$problem, 'since' => $since, 'alerted' => $alerted];
            }

            foreach (array_diff_key($known, $current) as $key => $problem) {
                if ($problem['silent'] && $states->get($problem['connection']) !== 'running') {
                    // Nobody listens, so nobody knows whether the topic is still silent
                    $current[$key] = $problem;
                } elseif ($problem['alerted'] && $problem['recovered'] !== null) {
                    $recovered[] = $problem['recovered'];
                }
            }

            Cache::forever(self::CACHE_KEY, $current);

            if ($problems !== [] || $recovered !== []) {
                $this->send($problems, $recovered);
            }
        });
    }

    /**
     * @param  list<string>  $problems
     * @param  list<string>  $recovered
     */
    public function send(array $problems, array $recovered = []): void
    {
        $lines = [...$problems, ...$recovered];
        $subject = config('app.name').': '.$lines[0].(count($lines) > 1 ? ' (and '.(count($lines) - 1).' more)' : '');
        $text = implode("\n", [...$lines, '', route('mqtt-broadcast.dashboard')]);

        // One channel that fails must not stop the others
        if ($addresses = array_filter(array_map(trim(...), explode(',', (string) config('mqtt-broadcast.alerts.mail'))))) {
            rescue(fn () => retry(3, fn () => Mail::raw($text, fn ($message) => $message->to($addresses)->subject($subject)), 1000));
        }

        if ($webhook = config('mqtt-broadcast.alerts.slack')) {
            // Topics come from devices, and Slack would act on something like <!channel>
            $escaped = str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);

            rescue(fn () => Http::timeout(5)->retry(3, 1000)->post($webhook, ['text' => '*'.config('app.name')."*\n".$escaped]));
        }

        AlertTriggered::dispatch($problems, $recovered);
    }

    /**
     * @return array<string, Problem>
     */
    protected function down(): array
    {
        return $this->brokers->downConnections()
            ->mapWithKeys(fn (string $connection) => ["down:{$connection}" => [
                'connection' => $connection,
                'problem' => "{$connection} is not receiving messages.",
                'recovered' => "{$connection} is receiving messages again.",
                'silent' => false,
            ]])
            ->all();
    }

    /**
     * @return array<string, Problem>
     */
    protected function failed(): array
    {
        return FailedMqttJob::query()
            ->where('failed_at', '>=', now()->subMinutes(self::FAILED_WINDOW))
            ->whereNull('retried_at')
            ->toBase()
            ->selectRaw('broker, count(*) as total')
            ->groupBy('broker')
            ->pluck('total', 'broker')
            ->mapWithKeys(fn (int|string $total, string $connection) => ["failed:{$connection}" => [
                'connection' => $connection,
                'problem' => "{$total} ".Str::plural('message', (int) $total)." could not be published on {$connection}.",
                'recovered' => null,
                'silent' => false,
            ]])
            ->all();
    }

    /**
     * @param  Collection<string, string>  $states
     * @return array<string, Problem>
     */
    protected function silent(Collection $states): array
    {
        $problems = [];

        foreach (config('mqtt-broadcast.alerts.silent', []) as $connection => $filters) {
            // A lost connection has its own alert, and would silence every topic
            if ($filters === [] || $states->get($connection) !== 'running') {
                continue;
            }

            $watch = new TopicWatch($connection);
            $listeningSince = $this->brokers->all()
                ->filter(fn (BrokerProcess $process) => $process->connection === $connection && $process->state() === 'running')
                ->min('started_at');

            $topics = DB::table('mqtt_topics')
                ->where('connection', $connection)
                ->where('last_message_at', '<', now()->subMinutes(min($filters)))
                ->orderBy('topic')
                ->pluck('last_message_at', 'topic');

            foreach ($topics as $topic => $lastMessageAt) {
                $filter = $watch->filterFor((string) $topic);

                // Rows of a filter that was removed from the config stay behind
                if ($filter === null) {
                    continue;
                }

                $limit = now()->subMinutes((int) $filters[$filter]);

                if ($limit->lte($lastMessageAt) || $limit->lte($listeningSince)) {
                    continue;
                }

                $problems["silent:{$connection}:{$topic}"] = [
                    'connection' => $connection,
                    'problem' => "{$topic} on {$connection} has been silent since ".Carbon::parse($lastMessageAt)->format('Y-m-d H:i').'.',
                    'recovered' => "{$topic} on {$connection} has messages again.",
                    'silent' => true,
                ];
            }
        }

        return $problems;
    }
}
