<?php

namespace Tests\Support;

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Illuminate\Contracts\Container\Container;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\Process\Process;

/**
 * A real PHP built-in web server on a free local port, standing in for Plaid
 * (adapted from telegram-integration-backend's AgentEndpointServer). It answers
 * as tests/Support/bin/plaid-stand-in.php says, driven by a JSON control file,
 * so the package's real Guzzle client meets real 4xx/5xx bodies, a real
 * timeout and a real refused connection (CLAUDE.md: external error text comes
 * from the real client's real failure path).
 *
 * bind() puts a real Guzzle client (default curl handler) in the container.
 * Its only addition is a middleware that sends the request the PlaidClient
 * built for https://sandbox.plaid.com (or production) to this server instead,
 * keeping the path and body, and recording the original host in the
 * X-Plaid-Original-Host header.
 *
 * Stop it in tearDown (Tests\TestCase::startPlaidStandIn() does).
 */
final class PlaidStandInServer
{
    private function __construct(
        public readonly int $port,
        private ?Process $process,
        private string $controlPath,
        private string $logPath,
    ) {
    }

    public static function start(): self
    {
        $port = self::freePort();
        $controlPath = tempnam(sys_get_temp_dir(), 'plaid-standin-control-');
        $logPath = tempnam(sys_get_temp_dir(), 'plaid-standin-log-');
        file_put_contents($controlPath, json_encode([['mode' => 'ok_json']]));

        $process = new Process(
            [PHP_BINARY, '-S', '127.0.0.1:'.$port, __DIR__.'/bin/plaid-stand-in.php'],
            null,
            [
                'PHP_CLI_SERVER_WORKERS' => '4',
                'PLAID_STANDIN_CONTROL'  => $controlPath,
                'PLAID_STANDIN_LOG'      => $logPath,
            ],
        );
        $process->start();

        $server = new self($port, $process, $controlPath, $logPath);
        $server->waitUntilListening();

        return $server;
    }

    /**
     * Choose how the next requests are answered: each request takes the first
     * behaviour; the last one keeps answering every later request.
     *
     * @param array{mode: string} ...$behaviours
     */
    public function script(array ...$behaviours): self
    {
        file_put_contents($this->controlPath, json_encode(array_values($behaviours)), LOCK_EX);

        return $this;
    }

    /**
     * Choose how the next requests to one path are answered, keeping the
     * behaviours already set for other paths. Each key of the control file
     * has its own list (the last behaviour is kept). When the control file
     * is still the list form (script() or the default), that list becomes
     * the "*" entry, so it keeps answering every path without its own key.
     *
     * @param array{mode: string} ...$behaviours
     */
    public function scriptFor(string $path, array ...$behaviours): self
    {
        $current = json_decode((string) file_get_contents($this->controlPath), true);
        $keyed = is_array($current) && $current !== [] && !array_is_list($current) ? $current : ['*' => is_array($current) && $current !== [] ? $current : [['mode' => 'ok_json']]];
        $keyed[$path] = array_values($behaviours);

        file_put_contents($this->controlPath, json_encode($keyed), LOCK_EX);

        return $this;
    }

    public function url(): string
    {
        return 'http://127.0.0.1:'.$this->port;
    }

    /**
     * Bind a real Guzzle client that talks to this server.
     *
     * The client's default timeout is short so sleep_past_timeout is a real
     * timeout; the PlaidClient must not override a bound client's timeout.
     */
    public function bind(Container $app, float $timeoutSeconds = 1.0, array $clientOptions = []): void
    {
        self::bindTo($app, $this->port, $timeoutSeconds, $clientOptions);
    }

    /** Bind a real Guzzle client aimed at a local port nothing listens on. */
    public static function bindRefused(Container $app): void
    {
        self::bindTo($app, self::freePort(), 1.0);
    }

    /** @return list<array{path: string, host: string, body: array, mode: string, status: int, response: string, at: float}> */
    public function requests(): array
    {
        clearstatcache(true, $this->logPath);
        $lines = is_file($this->logPath) ? file($this->logPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];

        return array_map(fn (string $line) => json_decode($line, true), $lines ?: []);
    }

    /** The raw body of the last response the server sent, or null. */
    public function lastResponseBody(): ?string
    {
        $all = $this->requests();

        return $all === [] ? null : (string) end($all)['response'];
    }

    /**
     * How many times each statement was asked for through /statements/download,
     * by the statement id Clarion sent.
     *
     * @return array<string, int>
     */
    public function statementDownloads(): array
    {
        $file = $this->controlPath.'.downloads';
        clearstatcache(true, $file);
        $counts = is_file($file) ? json_decode((string) file_get_contents($file), true) : [];

        return is_array($counts) ? array_map('intval', $counts) : [];
    }

    /** Let a download held by `pause_mid_body` send the rest of its body. */
    public function releasePause(): void
    {
        file_put_contents($this->controlPath.'.release', '1');
    }

    /** The exact bytes the stand-in served for a statement (the last time), or '' when it served none. */
    public function downloadedBytes(string $statementId): string
    {
        $file = $this->controlPath.'.bytes.'.sha1($statementId);
        clearstatcache(true, $file);

        return is_file($file) ? (string) file_get_contents($file) : '';
    }

    /**
     * Change what the next /statements/list answers, between calls: add a
     * statement to an account, drop one by its id or change the keys of one.
     *
     * @param array{add?: list<array{account_id: string, statement: array}>, drop?: list<string>, change?: array<string, array>} $changes
     */
    public function changeStatements(array $changes): self
    {
        file_put_contents($this->controlPath.'.statements', json_encode($changes), LOCK_EX);

        return $this;
    }

    public function stop(): void
    {
        if ($this->process !== null) {
            $this->process->stop(0);
            $this->process = null;
        }
        foreach (glob($this->controlPath.'.*') ?: [] as $sidecar) {
            @unlink($sidecar);
        }
        foreach ([$this->controlPath, $this->logPath] as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }

    public function __destruct()
    {
        $this->stop();
    }

    private static function bindTo(Container $app, int $port, float $timeoutSeconds, array $clientOptions = []): void
    {
        $stack = HandlerStack::create();
        $stack->push(Middleware::mapRequest(function (RequestInterface $request) use ($port) {
            $original = $request->getUri()->getHost();

            return $request
                ->withUri($request->getUri()->withScheme('http')->withHost('127.0.0.1')->withPort($port))
                ->withHeader('X-Plaid-Original-Host', $original);
        }), 'plaid-stand-in');

        $app->instance(Client::class, new Client($clientOptions + [
            'handler'         => $stack,
            'timeout'         => $timeoutSeconds,
            'connect_timeout' => $timeoutSeconds,
        ]));
    }

    private function waitUntilListening(): void
    {
        for ($i = 0; $i < 100; $i++) {
            $socket = @fsockopen('127.0.0.1', $this->port, $errno, $error, 0.1);
            if ($socket !== false) {
                fclose($socket);

                return;
            }
            usleep(50_000);
        }

        $this->stop();
        throw new \RuntimeException('The Plaid stand-in server did not start listening.');
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $name = stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr((string) strrchr($name, ':'), 1);
    }
}
