<?php

namespace ClarionApp\PlaidIntegration\Logos;

/**
 * STUB (spec 141 T008): shape only, no behaviour. Implemented in T019.
 */
final class LogoFailure
{
    public function __construct(
        public readonly string $code = 'stub',
        public readonly ?int $httpStatus = null,
    ) {
    }

    /** @return list<string> */
    public static function codes(): array
    {
        return [];
    }

    public static function addressRefused(): self { return new self(); }
    public static function redirectRefused(): self { return new self(); }
    public static function tooManyRedirects(): self { return new self(); }
    public static function unreachable(): self { return new self(); }
    public static function timeout(): self { return new self(); }
    public static function tlsFailed(): self { return new self(); }
    public static function httpError(int $status): self { return new self(); }
    public static function notFound(): self { return new self(); }
    public static function tooLarge(): self { return new self(); }
    public static function tooLargeDimensions(): self { return new self(); }
    public static function notAnImage(): self { return new self(); }
    public static function unsupportedFormat(): self { return new self(); }
    public static function corrupt(): self { return new self(); }
    public static function storageFull(): self { return new self(); }
    public static function interrupted(): self { return new self(); }
    public static function gaveUp(): self { return new self(); }

    public static function fromHttpStatus(int $status): self
    {
        return new self();
    }

    public function isTemporary(): bool
    {
        return false;
    }
}
