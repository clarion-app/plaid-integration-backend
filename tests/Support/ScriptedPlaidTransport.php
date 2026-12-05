<?php

namespace Tests\Support;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Container\Container;
use PHPUnit\Framework\Assert;
use Psr\Http\Message\RequestInterface;
use Throwable;

/**
 * Guzzle MockHandler + history middleware seam for Plaid, following
 * life-log-backend's ScriptedGoogleTransport.
 *
 * It scripts HTTP responses only. The package's real PlaidClient runs and
 * builds every request itself (CLAUDE.md: a test double must not invent the
 * method under test).
 *
 * An unscripted call makes MockHandler throw OutOfBoundsException, so a test
 * that expects no Plaid call at all can leave the script empty.
 */
class ScriptedPlaidTransport
{
    /** @var array<int, array{request: RequestInterface, response: mixed, error: mixed, options: array}> */
    private array $history = [];

    private MockHandler $mock;
    private HandlerStack $stack;

    public static function make(): self
    {
        return new self();
    }

    private function __construct()
    {
        $this->mock = new MockHandler();
        $this->stack = HandlerStack::create($this->mock);
        $this->stack->push(Middleware::history($this->history), 'history');
    }

    /**
     * Queue one response.
     *
     * @param array{status: int, body: array|string}|Throwable|callable $response
     *        a PlaidResponses builder result, an exception to throw, or a
     *        callable(RequestInterface, array $options) returning either
     */
    public function push(array|Throwable|callable $response): self
    {
        if ($response instanceof Throwable || (is_callable($response) && !is_array($response))) {
            $this->mock->append($response);

            return $this;
        }

        $status = (int) ($response['status'] ?? 200);
        $body = $response['body'] ?? [];
        $this->mock->append(new Response(
            $status,
            ['Content-Type' => 'application/json'],
            is_string($body) ? $body : json_encode($body)
        ));

        return $this;
    }

    /** Bind a Guzzle client using this stack as GuzzleHttp\Client. */
    public function bind(Container $app): void
    {
        $app->instance(Client::class, new Client(['handler' => $this->stack]));
    }

    public function requestCount(): int
    {
        return count($this->history);
    }

    /** Responses still queued and not yet consumed. */
    public function remaining(): int
    {
        return $this->mock->count();
    }

    /**
     * @return list<array{method: string, url: string, host: string, path: string, headers: array, body: array}>
     */
    public function requests(): array
    {
        $out = [];
        foreach ($this->history as $entry) {
            $request = $entry['request'];
            $raw = (string) $request->getBody();
            $decoded = json_decode($raw, true);
            $out[] = [
                'method'  => $request->getMethod(),
                'url'     => (string) $request->getUri(),
                'host'    => $request->getUri()->getHost(),
                'path'    => $request->getUri()->getPath(),
                'headers' => $request->getHeaders(),
                'body'    => is_array($decoded) ? $decoded : [],
                'raw'     => $raw,
            ];
        }

        return $out;
    }

    /** @return list<string> the request paths, in order */
    public function paths(): array
    {
        return array_map(fn (array $r) => $r['path'], $this->requests());
    }

    /** @return list<array> the bodies of requests to $path, in order */
    public function bodiesFor(string $path): array
    {
        return array_values(array_map(
            fn (array $r) => $r['body'],
            array_filter($this->requests(), fn (array $r) => $r['path'] === $path)
        ));
    }

    public function lastRequest(): ?array
    {
        $all = $this->requests();

        return $all === [] ? null : end($all);
    }

    /**
     * Assert that no secret appears anywhere in any request (URL, headers,
     * body) except as the value of the named top-level body keys, which is
     * where Plaid requires them (R6).
     *
     * @param list<string> $secrets       values that must not leak
     * @param list<string> $allowedKeys   top-level JSON keys that may carry them
     */
    public function assertNoSecretInRequestsExcept(array $secrets, array $allowedKeys = ['client_id', 'secret', 'access_token']): void
    {
        foreach ($this->requests() as $i => $request) {
            $body = $request['body'];
            foreach ($allowedKeys as $key) {
                unset($body[$key]);
            }

            $haystack = $request['url']."\n"
                .json_encode($request['headers'])."\n"
                .json_encode($body);

            foreach ($secrets as $secret) {
                Assert::assertStringNotContainsString(
                    $secret,
                    $haystack,
                    "Request #{$i} to {$request['path']} carries a secret outside ".implode(', ', $allowedKeys)
                );
            }
        }
    }
}
