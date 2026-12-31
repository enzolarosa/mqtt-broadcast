<?php

declare(strict_types=1);

namespace enzolarosa\MqttBroadcast\Support;

use Closure;
use enzolarosa\MqttBroadcast\MqttBroadcast;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Queue\Events\JobQueueing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Throwable;

/**
 * Hands received messages to the listeners, and keeps them while the queue cannot be reached.
 */
class MessageInbox
{
    /**
     * Bytes of QoS 0 messages to keep. The broker limits the others, because they are not confirmed.
     */
    protected const MAX_BYTES = 10 * 1024 * 1024;

    /** @var list<array{topic: string, message: string, confirm: Closure|null, resent: bool}> */
    protected array $held = [];

    protected int $unconfirmableBytes = 0;

    /**
     * The job that is on its way to the queue.
     */
    protected ?JobQueueing $queueing = null;

    public function __construct(protected string $connection)
    {
        Event::listen(JobQueueing::class, function (JobQueueing $event) {
            $this->queueing = $event;
        });
        Event::listen(JobQueued::class, function () {
            $this->queueing = null;
        });
    }

    /**
     * @param  Closure|null  $confirm  Tells the broker that it does not have to send the message again
     */
    public function receive(string $topic, string $message, ?Closure $confirm): void
    {
        if ($this->held === []) {
            $error = $this->deliver($topic, $message);

            if ($error === null) {
                $confirm && $confirm();

                return;
            }

            report($error);
        }

        if ($confirm === null) {
            if ($this->unconfirmableBytes + mb_strlen($message) > self::MAX_BYTES) {
                return;
            }

            $this->unconfirmableBytes += mb_strlen($message);
        } else {
            $this->forgetResent($topic, $message);
        }

        $this->held[] = ['topic' => $topic, 'message' => $message, 'confirm' => $confirm, 'resent' => false];
    }

    /**
     * Hand over the messages that were kept, if the queue is back.
     */
    public function release(): void
    {
        while ($this->held !== [] && $this->queueAnswers()) {
            $error = $this->deliver($this->held[0]['topic'], $this->held[0]['message']);

            if ($error !== null) {
                // A queue that takes another message is not the problem, for example when this one is too large
                $last = array_key_last($this->held);

                if ($last === 0 || $this->deliver($this->held[$last]['topic'], $this->held[$last]['message']) !== null) {
                    return;
                }

                $this->remove($last);
                $error = $this->deliver($this->held[0]['topic'], $this->held[0]['message']);
                $error && report($error);
            }

            $this->remove(0);
        }
    }

    /**
     * The connection to the broker is new, so messages from the old one can no longer be confirmed.
     *
     * @param  bool  $resends  Whether the broker sends them again
     */
    public function reconnected(bool $resends): void
    {
        foreach ($this->held as $i => $held) {
            if ($held['confirm']) {
                $this->held[$i]['confirm'] = fn () => null;
                $this->held[$i]['resent'] = $resends;
            }
        }
    }

    public function count(): int
    {
        return count($this->held);
    }

    /**
     * @return Throwable|null Why the queue did not take the message
     */
    protected function deliver(string $topic, string $message): ?Throwable
    {
        $this->queueing = null;

        try {
            MqttBroadcast::received($topic, $message, $this->connection);
        } catch (Throwable $e) {
            // @phpstan-ignore if.alwaysFalse (the listener in the constructor sets it)
            if ($this->queueing) {
                return $e;
            }

            // The error of a listener would come back every time
            report($e);
        }

        return null;
    }

    /**
     * Checked first, because the listeners before the one that failed get the message again.
     */
    protected function queueAnswers(): bool
    {
        if (! $this->queueing) {
            return true;
        }

        try {
            Queue::connection($this->queueing->connectionName)->size($this->queueing->queue);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The broker has sent this message again, so the copy from the old connection can go.
     */
    protected function forgetResent(string $topic, string $message): void
    {
        foreach ($this->held as $i => $held) {
            if ($held['resent'] && $held['topic'] === $topic && $held['message'] === $message) {
                array_splice($this->held, $i, 1);

                return;
            }
        }
    }

    protected function remove(int $i): void
    {
        [$held] = array_splice($this->held, $i, 1);

        if ($held['confirm']) {
            $held['confirm']();
        } else {
            $this->unconfirmableBytes -= mb_strlen($held['message']);
        }
    }
}
