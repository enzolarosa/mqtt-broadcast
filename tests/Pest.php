<?php

declare(strict_types=1);

use enzolarosa\MqttBroadcast\Repositories\MessageCountRepository;
use enzolarosa\MqttBroadcast\Tests\TestCase;

uses(TestCase::class)->in(__DIR__);
uses()->group('integration')->in('Integration');

afterEach(function () {
    Mockery::close();
});

function receivedMessages(int $secondsAgo, int $messages = 1, string $connection = 'default', string $topic = ''): void
{
    $time = now()->subSeconds($secondsAgo)->getTimestamp();

    app(MessageCountRepository::class)->add($connection, $time - $time % ($topic === '' ? 60 : 3600), [$topic => [$messages, $time]]);
}
