<?php

namespace Tests\Unit\Logos;

use ClarionApp\PlaidIntegration\Logos\AddressPolicy;
use ClarionApp\PlaidIntegration\Logos\LogoFailure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * T006 — the pure address rules (research R4, logo-pipeline §Fetch 1 and 3).
 * No network, no resolver: parse() judges the text of an address, allPublic()
 * judges resolved IP addresses against explicit CIDR tables.
 */
class AddressPolicyTest extends TestCase
{
    private function policy(): AddressPolicy
    {
        return new AddressPolicy();
    }

    private function assertRefused(mixed $result, string $why): void
    {
        $this->assertInstanceOf(LogoFailure::class, $result, "refused: {$why}");
        $this->assertSame('address_refused', $result->code, "refused: {$why}");
    }

    private function assertAccepted(mixed $result, string $why): void
    {
        $this->assertIsArray($result, "accepted: {$why}");
    }

    // --- parse(): the text of an address -------------------------------------------------

    #[Test]
    public function a_plain_https_address_is_parsed_into_host_port_and_path(): void
    {
        $parsed = $this->policy()->parse('https://logos.example/a/b.png?size=64&x=1');

        $this->assertAccepted($parsed, 'plain https');
        $this->assertSame('logos.example', $parsed['host']);
        $this->assertSame(443, $parsed['port']);
        $this->assertSame('/a/b.png?size=64&x=1', $parsed['path'], 'the query is part of what is requested');

        $this->assertSame('/', $this->policy()->parse('https://logos.example')['path'] ?? null, 'an empty path is /');
        $this->assertRefused($this->policy()->parse('http://logos.example/a.png'), 'the same address over http');
    }

    /** @return array<string, array{0: string}> */
    public static function badSchemes(): array
    {
        return [
            'http'               => ['http://logos.example/a.png'],
            'ftp'                => ['ftp://logos.example/a.png'],
            'file'               => ['file:///etc/passwd'],
            'javascript'         => ['javascript:alert(1)'],
            'data'               => ['data:image/png;base64,AAAA'],
            'scheme-relative'    => ['//logos.example/a.png'],
            'no scheme'          => ['logos.example/a.png'],
            'gopher'             => ['gopher://logos.example/'],
        ];
    }

    #[DataProvider('badSchemes')]
    #[Test]
    public function a_scheme_other_than_https_is_refused(string $url): void
    {
        $this->assertRefused($this->policy()->parse($url), $url);
    }

    /** @return array<string, array{0: string}> */
    public static function userInfo(): array
    {
        return [
            'user and password' => ['https://user:secret@logos.example/a.png'],
            'user only'         => ['https://user@logos.example/a.png'],
            'empty user'        => ['https://@logos.example/a.png'],
            'a host spoof'      => ['https://logos.example@evil.example/a.png'],
        ];
    }

    #[DataProvider('userInfo')]
    #[Test]
    public function user_info_is_refused(string $url): void
    {
        $this->assertRefused($this->policy()->parse($url), $url);
    }

    #[Test]
    public function only_port_443_or_none_is_allowed(): void
    {
        $this->assertAccepted($this->policy()->parse('https://logos.example:443/a.png'), 'explicit 443');
        $this->assertSame(443, $this->policy()->parse('https://logos.example:443/a.png')['port'] ?? null);

        foreach ([80, 8443, 22, 6379, 3306, 1, 65535] as $port) {
            $this->assertRefused($this->policy()->parse("https://logos.example:{$port}/a.png"), "port {$port}");
        }
    }

    /** @return array<string, array{0: string}> */
    public static function noHost(): array
    {
        return [
            'empty authority' => ['https:///a.png'],
            'nothing'         => ['https://'],
            'only a port'     => ['https://:443/a.png'],
            'empty string'    => [''],
        ];
    }

    #[DataProvider('noHost')]
    #[Test]
    public function a_missing_host_is_refused(string $url): void
    {
        $this->assertRefused($this->policy()->parse($url), "'{$url}'");
    }

    #[Test]
    public function an_international_host_is_converted_with_idn_to_ascii(): void
    {
        $parsed = $this->policy()->parse("https://b\u{00FC}cher.example/logo.png");

        $this->assertAccepted($parsed, 'an IDN host');
        $this->assertSame('xn--bcher-kva.example', $parsed['host']);
    }

