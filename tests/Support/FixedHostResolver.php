<?php

namespace Tests\Support;

use ClarionApp\PlaidIntegration\Logos\HostResolver;
use Closure;
use RuntimeException;

/**
 * The first of the two seams the logo tests bind (research R13): host names
 * resolve to the addresses the test chose, so no test needs the internet and
 * refusal tests can resolve a name to a private or mixed list. It records
 * every lookup. It defines nothing of the fetch itself.
 *
 * $before runs on each lookup (a test uses it to change state while a job is
 * "on the network"); $throws makes the lookup fail with an unexpected error.
 */
final class FixedHostResolver implements HostResolver
{
    /** @var list<string> every host asked about, in order */
    public array $lookups = [];

    /**
     * @param array<string, list<string>> $map
     */
    public function __construct(
        private array $map,
        private ?Closure $before = null,
        private bool $throws = false,
    ) {
    }

    public function resolve(string $host): array
    {
        $this->lookups[] = $host;

        if ($this->before !== null) {
            ($this->before)($host);
        }
        if ($this->throws) {
            throw new RuntimeException('resolver failed unexpectedly for '.$host);
        }

        return $this->map[$host] ?? [];
    }

    public function lookupsOf(string $host): int
    {
        return count(array_filter($this->lookups, fn (string $h) => $h === $host));
    }

    /** @param list<string> $ips */
    public function map(string $host, array $ips): self
    {
        $this->map[$host] = $ips;

        return $this;
    }

    public function beforeAnswering(?Closure $callback): self
    {
        $this->before = $callback;

        return $this;
    }

    public function throwing(bool $throws = true): self
    {
        $this->throws = $throws;

        return $this;
    }
}
