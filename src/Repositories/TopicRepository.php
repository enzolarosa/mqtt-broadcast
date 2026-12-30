<?php

declare(strict_types=1);

namespace enzolarosa\MqttBroadcast\Repositories;

use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The topics that the dashboard shows first, and the ones that it leaves out.
 */
class TopicRepository
{
    /**
     * An MQTT filter with either + or a # at the end. LIKE cannot find out where a + ends in front of a #.
     */
    public const FILTER = '~^(?:(?:[^+#/]*|\+)(?:/(?:[^+#/]*|\+))*|(?:[^+#/]*/)*#)$~D';

    /**
     * @return Collection<int, object{connection: string, topic: string}>
     */
    public function followed(): Collection
    {
        /** @var Collection<int, object{connection: string, topic: string}> */
        return DB::table('mqtt_followed_topics')->orderBy('topic')->orderBy('connection')->get(['connection', 'topic']);
    }

    public function follow(string $connection, string $topic): void
    {
        DB::table('mqtt_followed_topics')->insertOrIgnore(['connection' => $connection, 'topic' => $topic]);
    }

    public function unfollow(string $connection, string $topic): void
    {
        DB::table('mqtt_followed_topics')->where('connection', $connection)->where('topic', $topic)->delete();
    }

    /**
     * @return Collection<int, string>
     */
    public function hidden(): Collection
    {
        return DB::table('mqtt_hidden_topics')->orderBy('filter')->pluck('filter');
    }

    public function hide(string $filter): void
    {
        DB::table('mqtt_hidden_topics')->insertOrIgnore(['filter' => $filter]);
    }

    public function show(string $filter): void
    {
        DB::table('mqtt_hidden_topics')->where('filter', $filter)->delete();
    }

    /**
     * Leave the hidden topics out of a query on a table with a topic column.
     */
    public function withoutHidden(Builder $query): void
    {
        foreach ($this->hidden() as $filter) {
            $query->whereNot(fn (Builder $query) => $this->whereMatches($query, $filter));
        }
    }

    protected function whereMatches(Builder $query, string $filter): void
    {
        // Without a topic the comparison is null, and NOT null would leave the row out
        $topic = "COALESCE(topic, '')";
        $like = "{$topic} LIKE ? ESCAPE '!'";
        $pattern = str_replace(['!', '%', '_', '+'], ['!!', '!%', '!_', '%'], $filter);

        if (str_ends_with($filter, '#')) {
            $query->whereRaw($like, [mb_substr($pattern, 0, -1).'%'])
                // sensors/# includes sensors itself
                ->orWhereRaw("{$topic} = ?", [mb_substr($filter, 0, -2)]);
        } elseif (str_contains($filter, '+')) {
            // With the same number of levels, no % can match more than one
            $query->whereRaw($like, [$pattern])
                ->whereRaw("LENGTH({$topic}) - LENGTH(REPLACE({$topic}, '/', '')) = ?", [mb_substr_count($filter, '/')]);
        } else {
            $query->whereRaw("{$topic} = ?", [$filter]);
        }
    }
}
