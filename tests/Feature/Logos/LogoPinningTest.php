<?php

namespace Tests\Feature\Logos;

use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\LogoJourneys;
use Tests\TestCase;

/**
 * QS mutation 1, research R4 §3: every hop's request reaches curl pinned to
 * the address the resolver returned, https only, no redirects, no proxy, no
 * decoding, and the three headers of contracts/logo-pipeline.md §Fetch 4.
 *
 * The stand-in cannot see pinning (CONNECT_TO decides the socket in tests),
 * so StandInLogoHttp records what each request reaches the handler with,
 * before its own two additions.
 */
class LogoPinningTest extends TestCase
{
    use LogoJourneys;

    #[Test]
    public function every_hop_is_pinned_to_the_resolved_address_with_https_only_no_proxy_and_the_fixed_headers(): void
    {
        $this->setUpLogoJourney();
        $this->cdn->script('/first', ['mode' => 'redirect', 'location' => 'https://redirect.stand-in.test/second']);
        $this->cdn->script('/second', ['mode' => 'png']);

        $this->syncAddresses([$this->cdn->url('/first')]);
        $this->runLogoWork(3);

        $this->assertLogoOutcome($this->cdn->url('/first'), 'stored', null, attempts: 1);

        $ips = ['logos.stand-in.test' => '93.184.215.14', 'redirect.stand-in.test' => '93.184.215.15'];
        $calls = $this->logoHttp->calls;
        $this->assertCount(2, $calls, 'one request per hop');

        foreach ($calls as $hop => $call) {
            $host = $call['host'];
            $curl = (array) ($call['options']['curl'] ?? []);
            $label = "hop ".($hop + 1)." ({$host})";

            $this->assertArrayHasKey($host, $ips, $label.' went to a stand-in host');
            $this->assertSame(["{$host}:443:{$ips[$host]}"], $curl[CURLOPT_RESOLVE] ?? null, $label.': pinned to the resolved address');
            $this->assertSame(CURLPROTO_HTTPS, $curl[CURLOPT_PROTOCOLS] ?? null, $label.': https only');
            $this->assertSame(CURLPROTO_HTTPS, $curl[CURLOPT_REDIR_PROTOCOLS] ?? null, $label.': redirects https only');
            $this->assertSame('*', $curl[CURLOPT_NOPROXY] ?? null, $label.': no proxy, whatever the environment says');
            $this->assertFalse($call['options']['allow_redirects'] ?? null, $label.': redirects are followed by hand');
            $this->assertFalse($call['options']['decode_content'] ?? null, $label.': nothing is decoded');
            $this->assertSame(['image/png, image/jpeg, image/gif, image/webp'], $call['headers']['Accept'] ?? null, $label);
            $this->assertSame(['identity'], $call['headers']['Accept-Encoding'] ?? null, $label);
            $this->assertSame(['Clarion'], $call['headers']['User-Agent'] ?? null, $label);
        }

        $this->assertSame(['logos.stand-in.test', 'redirect.stand-in.test'], $this->logoResolver->lookups, 'the resolver is asked exactly once per hop');
    }
}
