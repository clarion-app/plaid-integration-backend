<?php

namespace Tests\Feature\Logos;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\LogoJourneys;
use Tests\Support\LogoStandInServer;
use Tests\TestCase;

/**
 * Research R4 §4, contracts/logo-pipeline.md §Fetch 5: redirects are followed
 * by hand, at most logo_max_redirects, only on 301, 302, 303, 307 and 308 with
 * a Location, and every hop passes the address policy again.
 */
class LogoRedirectTest extends TestCase
{
    use LogoJourneys;

    private const HOST = LogoStandInServer::HOST;
    private const OTHER = LogoStandInServer::REDIRECT_HOST;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpLogoJourney(['private.stand-in.test' => ['10.0.0.5']]);
    }

    private function redirect(string $path, string $location, array $extra = []): void
    {
        $this->cdn->script($path, ['mode' => 'redirect', 'location' => $location] + $extra);
    }

    #[Test]
    public function a_redirect_to_a_private_address_to_http_or_to_loopback_is_refused_and_only_the_first_hop_is_contacted(): void
    {
        $this->redirect('/to-private', 'https://private.stand-in.test/x.png');
        $this->redirect('/to-http', 'http://'.self::HOST.'/x.png');
        $this->redirect('/to-loopback', 'https://127.0.0.1/x.png');
        $this->redirect('/to-port', 'https://'.self::HOST.':8443/x.png');
        $this->cdn->script('/x.png', ['mode' => 'png']);

        $starts = ['/to-private', '/to-http', '/to-loopback', '/to-port'];
        $this->syncAddresses(array_map(fn (string $p) => $this->cdn->url($p), $starts));
        $this->runLogoWork(count($starts) + 3);

        foreach ($starts as $path) {
            $this->assertLogoOutcome($this->cdn->url($path), 'refused', 'redirect_refused', attempts: 1);
        }
        $this->assertEqualsCanonicalizing($starts, $this->cdn->paths(), 'the stand-in saw each first hop once and nothing else');
        $this->assertNotContains('/x.png', $this->cdn->paths(), 'a refused hop is never contacted');
    }

    #[Test]
    public function four_redirects_are_too_many_and_the_fourth_target_is_never_requested(): void
    {
        $this->redirect('/h1', $this->cdn->url('/h2'));
        $this->redirect('/h2', $this->cdn->url('/h3'));
        $this->redirect('/h3', $this->cdn->url('/h4'));
        $this->redirect('/h4', $this->cdn->url('/final.png'));
        $this->cdn->script('/final.png', ['mode' => 'png']);

        $this->syncAddresses([$this->cdn->url('/h1')]);
        $this->runLogoWork(4);

        $this->assertLogoOutcome($this->cdn->url('/h1'), 'refused', 'too_many_redirects', attempts: 1);
        $this->assertSame(['/h1', '/h2', '/h3', '/h4'], $this->cdn->paths(), 'one request, three followed redirects, then the refusal');
    }

    #[Test]
    public function the_http_client_never_follows_a_redirect_itself_on_any_hop(): void
    {
        $this->redirect('/r1', $this->cdn->url('/r2'));
        $this->redirect('/r2', $this->cdn->url('/final.png'));
        $this->cdn->script('/final.png', ['mode' => 'png']);

        $this->syncAddresses([$this->cdn->url('/r1')]);
        $this->runLogoWork(4);

        $calls = $this->logoHttp->calls;
        $this->assertCount(3, $calls, 'one request per hop');
        foreach ($calls as $hop => $call) {
            $this->assertFalse($call['options']['allow_redirects'] ?? null, 'hop '.($hop + 1).': the client is told not to follow redirects, so every hop passes the address policy');
        }
    }

    #[Test]
    public function a_three_hop_chain_to_a_public_png_is_stored(): void
    {
        $this->redirect('/c1', $this->cdn->url('/c2'));
        $this->redirect('/c2', 'https://'.self::OTHER.'/c3');
        $this->redirect('/c3', $this->cdn->url('/final.png'));
        $this->cdn->script('/final.png', ['mode' => 'png']);

        $this->syncAddresses([$this->cdn->url('/c1')]);
        $this->runLogoWork(4);

        $this->assertLogoOutcome($this->cdn->url('/c1'), 'stored', null, attempts: 1);
        $this->assertNotNull($this->rowOf($this->cdn->url('/c1'))->image_id);
        $this->assertSame(['/c1', '/c2', '/c3', '/final.png'], $this->cdn->paths());
    }

    #[Test]
    public function a_relative_location_is_resolved_against_the_current_address(): void
    {
        $this->redirect('/dir/start', 'other.png');       // path-relative: /dir/other.png
        $this->redirect('/abs', '/dir/real.png');         // absolute path
        $this->cdn->script('/dir/other.png', ['mode' => 'png', 'color' => [10, 120, 10]]);
        $this->cdn->script('/dir/real.png', ['mode' => 'png', 'color' => [10, 10, 120]]);

        $this->syncAddresses([$this->cdn->url('/dir/start'), $this->cdn->url('/abs')]);
        $this->runLogoWork(5);

        $this->assertLogoOutcome($this->cdn->url('/dir/start'), 'stored', null, attempts: 1);
        $this->assertLogoOutcome($this->cdn->url('/abs'), 'stored', null, attempts: 1);
        $this->assertEqualsCanonicalizing(['/dir/start', '/dir/other.png', '/abs', '/dir/real.png'], $this->cdn->paths());
    }

    /** @return array<string, array{0: int}> */
    public static function followedStatuses(): array
    {
        return ['301' => [301], '302' => [302], '303' => [303], '307' => [307], '308' => [308]];
    }

    #[DataProvider('followedStatuses')]
    #[Test]
    public function redirect_set_only_follows_a_301_302_303_307_or_308_with_a_location(int $status): void
    {
        $this->redirect("/r{$status}", $this->cdn->url('/ok.png'), ['status' => $status]);
        $this->cdn->script('/ok.png', ['mode' => 'png']);

        $this->syncAddresses([$this->cdn->url("/r{$status}")]);
        $this->runLogoWork(4);

        $this->assertLogoOutcome($this->cdn->url("/r{$status}"), 'stored', null, attempts: 1);
        $this->assertSame(["/r{$status}", '/ok.png'], $this->cdn->paths());
    }

    /** @return array<string, array{0: int, 1: bool}> status, has Location */
    public static function notFollowed(): array
    {
        return [
            'a 300 with a Location'    => [300, true],
            'a 304 with a Location'    => [304, true],
            'a 302 without a Location' => [302, false],
            'a 301 without a Location' => [301, false],
        ];
    }

    #[DataProvider('notFollowed')]
    #[Test]
    public function any_other_3xx_or_a_redirect_without_a_location_is_a_permanent_http_error_after_one_request(int $status, bool $withLocation): void
    {
        $this->redirect('/odd', $this->cdn->url('/never.png'), ['status' => $status, 'no_location' => !$withLocation]);
        $this->cdn->script('/never.png', ['mode' => 'png']);

        $this->syncAddresses([$this->cdn->url('/odd')]);
        $this->runLogoWork(4);

        $this->assertLogoOutcome($this->cdn->url('/odd'), 'refused', 'http_error', attempts: 1, httpStatus: $status);
        $this->assertSame(['/odd'], $this->cdn->paths(), 'the stand-in saw exactly one request');
    }
}
