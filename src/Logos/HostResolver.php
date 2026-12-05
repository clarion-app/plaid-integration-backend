<?php

namespace ClarionApp\PlaidIntegration\Logos;

/**
 * Turns a host name into the IP addresses a fetch may be pinned to (research
 * R4 §2). One of the two seams the logo tests bind; AddressPolicy is not one.
 */
interface HostResolver
{
    /**
     * @return list<string> every address of the host (an IP literal is returned as itself),
     *                      or an empty list when the name does not resolve. Never throws.
     */
    public function resolve(string $host): array;
}
