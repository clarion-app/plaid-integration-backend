<?php

namespace ClarionApp\PlaidIntegration\Logos;

/**
 * STUB (spec 141 T007): the value an accepted image is returned as. Shape only.
 */
final class VettedImage
{
    public function __construct(
        public readonly string $bytes,
        public readonly string $format,
        public readonly int $width,
        public readonly int $height,
        public readonly string $sha256,
    ) {
    }
}