    #[Test]
    public function a_host_of_253_characters_is_accepted_and_one_of_254_is_refused(): void
    {
        $label = str_repeat('a', 63);
        $at253 = "{$label}.{$label}.{$label}.".str_repeat('b', 61);
        $at254 = "{$label}.{$label}.{$label}.".str_repeat('b', 62);
        $this->assertSame(253, strlen($at253));
        $this->assertSame(254, strlen($at254));

        $this->assertAccepted($this->policy()->parse("https://{$at253}/a.png"), '253 characters');
        $this->assertRefused($this->policy()->parse("https://{$at254}/a.png"), '254 characters');
    }

    #[Test]
    public function a_total_length_of_512_is_accepted_and_513_is_refused(): void
    {
        $base = 'https://logos.example/';
        $at512 = $base.str_repeat('p', 512 - strlen($base));
        $at513 = $at512.'p';
        $this->assertSame(512, strlen($at512));

        $this->assertAccepted($this->policy()->parse($at512), '512 characters');
        $this->assertRefused($this->policy()->parse($at513), '513 characters');
    }

    #[Test]
    public function the_fragment_is_dropped_and_never_requested(): void
    {
        $parsed = $this->policy()->parse('https://logos.example/a.png?v=2#section-3');

        $this->assertAccepted($parsed, 'a fragment');
        $this->assertSame('/a.png?v=2', $parsed['path']);
        $this->assertRefused($this->policy()->parse('http://logos.example/a.png#x'), 'a refusal is not rescued by a fragment');
    }

    // --- allPublic(): resolved IP addresses ------------------------------------------------

    /**
     * CIDR => [addresses inside (refused), addresses just outside (public)].
     *
     * @return array<string, array{0: list<string>, 1: list<string>}>
     */
    public static function ipv4Ranges(): array
    {
        return [
            '0.0.0.0/8'          => [['0.0.0.0', '0.255.255.255'], ['1.0.0.0']],
            '10.0.0.0/8'         => [['10.0.0.0', '10.255.255.255'], ['9.255.255.255', '11.0.0.0']],
            '100.64.0.0/10'      => [['100.64.0.0', '100.127.255.255'], ['100.63.255.255', '100.128.0.0']],
            '127.0.0.0/8'        => [['127.0.0.0', '127.0.0.1', '127.255.255.255'], ['126.255.255.255', '128.0.0.0']],
            '169.254.0.0/16'     => [['169.254.0.0', '169.254.169.254', '169.254.255.255'], ['169.253.255.255', '169.255.0.0']],
            '172.16.0.0/12'      => [['172.16.0.0', '172.31.255.255'], ['172.15.255.255', '172.32.0.0']],
            '192.0.0.0/24'       => [['192.0.0.0', '192.0.0.255'], ['191.255.255.255', '192.0.1.0']],
            '192.0.2.0/24'       => [['192.0.2.0', '192.0.2.255'], ['192.0.1.255', '192.0.3.0']],
            '192.88.99.0/24'     => [['192.88.99.0', '192.88.99.255'], ['192.88.98.255', '192.88.100.0']],
            '192.168.0.0/16'     => [['192.168.0.0', '192.168.255.255'], ['192.167.255.255', '192.169.0.0']],
            '198.18.0.0/15'      => [['198.18.0.0', '198.19.255.255'], ['198.17.255.255', '198.20.0.0']],
            '198.51.100.0/24'    => [['198.51.100.0', '198.51.100.255'], ['198.51.99.255', '198.51.101.0']],
            '203.0.113.0/24'     => [['203.0.113.0', '203.0.113.255'], ['203.0.112.255', '203.0.114.0']],
            '224.0.0.0/4'        => [['224.0.0.0', '239.255.255.255'], ['223.255.255.255']],
            '240.0.0.0/4'        => [['240.0.0.0', '255.255.255.254'], []],
            '255.255.255.255/32' => [['255.255.255.255'], []],
        ];
    }

    /**
     * @param list<string> $inside
     * @param list<string> $outside
     */
    #[DataProvider('ipv4Ranges')]
    #[Test]
    public function every_ipv4_range_of_the_table_is_refused_and_its_neighbours_are_public(array $inside, array $outside): void
    {
        foreach ($inside as $ip) {
            $this->assertFalse($this->policy()->allPublic([$ip]), "{$ip} is inside the range and must be refused");
        }
        foreach ($outside as $ip) {
            $this->assertTrue($this->policy()->allPublic([$ip]), "{$ip} is just outside the range and is public");
        }
    }

