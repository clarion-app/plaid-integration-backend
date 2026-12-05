<?php

namespace Tests\Support;

use Illuminate\Contracts\Broadcasting\Broadcaster;
use RuntimeException;

/**
 * A broadcasting driver that records what Laravel's real BroadcastEvent hands
 * it (channels, event name, payload), or throws, so a test can prove that a
 * broadcast failure never changes a write's result (CLAUDE.md).
 *
 * Installed by Tests\TestCase::recordBroadcasts(). The package's event and
 * Laravel's broadcast pipeline run unchanged; only the transport at the end
 * is replaced.
 */
final class RecordingBroadcaster implements Broadcaster
{
    /** @var list<array{channels: list<string>, event: string, payload: array}> */
    public array $broadcasts = [];

    public int $attempts = 0;

    public function __construct(private readonly bool $throws = false)
    {
    }

    public function auth($request)
    {
        return true;
    }

    public function validAuthenticationResponse($request, $result)
    {
        return true;
    }

    public function broadcast(array $channels, $event, array $payload = [])
    {
        $this->attempts++;

        if ($this->throws) {
            throw new RuntimeException('The broadcaster is down (test).');
        }

        unset($payload['socket']);

        $this->broadcasts[] = [
            'channels' => array_map(fn ($channel) => (string) $channel, $channels),
            'event'    => (string) $event,
            'payload'  => $payload,
        ];
    }

    /** @return list<array> payloads broadcast as $event */
    public function payloadsFor(string $event): array
    {
        return array_values(array_map(
            fn (array $b) => $b['payload'],
            array_filter($this->broadcasts, fn (array $b) => $b['event'] === $event)
        ));
    }

    public function reset(): void
    {
        $this->broadcasts = [];
        $this->attempts = 0;
    }
}
