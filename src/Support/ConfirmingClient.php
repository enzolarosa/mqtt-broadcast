<?php

declare(strict_types=1);

namespace enzolarosa\MqttBroadcast\Support;

use Closure;
use PhpMqtt\Client\Message;
use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\MqttClient;

/**
 * Confirms a received message after it was delivered.
 *
 * MqttClient confirms it before, and the broker does not send a confirmed message again.
 */
class ConfirmingClient extends MqttClient
{
    protected ?Closure $confirmation = null;

    /** @var array<int, true> QoS 2 messages that were delivered, and that the broker has not released yet */
    protected array $delivered = [];

    /**
     * Take over the confirmation of the message that is being delivered. Null for QoS 0.
     */
    public function holdConfirmation(): ?Closure
    {
        $confirmation = $this->confirmation;
        $this->confirmation = null;

        return $confirmation;
    }

    protected function handleMessage(Message $message): void
    {
        $id = (int) $message->getMessageId();

        if ($message->getType()->equals(MessageType::PUBLISH_RELEASE())) {
            unset($this->delivered[$id]);
            $this->sendPublishComplete($id);

            return;
        }

        $qos = $message->getQualityOfService();

        if (! $message->getType()->equals(MessageType::PUBLISH()) || $qos === self::QOS_AT_MOST_ONCE) {
            parent::handleMessage($message);

            return;
        }

        if (isset($this->delivered[$id])) {
            $this->sendPublishReceived($id);

            return;
        }

        $this->confirmation = function () use ($id, $qos) {
            if ($qos === self::QOS_AT_LEAST_ONCE) {
                $this->sendPublishAcknowledgement($id);

                return;
            }

            $this->delivered[$id] = true;
            $this->sendPublishReceived($id);
        };

        $this->deliverPublishedMessage($message->getTopic(), $message->getContent(), $qos, $message->getRetained());

        if ($confirm = $this->holdConfirmation()) {
            $confirm();
        }
    }
}
