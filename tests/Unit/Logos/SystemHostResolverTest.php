<?php

namespace Tests\Unit\Logos;

use ClarionApp\PlaidIntegration\Logos\SystemHostResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The production host resolver (research R4 §2, contracts/logo-pipeline.md
 * §Fetch 2), with no seam bound and no internet: an address literal is
 * returned as itself without asking DNS, `localhost` comes from the hosts file,
 * and a name under the reserved `.invalid` TLD (RFC 2606) never resolves.
 */
class SystemHostResolverTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string}> */
    public static function literals(): array
    {
        return [
            'an IPv4 literal'                 => ['93.184.215.14', '93.184.215.14'],
            'an IPv6 literal'                 => ['2606:2800:220:1::', '2606:2800:220:1::'],
            'an IPv6 literal in brackets'     => ['[2606:2800:220:1::]', '2606:2800:220:1::'],
            'the IPv6 loopback in brackets'   => ['[::1]', '::1'],
            'the IPv4 loopback literal'       => ['127.0.0.1', '127.0.0.1'],
        ];
    }

    #[DataProvider('literals')]
    #[Test]
    public function an_address_literal_is_returned_as_itself_without_a_dns_lookup(string $host, string $expected): void
    {
        $this->assertSame([$expected], (new SystemHostResolver())->resolve($host));
    }

    #[Test]
    public function localhost_resolves_only_to_loopback_addresses(): void
    {
        $ips = (new SystemHostResolver())->resolve('localhost');

        $this->assertNotSame([], $ips, 'localhost resolves from the hosts file, with no internet');
        foreach ($ips as $ip) {
            $this->assertTrue(
                $ip === '::1' || str_starts_with($ip, '127.'),
                "localhost must resolve only to loopback, got {$ip}"
            );
        }
    }

    #[Test]
    public function a_name_under_the_invalid_top_level_domain_gives_an_empty_list_and_never_throws(): void
    {
        $ips = (new SystemHostResolver())->resolve('no-such-logo-host.invalid');

        $this->assertSame([], $ips, 'LogoFetcher maps an empty list to unreachable');
    }
}
