<?php

namespace ClarionApp\PlaidIntegration\Logos;

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;

/**
 * The HTTP client of a logo fetch and the options every request carries
 * (research R4 §3). One of the two seams the logo tests bind: a test subclass
 * overrides stack() to add a middleware, nothing else.
 *
 * Guzzle's `stream` option is never used: it would make the default stack
 * pick the PHP stream handler, which ignores every `curl` option below.
 */
class LogoHttp
{
    public function client(): Client
    {
        return new Client(['handler' => $this->stack()]);
    }

    protected function stack(): HandlerStack
    {
        return HandlerStack::create();
    }

    /**
     * Every option of one hop's request. The `curl` array of a request
     * replaces the client's, so all of it is passed here, per request.
     *
     * @param string|null $ip the vetted address to pin $host to; null for an IP-literal host
     * @return array<string, mixed>
     */
    public function requestOptions(string $host, ?string $ip, float $timeout, float $connectTimeout): array
    {
        $curl = [
            CURLOPT_PROTOCOLS       => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_NOPROXY         => '*',
        ];
        if ($ip !== null) {
            $curl[CURLOPT_RESOLVE] = ["{$host}:443:{$ip}"];
        }

        return [
            'allow_redirects' => false,
            'http_errors'     => false,
            'verify'          => true,
            'decode_content'  => false,
            'cookies'         => false,
            'proxy'           => '',
            'timeout'         => max(0.05, $timeout),
            'connect_timeout' => max(0.05, $connectTimeout),
            'headers'         => [
                'Accept'          => 'image/png, image/jpeg, image/gif, image/webp',
                'Accept-Encoding' => 'identity',
                'User-Agent'      => 'Clarion',
            ],
            'curl'            => $curl,
        ];
    }
}