    /** @return array<string, array{0: list<string>, 1: list<string>}> */
    public static function ipv6Ranges(): array
    {
        return [
            '::/128'        => [['::'], []],
            '::1/128'       => [['::1'], []],
            '100::/64'      => [['100::', '100::ffff:ffff:ffff:ffff'], ['100:0:0:1::']],
            '2001:db8::/32' => [['2001:db8::', '2001:db8:ffff:ffff:ffff:ffff:ffff:ffff'], ['2001:db7:ffff:ffff:ffff:ffff:ffff:ffff', '2001:db9::']],
            'fc00::/7'      => [['fc00::', 'fd12:3456:789a::1', 'fdff:ffff:ffff:ffff:ffff:ffff:ffff:ffff'], ['fbff:ffff:ffff:ffff:ffff:ffff:ffff:ffff']],
            'fe80::/10'     => [['fe80::', 'fe80::1', 'febf:ffff:ffff:ffff:ffff:ffff:ffff:ffff'], ['fe7f:ffff:ffff:ffff:ffff:ffff:ffff:ffff']],
            'fec0::/10'     => [['fec0::', 'feff:ffff:ffff:ffff:ffff:ffff:ffff:ffff'], []],
            'ff00::/8'      => [['ff00::', 'ff02::1', 'ffff:ffff:ffff:ffff:ffff:ffff:ffff:ffff'], []],
            '2001::/32'     => [['2001::', '2001:0:ffff:ffff:ffff:ffff:ffff:ffff'], ['2001:1::', '2000:ffff:ffff:ffff:ffff:ffff:ffff:ffff']],
        ];
    }

    /**
     * @param list<string> $inside
     * @param list<string> $outside
     */
    #[DataProvider('ipv6Ranges')]
    #[Test]
    public function every_ipv6_range_of_the_table_is_refused_and_its_neighbours_are_public(array $inside, array $outside): void
    {
        foreach ($inside as $ip) {
            $this->assertFalse($this->policy()->allPublic([$ip]), "{$ip} is inside the range and must be refused");
        }
        foreach ($outside as $ip) {
            $this->assertTrue($this->policy()->allPublic([$ip]), "{$ip} is just outside the range and is public");
        }
    }

    #[Test]
    public function ipv6_forms_that_embed_an_ipv4_address_are_checked_against_the_ipv4_table(): void
    {
        $private = [
            '::ffff:10.0.0.1', '::ffff:a00:1', '::ffff:127.0.0.1', '::ffff:192.168.1.1', '::ffff:169.254.169.254', // mapped
            '64:ff9b::a00:1', '64:ff9b::7f00:1',                                                                 // NAT64
            '2002:a00:1::1', '2002:7f00:1::', '2002:c0a8:101::1',                                                  // 6to4
            '::a00:1', '::7f00:1',                                                                                 // compatible
        ];
        foreach ($private as $ip) {
            $this->assertFalse($this->policy()->allPublic([$ip]), "{$ip} embeds a private IPv4 address");
        }

        // The same forms around a public IPv4 address are public: the embedded address decides.
        foreach (['::ffff:8.8.8.8', '64:ff9b::808:808', '2002:808:808::1'] as $ip) {
            $this->assertTrue($this->policy()->allPublic([$ip]), "{$ip} embeds a public IPv4 address");
        }
    }

    #[Test]
    public function public_addresses_are_accepted_and_one_private_address_among_them_refuses_the_list(): void
    {
        $this->assertTrue($this->policy()->allPublic(['8.8.8.8']));
        $this->assertTrue($this->policy()->allPublic(['93.184.215.14', '1.1.1.1']));
        $this->assertTrue($this->policy()->allPublic(['2606:4700:4700::1111']));
        $this->assertTrue($this->policy()->allPublic(['2a00:1450:4001:81b::200e', '8.8.4.4']));

        // allPublic checks every address, in any position.
        $this->assertFalse($this->policy()->allPublic(['8.8.8.8', '10.0.0.5']));
        $this->assertFalse($this->policy()->allPublic(['10.0.0.5', '8.8.8.8']));
        $this->assertFalse($this->policy()->allPublic(['2606:4700:4700::1111', '::1']));
        $this->assertFalse($this->policy()->allPublic(['93.184.215.14', '2606:4700:4700::1111', 'fd00::1']));
    }
}
