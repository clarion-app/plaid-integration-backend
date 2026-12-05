<?php

namespace Tests\Support;

use ClarionApp\PlaidIntegration\Logos\LogoHttp;
use GuzzleHttp\HandlerStack;
use Psr\Http\Message\RequestInterface;

/**
 * The second seam (research R13). It adds exactly two options to what the
 * production client sends: CURLOPT_CONNECT_TO, which moves only the socket to
 * the local stand-in, and `verify`, the run-time test CA. curl still applies
 * the pinned CURLOPT_RESOLVE and still checks the certificate for the real
 * host name.
 *
 * It also records what each request reaches the curl layer with, taken before
 * the two additions, so LogoPinningTest proves the production options alone.
 */
final class StandInLogoHttp extends LogoHttp
{
    /** @var list<array{uri: string, host: string, headers: array, options: array}> */
    public array $calls = [];

    public function __construct(private int $port, private string $caPath)
    {
    }

    protected function stack(): HandlerStack
    {
        $stack = parent::stack();

        // unshift: the innermost middleware, so it sees the options as curl will.
        $stack->unshift(function (callable $handler): callable {
            return function (RequestInterface $request, array $options) use ($handler) {
                $host = $request->getUri()->getHost();
                $this->calls[] = [
                    'uri'     => (string) $request->getUri(),
                    'host'    => $host,
                    'headers' => $request->getHeaders(),
                    'options' => $options,
                ];

                $options['curl'][CURLOPT_CONNECT_TO] = ["{$host}:443:127.0.0.1:{$this->port}"];
                $options['verify'] = $this->caPath;

                return $handler($request, $options);
            };
        }, 'logo-stand-in');

        return $stack;
    }

    /** @return list<array> the curl options of each request, in order */
    public function curlOptions(): array
    {
        return array_map(fn (array $call) => (array) ($call['options']['curl'] ?? []), $this->calls);
    }
}
