<?php

namespace ClarionApp\PlaidIntegration\Logos;

/** The bytes a fetch returned (not yet vetted). */
final class Fetched
{
    public function __construct(public readonly string $bytes)
    {
    }
}
