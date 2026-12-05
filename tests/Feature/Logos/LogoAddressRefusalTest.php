<?php

namespace Tests\Feature\Logos;

use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\LogoJourneys;
use Tests\TestCase;

/**
 * FR-009, SC-005, QS §4: an address the fetcher may not contact ends
 * `refused`/`address_refused`, and the stand-in never sees a request.
 *
 * The first test binds NO seam: it runs the production HostResolver and
 * LogoHttp (research R13: refusal tests need no internet, because IP literals
 * skip DNS and `localhost` comes from the hosts file). The rest bind only
 * FixedHostResolver and StandInLogoHttp; AddressPolicy is never touched.
 */
class LogoAddressRefusalTest extends TestCase
{
    use LogoJourneys;

    #[Test]
    public function with_the_production_bindings_loopback_names_literals_and_plain_http_are_refused_and_the_stand_in_sees_nothing(): void
    {
        $this->setUpLogoJourney(bind: false);

        $port = $this->cdn->port;
        $https = [
            "https://127.0.0.1:{$port}/x",
            "https://localhost:{$port}/x",
            "https://[::1]:{$port}/x",
            'https://127.0.0.1/x',
            'https://localhost/x',
            'https://[::1]/x',
        ];
        $http = 'http://logos.stand-in.test/x';

        $this->syncAddresses($https);
        $this->peerTransaction($this->user->id, $http); // the download keeps https only; a peer can replicate anything

        $this->runLogoWork(count($https) + 3);

        foreach ([...$https, $http] as $url) {
            $this->assertLogoOutcome($url, 'refused', 'address_refused', attempts: 1);
        }
        $this->assertSame([], $this->cdn->requests(), 'the stand-in saw no request at all');
        $this->assertNoFailedJobs();

        // SC-005: a permanent refusal is attempted once, however long the node runs.
        $this->runLogoWork(3 * 24 * 60, 360);
        foreach ([...$https, $http] as $url) {
            $this->assertLogoOutcome($url, 'refused', 'address_refused', attempts: 1);
        }
        $this->assertSame([], $this->cdn->requests());
    }

    #[Test]
    public function a_host_that_resolves_to_a_private_or_mapped_address_is_refused_without_contact(): void
    {
        $resolver = null;
        $this->setUpLogoJourney([
            'private.stand-in.test'  => ['10.0.0.5'],
            'mapped.stand-in.test'   => ['::ffff:192.168.1.1'],
            'loopback.stand-in.test' => ['127.0.0.1'],
        ]);
        $resolver = $this->logoResolver;

        $urls = [
            'https://private.stand-in.test/a.png',
            'https://mapped.stand-in.test/a.png',
            'https://loopback.stand-in.test/a.png',
        ];
        $this->syncAddresses($urls);
        $this->runLogoWork(count($urls) + 3);

        foreach ($urls as $url) {
            $this->assertLogoOutcome($url, 'refused', 'address_refused', attempts: 1);
        }
        $this->assertSame([], $this->cdn->requests(), 'the stand-in saw no request');
        $this->assertSame([], $this->logoHttp->calls, 'the HTTP client was never asked to send');
        foreach (['private', 'mapped', 'loopback'] as $name) {
            $this->assertSame(1, $resolver->lookupsOf("{$name}.stand-in.test"), "{$name}: resolved once, then never again");
        }
    }

    #[Test]
    public function mixed_public_and_private_is_refused(): void
    {
        $this->setUpLogoJourney(['mixed.stand-in.test' => ['93.184.215.14', '10.0.0.5']]);

        $url = 'https://mixed.stand-in.test/a.png';
        $this->syncAddresses([$url]);
        $this->runLogoWork(4);

        $this->assertLogoOutcome($url, 'refused', 'address_refused', attempts: 1);
        $this->assertSame([], $this->cdn->requests(), 'one private address among public ones refuses the host');
        $this->assertSame([], $this->logoHttp->calls);
    }
}
