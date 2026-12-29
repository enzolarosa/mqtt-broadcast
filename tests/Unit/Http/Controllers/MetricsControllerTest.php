<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->app['env'] = 'local';
    $this->travelTo('2026-01-08 12:00:30');

    receivedMessages(10, 3);
    receivedMessages(60 * 5, 5);
    receivedMessages(3600 * 2, 7);
    receivedMessages(3600 * 24 * 3, 11);
    receivedMessages(10, 100, topic: 'a');
});

test('throughput groups the messages by period', function (string $period, int $points, int $total, int $last) {
    $data = $this->get("/mqtt-broadcast/api/metrics/throughput?period={$period}")->assertOk()->json('data');

    expect($data)->toHaveCount($points)
        ->and(array_sum(array_column($data, 'count')))->toBe($total)
        ->and(end($data)['count'])->toBe($last);
})->with([
    ['hour', 61, 8, 3],
    ['day', 25, 15, 3],
    ['week', 8, 26, 15],
]);

test('summary returns the totals and the busiest minute', function () {
    $this->get('/mqtt-broadcast/api/metrics/summary')
        ->assertOk()
        ->assertJsonPath('data.last_hour.total', 8)
        ->assertJsonPath('data.last_24h.total', 15)
        ->assertJsonPath('data.last_7days.total', 26)
        ->assertJsonPath('data.peak_minute', ['time' => '2026-01-08 11:55:00', 'count' => 5]);
});
