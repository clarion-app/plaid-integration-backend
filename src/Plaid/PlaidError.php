<?php

namespace ClarionApp\PlaidIntegration\Plaid;

use ClarionApp\PlaidIntegration\Support\BoundedText;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use Psr\Http\Message\ResponseInterface;
use ReflectionProperty;
use RuntimeException;

/**
 * The only exception PlaidClient throws (research R6).
 *
 * It carries the HTTP status, Plaid's error_type/error_code, its request_id
 * and a display_message cut to 255 characters, and nothing else. It never
 * keeps the request (whose body holds the secret and the access token),
 * Guzzle's exception (which carries that request), the raw response body, or
 * Plaid's error_message (which may echo the request). No previous exception
 * is chained, and the stack trace's arguments are dropped, because the
 * client's own frames hold the access token as an argument.
 *
 * Codes that are not Plaid's: `network` (no response: refused, timeout, DNS),
 * `server` (a 5xx, or a body that is not Plaid's JSON), `rate_limited` (a
 * 429 without a Plaid code), `unknown`.
 *
 * The code is $errorCode, not $code: Exception::$code is a protected int.
 */
class PlaidError extends RuntimeException
{
    public const CODE_NETWORK = 'network';
    public const CODE_SERVER = 'server';
    public const CODE_RATE_LIMITED = 'rate_limited';
    public const CODE_UNKNOWN = 'unknown';

    public const DISPLAY_MESSAGE_MAX = 255;

    /** Field names a link-token refusal can name, matched in Plaid's message. */
    public const FIELD_PATTERNS = [
        'country_codes' => '/country[_ ]?codes?/i',
        'language'      => '/language/i',
    ];

    public const MESSAGE_SCAN_BYTES = 1024;

    public function __construct(
        public readonly ?int $httpStatus = null,
        public readonly ?string $errorType = null,
        public readonly string $errorCode = self::CODE_UNKNOWN,
        public readonly ?string $requestId = null,
        public readonly ?string $displayMessage = null,
        public readonly array $namedFields = [],
    ) {
        parent::__construct('Plaid request failed: '.$errorCode.($httpStatus !== null ? ' (HTTP '.$httpStatus.')' : ''));

        $this->dropTraceArguments();
    }

    /** From any Guzzle failure. The exception itself is not kept. */
    public static function fromGuzzle(GuzzleException $e): self
    {
        if ($e instanceof RequestException && $e->getResponse() !== null) {
            return self::fromResponse($e->getResponse());
        }

        return new self(errorCode: self::CODE_NETWORK);
    }

    /**
     * From an HTTP response. Reads only the status and the parsed error_type,
     * error_code, display_message and request_id.
     */
    public static function fromResponse(ResponseInterface $response): self
    {
        $status = $response->getStatusCode();
        $decoded = json_decode((string) $response->getBody(), true);
        $body = is_array($decoded) ? $decoded : [];

        $type = self::token($body['error_type'] ?? null);
        $code = self::token($body['error_code'] ?? null);
        $requestId = self::token($body['request_id'] ?? null);

        $display = $body['display_message'] ?? null;
        $display = is_string($display) ? BoundedText::cut($display, self::DISPLAY_MESSAGE_MAX) : null;

        if ($code === null) {
            $code = match (true) {
                $status === 429 => self::CODE_RATE_LIMITED,
                $status >= 500 || $status < 400 => self::CODE_SERVER,
                default => self::CODE_UNKNOWN,
            };
        }

        return new self(
            httpStatus: $status,
            errorType: $type,
            errorCode: $code,
            requestId: $requestId,
            displayMessage: $display,
            namedFields: self::namedFields($type, $body['error_message'] ?? null),
        );
    }

    /**
     * Which of the fixed field names Plaid's message mentions. The message is
     * read only up to its first bytes and is not kept: the result holds
     * nothing but the constants of FIELD_PATTERNS.
     *
     * @return list<string>
     */
    private static function namedFields(?string $type, mixed $message): array
    {
        if (!in_array($type, ['INVALID_REQUEST', 'INVALID_INPUT'], true) || !is_string($message)) {
            return [];
        }

        $scan = substr($message, 0, self::MESSAGE_SCAN_BYTES);
        $named = [];
        foreach (self::FIELD_PATTERNS as $field => $pattern) {
            if (preg_match($pattern, $scan) === 1) {
                $named[] = $field;
            }
        }

        return $named;
    }

    /**
     * Plaid's types, codes and request ids are short identifiers. Anything
     * else (free text that could echo a request) is dropped.
     */
    private static function token(mixed $value): ?string
    {
        if (!is_string($value) || !preg_match('/^[A-Za-z0-9_.\-]{1,64}$/', $value)) {
            return null;
        }

        return $value;
    }

    private function dropTraceArguments(): void
    {
        $property = new ReflectionProperty(\Exception::class, 'trace');
        $trace = $property->getValue($this);
        foreach ($trace as $i => $frame) {
            unset($trace[$i]['args']);
        }
        $property->setValue($this, $trace);
    }
}
