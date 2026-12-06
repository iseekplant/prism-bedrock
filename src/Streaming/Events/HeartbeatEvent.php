<?php

declare(strict_types=1);

namespace Prism\Bedrock\Streaming\Events;

use Prism\Prism\Enums\StreamEventType;
use Prism\Prism\Streaming\Events\StreamEvent;

/**
 * Emitted on every iteration of the Converse stream so consumers can tell the stream is alive.
 *
 * Prism's StreamEventType enum is closed and has no heartbeat case, so type() reports the
 * generic ProviderToolEvent type while eventKey() identifies the event as "heartbeat".
 */
readonly class HeartbeatEvent extends StreamEvent
{
    public function type(): StreamEventType
    {
        return StreamEventType::ProviderToolEvent;
    }

    public function eventKey(): string
    {
        return 'heartbeat';
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'timestamp' => $this->timestamp,
        ];
    }
}
