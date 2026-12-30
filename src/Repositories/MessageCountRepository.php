<?php

declare(strict_types=1);

namespace enzolarosa\MqttBroadcast\Repositories;

use DateTimeInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The number of received messages, per connection and minute and per topic and hour.
 */
class MessageCountRepository
{
    protected const TABLE = 'mqtt_message_counts';

    /**
     * Add messages to a period.
     *
     * @param  array<array-key, array{int, int}>  $counts  The number and the time of the last message, by topic
     */
    public function add(string $connection, int $period, array $counts): void
    {
        // Several processes write the same rows, and the same order prevents deadlocks
        ksort($counts, SORT_STRING);

        $rows = [];

        foreach ($counts as $topic => [$messages, $lastMessageAt]) {
            $topic = mb_substr((string) $topic, 0, 255);

            $rows[$topic] = [
                'connection' => $connection,
                'topic' => $topic,
                'period' => $this->date($period),
                'messages' => $messages + ($rows[$topic]['messages'] ?? 0),
                'last_message_at' => $this->date($lastMessageAt),
            ];
        }

        $database = DB::connection();
        $new = in_array($database->getDriverName(), ['mysql', 'mariadb'], true) ? 'values(messages)' : 'excluded.messages';
        /** @phpstan-ignore argument.type (contains only the name of the table) */
        $total = new Expression($database->getQueryGrammar()->wrap(self::TABLE.'.messages')." + {$new}");

        $database->transaction(function () use ($rows, $total) {
            foreach (array_chunk($rows, 200) as $chunk) {
                DB::table(self::TABLE)->upsert($chunk, ['connection', 'topic', 'period'], ['messages' => $total, 'last_message_at']);
            }
        }, 3);
    }

    /**
     * @param  10|13|16  $length  Characters of the date to group by: 16 for minutes, 13 for hours and 10 for days
     * @return Collection<array-key, int>
     */
    public function totals(DateTimeInterface $since, int $length): Collection
    {
        $period = $this->period($length);

        return $this->connections($since)
            ->selectRaw("{$period} as period_start, SUM(messages) as total")
            ->groupByRaw($period)
            ->pluck('total', 'period_start')
            ->map(fn (mixed $total) => (int) $total);
    }

    /**
     * The totals of every minute, by connection.
     *
     * @return Collection<array-key, Collection<array-key, mixed>>
     */
    public function perMinute(DateTimeInterface $since): Collection
    {
        return $this->connections($since)
            ->selectRaw("connection, {$this->period(16)} as minute, messages")
            ->get()
            ->groupBy('connection')
            ->map(fn (Collection $rows) => $rows->pluck('messages', 'minute'));
    }

    /**
     * The number of messages since a time, by connection.
     *
     * @return Collection<array-key, int>
     */
    public function perConnection(DateTimeInterface $since): Collection
    {
        return $this->connections($since)
            ->selectRaw('connection, SUM(messages) as total')
            ->groupBy('connection')
            ->pluck('total', 'connection')
            ->map(fn (mixed $total) => (int) $total);
    }

    /**
     * @return Collection<array-key, string> ISO dates by connection
     */
    public function lastMessages(): Collection
    {
        $latest = DB::table(self::TABLE)
            ->where('topic', '')
            ->selectRaw('connection as name, MAX(period) as latest')
            ->groupBy('connection');

        return DB::table(self::TABLE)
            ->joinSub($latest, 'periods', fn (JoinClause $join) => $join->on('connection', 'name')->on('period', 'latest'))
            ->where('topic', '')
            ->pluck('last_message_at', 'connection')
            ->map(fn (string $date) => Carbon::parse($date)->toIso8601String());
    }

    /**
     * @return string|null An ISO date
     */
    public function lastMessage(string $connection, string $topic): ?string
    {
        $date = DB::table(self::TABLE)->where('topic', $topic)->where('connection', $connection)->max('last_message_at');

        return $date === null ? null : Carbon::parse($date)->toIso8601String();
    }

    /**
     * The topics with the most messages.
     *
     * @return Collection<int, object{connection: string, topic: string, total: int|string}>
     */
    public function busiestTopics(DateTimeInterface $since, int $limit, ?TopicRepository $withoutHidden = null): Collection
    {
        /** @var Collection<int, object{connection: string, topic: string, total: int|string}> */
        return DB::table(self::TABLE)
            ->where('topic', '!=', '')
            ->where('period', '>=', $since)
            ->tap(fn (Builder $query) => $withoutHidden?->withoutHidden($query))
            ->selectRaw('connection, topic, SUM(messages) as total')
            ->groupBy('connection', 'topic')
            ->orderByDesc('total')
            ->orderBy('topic')
            ->limit($limit)
            ->get();
    }

    public function deleteBefore(DateTimeInterface $date, int $limit): int
    {
        return DB::table(self::TABLE)->where('period', '<', $date)->orderBy('period')->limit($limit)->delete();
    }

    protected function connections(DateTimeInterface $since): Builder
    {
        return DB::table(self::TABLE)->where('topic', '')->where('period', '>=', $since);
    }

    /**
     * Date functions differ between databases, cutting the text off works on all.
     *
     * @param  10|13|16  $length
     * @return literal-string
     */
    protected function period(int $length): string
    {
        return "SUBSTR(CAST(period AS CHAR(19)), 1, {$length})";
    }

    protected function date(int $timestamp): string
    {
        return Carbon::createFromTimestamp($timestamp, config('app.timezone'))->toDateTimeString();
    }
}
