<?php

namespace ClarionApp\PlaidIntegration\Logos;

/**
 * STUB (spec 141 T006): accepts everything, no behaviour. Implemented in T020.
 */
final class AddressPolicy
{
    /** @return array{host: string, port: int, path: string}|LogoFailure */
    public function parse(string $url): array|LogoFailure
    {
        return ['host' => 'stub', 'port' => 443, 'path' => '/'];
    }

    /** @param list<string> $ips */
    public function allPublic(array $ips): bool
    {
        return true;
    }
}
