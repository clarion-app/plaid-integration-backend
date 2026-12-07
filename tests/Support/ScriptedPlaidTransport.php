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
use Psr\Http\Message\ResponseInterface;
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
        $this->stack->push($this->resolveBeforeHeaders(), 'resolve-before-headers');
    }

    /**
     * MockHandler hands `on_headers` the queued item itself, so a path-routed
     * answer (a closure) would reach the production hook unresolved. For a
     * request that has the hook, the routed closure is called first (it
     * remembers its answer, so the handler's own call returns the same one)
     * and the hook gets the response. An answer that is an exception is left
     * to the handler, which rejects the request without calling the hook.
     */
    private function resolveBeforeHeaders(): callable
    {
        return function (callable $handler): callable {
            return function (RequestInterface $request, array $options) use ($handler) {
                if (isset($options['on_headers']) && is_callable($options['on_headers'])) {
                    $hook = $options['on_headers'];
                    $seen = $options;
                    $options['on_headers'] = function ($queued) use ($hook, $request, $seen): void {
                        if ($queued instanceof \Closure) {
                            $queued = $queued($request, $seen);
                        }
                        if ($queued instanceof ResponseInterface) {
                            $hook($queued);
                        }
                    };
                }

                return $handler($request, $options);
            };
        };
    }

    /** A routed queue item that answers once, however often it is called. */
    private function routedItem(): \Closure
    {
        $answered = null;

        return function (RequestInterface $request, array $options) use (&$answered) {
            return $answered ??= $this->answer($request, $options);
        };
    }

    /**
     * Queue one response.
     *
     * @param array{status: int, body: array|string}|Throwable|callable|ResponseInterface $response
     *        a PlaidResponses builder result, an exception to throw, a
     *        callable(RequestInterface, array $options) returning either, or a
     *        ready PSR-7 response (the one form MockHandler hands to
     *        `on_headers` as a response, for a document download)
     */
    public function push(array|Throwable|callable|ResponseInterface $response): self
    {
        if ($response instanceof ResponseInterface) {
            $this->mock->append($response);

            return $this;
        }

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

    /**
     * Path-routed mode: answer each request from a queue kept per Plaid path
     * instead of one global FIFO, so a journey can script /transactions/sync
     * and /accounts/get without fixing the order in which the code under test
     * calls them. route() REPLACES the queue for a path; each request takes
     * the next response for its path. A request to a path with nothing queued
     * is rejected with a LogicException (a non-Guzzle exception, so it reaches
     * the caller unconverted) and is listed by unscriptedCalls().
     *
     * Do not mix with push().
     *
     * @param array{status: int, body: array|string}|Throwable|callable ...$responses
     */
    public function route(string $path, array|Throwable|callable ...$responses): self
    {
        $this->ensureRouting();
        $this->byPath[$path] = array_values($responses);

        return $this;
    }

    /**
     * Path-routed mode: answer every request to $path that has no response
     * queued by route() with $answer, however many requests there are. Used
     * by simulations that make more calls than a script can list.
     *
     * @param callable(RequestInterface, array): (array|Throwable) $answer
     */
    public function routeAlways(string $path, callable $answer): self
    {
        $this->ensureRouting();
        $this->always[$path] = $answer;

        return $this;
    }

    /** Responses still queued for $path in path-routed mode. */
    public function remainingFor(string $path): int
    {
        return count($this->byPath[$path] ?? []);
    }

    /** @return list<string> paths that were called with nothing scripted */
    public function unscriptedCalls(): array
    {
        return $this->unscripted;
    }

    /** @var array<string, list<mixed>> */
    private array $byPath = [];

    /** @var array<string, callable> */
    private array $always = [];

    /** @var list<string> */
    private array $unscripted = [];

    private bool $routing = false;

    private function ensureRouting(): void
    {
        if ($this->routing) {
            return;
        }
        $this->routing = true;
        for ($i = 0; $i < 1000; $i++) {
            $this->mock->append($this->routedItem());
        }
    }

    private function answer(RequestInterface $request, array $options): mixed
    {
        // Keep the handler's queue from running dry on a long simulation.
        $this->mock->append($this->routedItem());

        $path = $request->getUri()->getPath();
        if (($this->byPath[$path] ?? []) === [] && isset($this->always[$path])) {
            $this->byPath[$path] = [$this->always[$path]];
        }
        if (($this->byPath[$path] ?? []) === []) {
            $this->unscripted[] = $path;

            return new \LogicException("Unscripted Plaid call to {$path}");
        }

        $next = array_shift($this->byPath[$path]);
        if ($next instanceof Throwable) {
            return $next;
        }
        if (is_callable($next) && !is_array($next)) {
            $next = $next($request, $options);
            if ($next instanceof Throwable || $next instanceof Response) {
                return $next;
            }
        }

        $status = (int) ($next['status'] ?? 200);
        $body = $next['body'] ?? [];

        return new Response(
            $status,
            ['Content-Type' => 'application/json'],
            is_string($body) ? $body : json_encode($body)
        );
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
