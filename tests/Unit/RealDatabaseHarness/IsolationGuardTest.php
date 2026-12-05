<?php

namespace Tests\Unit\RealDatabaseHarness;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\RealDatabase\Support\ConnectionSpec;
use Tests\RealDatabase\Support\IsolationGuard;

/**
 * The real-database guard, against a server it cannot reach. It must still
 * refuse, and say that it could not connect rather than blaming tables it
 * never saw.
 */
class IsolationGuardTest extends TestCase
{
    /** A local port nothing listens on: bound, read, then released. */
    private function closedPort(): int
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $this->assertNotFalse($server, "could not open a probe socket: $error");
        $name = stream_socket_get_name($server, false);
        fclose($server);

        return (int) substr((string) strrchr((string) $name, ':'), 1);
    }

    #[Test]
    public function an_unreachable_server_is_refused_as_unreachable_not_as_holding_tables(): void
    {
        $port = $this->closedPort();
        $spec = new ConnectionSpec(
            driver: 'mysql',
            host: '127.0.0.1',
            port: $port,
            database: 'plaid_realdb_probe',
            username: 'root',
            password: 'SENTINEL-GUARD-PASSWORD',
            origin: 'ephemeral',
        );

        $verdict = (new IsolationGuard())->check($spec, 'plaid_realdb_probe');

        $this->assertFalse($verdict->isolated, 'an unreachable server must be refused');
        $this->assertFalse($verdict->checks['schema_is_empty'] ?? true, 'emptiness was not shown, so it must not count as shown');
        $this->assertStringContainsString("127.0.0.1:{$port}/plaid_realdb_probe", $verdict->refusalMessage);
        $this->assertStringContainsString('could not connect', $verdict->refusalMessage);
        $this->assertStringNotContainsString('pre-existing tables', $verdict->refusalMessage);
        $this->assertStringNotContainsString('SENTINEL-GUARD-PASSWORD', $verdict->refusalMessage);
    }
}
