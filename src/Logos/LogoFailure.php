<?php

namespace ClarionApp\PlaidIntegration\Logos;

/**
 * Why a logo could not be stored: a code from a fixed catalogue, never remote
 * text (research R8, data-model §1 Validation). Every code fits the 32
 * character `failure` column.
 */
final class LogoFailure
{
    public const ADDRESS_REFUSED = 'address_refused';
    public const REDIRECT_REFUSED = 'redirect_refused';
    public const TOO_MANY_REDIRECTS = 'too_many_redirects';
    public const UNREACHABLE = 'unreachable';
    public const TIMEOUT = 'timeout';
    public const TLS_FAILED = 'tls_failed';
    public const HTTP_ERROR = 'http_error';
    public const NOT_FOUND = 'not_found';
    public const TOO_LARGE = 'too_large';
    public const TOO_LARGE_DIMENSIONS = 'too_large_dimensions';
    public const NOT_AN_IMAGE = 'not_an_image';
    public const UNSUPPORTED_FORMAT = 'unsupported_format';
    public const CORRUPT = 'corrupt';
    public const STORAGE_FULL = 'storage_full';
    public const INTERRUPTED = 'interrupted';
    public const GAVE_UP = 'gave_up';

    private const TEMPORARY = [
        self::UNREACHABLE, self::TIMEOUT, self::TLS_FAILED, self::STORAGE_FULL, self::INTERRUPTED,
    ];

    public function __construct(
        public readonly string $code,
        public readonly ?int $httpStatus = null,
    ) {
    }

    /** @return list<string> */
    public static function codes(): array
    {
        return [
            self::ADDRESS_REFUSED, self::REDIRECT_REFUSED, self::TOO_MANY_REDIRECTS, self::UNREACHABLE,
            self::TIMEOUT, self::TLS_FAILED, self::HTTP_ERROR, self::NOT_FOUND, self::TOO_LARGE,
            self::TOO_LARGE_DIMENSIONS, self::NOT_AN_IMAGE, self::UNSUPPORTED_FORMAT, self::CORRUPT,
            self::STORAGE_FULL, self::INTERRUPTED, self::GAVE_UP,
        ];
    }

    public static function addressRefused(): self { return new self(self::ADDRESS_REFUSED); }
    public static function redirectRefused(): self { return new self(self::REDIRECT_REFUSED); }
    public static function tooManyRedirects(): self { return new self(self::TOO_MANY_REDIRECTS); }
    public static function unreachable(): self { return new self(self::UNREACHABLE); }
    public static function timeout(): self { return new self(self::TIMEOUT); }
    public static function tlsFailed(): self { return new self(self::TLS_FAILED); }
    public static function httpError(int $status): self { return new self(self::HTTP_ERROR, $status); }
    public static function notFound(): self { return new self(self::NOT_FOUND); }
    public static function tooLarge(): self { return new self(self::TOO_LARGE); }
    public static function tooLargeDimensions(): self { return new self(self::TOO_LARGE_DIMENSIONS); }
    public static function notAnImage(): self { return new self(self::NOT_AN_IMAGE); }
    public static function unsupportedFormat(): self { return new self(self::UNSUPPORTED_FORMAT); }
    public static function corrupt(): self { return new self(self::CORRUPT); }
    public static function storageFull(): self { return new self(self::STORAGE_FULL); }
    public static function interrupted(): self { return new self(self::INTERRUPTED); }
    public static function gaveUp(): self { return new self(self::GAVE_UP); }

    /** The outcome of a response that was not a 200, from its status only. */
    public static function fromHttpStatus(int $status): self
    {
        if ($status === 404 || $status === 410) {
            return new self(self::NOT_FOUND, $status);
        }

        return new self(self::HTTP_ERROR, $status);
    }

    public function isTemporary(): bool
    {
        if ($this->code === self::HTTP_ERROR) {
            $status = (int) $this->httpStatus;

            return $status === 408 || $status === 429 || ($status >= 500 && $status <= 599);
        }

        return in_array($this->code, self::TEMPORARY, true);
    }
}
