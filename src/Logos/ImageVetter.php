<?php

namespace ClarionApp\PlaidIntegration\Logos;

/**
 * STUB (spec 141 T007): refuses everything, no behaviour. Implemented in T021.
 */
final class ImageVetter
{
    public function vet(string $bytes): VettedImage|LogoFailure
    {
        return LogoFailure::corrupt();
    }
}
