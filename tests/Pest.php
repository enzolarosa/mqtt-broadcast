<?php

declare(strict_types=1);

use enzolarosa\MqttBroadcast\Tests\TestCase;

uses(TestCase::class)->in(__DIR__);
uses()->group('integration')->in('Integration');

afterEach(function () {
    Mockery::close();
});
