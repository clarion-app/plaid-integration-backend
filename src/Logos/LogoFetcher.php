<?php

namespace ClarionApp\PlaidIntegration\Logos;

use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Throwable;

/**
 * Downloads one logo address (contracts/logo-pipeline.md §Fetch). Every hop
 * is checked by AddressPolicy, resolved, pinned to a vetted address and bound
 * by one deadline for the whole chain. Redirects are followed by hand. It
 * never throws for a network, TLS or HTTP problem, and keeps no remote text.
 */
class LogoFetcher
{
    private const REDIRECTS = [301, 302, 303, 307, 308];

    public function __construct(
        private readonly AddressPolicy $policy,
        private readonly HostResolver $resolver,
        private readonly LogoHttp $http,
    ) {
    }

    public function fetch(string $url): Fetched|LogoFailure
    {
        $deadline = microtime(true) + (int) config('plaid-integration.logo_fetch_seconds', 10);
        $maxRedirects = (int) config('plaid-integration.logo_max_redirects', 3);
        $maxBytes = (int) config('plaid-integration.logo_max_bytes', 262144);
        $connect = (float) config('plaid-integration.logo_connect_seconds', 5);
        $client = $this->http->client();

        for ($hop = 0; ; $hop++) {
            $first = $hop === 0;
            $refused = $first ? LogoFailure::addressRefused() : LogoFailure::redirectRefused();

            $parsed = $this->policy->parse($url);
            if ($parsed instanceof LogoFailure) {
                return $refused;
            }
            $host = $parsed['host'];
            $literal = filter_var($host, FILTER_VALIDATE_IP) !== false;

            // An address literal needs no lookup (research R4 §2).
            $ips = $literal ? [$host] : $this->resolver->resolve($host);
            if ($ips === []) {
                return LogoFailure::unreachable();
            }
            if (!$this->policy->allPublic($ips)) {
                return $refused;
            }

            $left = $deadline - microtime(true);
            if ($left <= 0) {
                return LogoFailure::timeout();
            }

            $target = 'https://'.($literal && str_contains($host, ':') ? "[{$host}]" : $host).$parsed['path'];
            $options = $this->http->requestOptions($host, $literal ? null : (string) reset($ips), $left, min($connect, $left));

            $seen = (object) ['status' => null, 'location' => null, 'tooLarge' => false];
            $sink = new LimitedSink(Utils::streamFor(fopen('php://temp', 'w+')), $maxBytes);
            $options['sink'] = $sink;
            $options['on_headers'] = static function (ResponseInterface $response) use ($seen, $maxBytes): void {
                $seen->status = $response->getStatusCode();
                $seen->location = $response->getHeaderLine('Location');
                $length = $response->getHeaderLine('Content-Length');
                if ($seen->status === 200 && $length !== '' && ctype_digit($length) && (int) $length > $maxBytes) {
                    $seen->tooLarge = true;
                }
                // Only a 200 within the limit has a body worth reading.
                if ($seen->status !== 200 || $seen->tooLarge) {
                    throw new RuntimeException('stop');
                }
            };

            try {
                $client->request('GET', $target, $options);
            } catch (GuzzleException $e) {
                if ($seen->status === null || ($seen->status === 200 && !$seen->tooLarge)) {
                    if ($sink->overflowed) {
                        return LogoFailure::tooLarge();
                    }

                    return $this->fromTransportError($e);
                }
                // Stopped on purpose after the headers: fall through to the status.
            } catch (Throwable) {
                return LogoFailure::unreachable();
            }

            $status = (int) $seen->status;
            if ($seen->tooLarge) {
                return LogoFailure::tooLarge();
            }

            if ($status === 200) {
                if ($sink->overflowed) {
                    return LogoFailure::tooLarge();
                }

                return new Fetched($sink->contents());
            }

            if (in_array($status, self::REDIRECTS, true) && $seen->location !== '') {
                if ($hop >= $maxRedirects) {
                    return LogoFailure::tooManyRedirects();
                }
                try {
                    $url = (string) UriResolver::resolve(new Uri($target), new Uri($seen->location));
                } catch (Throwable) {
                    return LogoFailure::redirectRefused();
                }

                continue;
            }

            return LogoFailure::fromHttpStatus($status);
        }
    }

    private function fromTransportError(GuzzleException $e): LogoFailure
    {
        $errno = $e instanceof RequestException ? (int) ($e->getHandlerContext()['errno'] ?? 0) : 0;
        if ($e instanceof \GuzzleHttp\Exception\ConnectException) {
            $errno = (int) ($e->getHandlerContext()['errno'] ?? 0);
        }

        return match (true) {
            $errno === 28 => LogoFailure::timeout(),
            in_array($errno, [35, 51, 58, 60], true) => LogoFailure::tlsFailed(),
            default => LogoFailure::unreachable(),
        };
    }
}

/**
 * A response body sink that refuses more than $max bytes (the write returns 0,
 * which makes curl abort the transfer), so memory never exceeds the cap.
 *
 * @internal
 */
final class LimitedSink implements StreamInterface
{
    use StreamDecoratorTrait;

    public bool $overflowed = false;

    private StreamInterface $stream;

    private int $written = 0;

    public function __construct(StreamInterface $stream, private readonly int $max)
    {
        $this->stream = $stream;
    }

    public function write(string $string): int
    {
        if ($this->written + strlen($string) > $this->max) {
            $this->overflowed = true;

            return 0;
        }
        $this->written += strlen($string);

        return $this->stream->write($string);
    }

    public function contents(): string
    {
        $this->stream->rewind();

        return $this->stream->getContents();
    }
}
