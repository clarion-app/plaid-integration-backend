<?php

namespace Tests\Feature\Logos;

use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\LogoJourneys;
use Tests\Feature\Concerns\ServesLogos;
use Tests\TestCase;

/**
 * Quickstart §8, the user-story-1 half: from a real link and a queued
 * download to a served logo, through `plaid:tend-logos`, the queue and
 * GET /transactions. (The story-3 steps join this class in Phase 7.)
 *
 * Red against the Phase 5 stubs: GET /transactions never carries a logo id and
 * GET /logos/{id} answers 404.
 */
class LogoJourneyTest extends TestCase
{
    use LogoJourneys, ServesLogos;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpLogoJourney();
    }

    /** @return list<array> every row of GET /transactions, in the served order */
    private function listAll(): array
    {
        $rows = [];
        foreach ([1, 2] as $page) {
            $rows = array_merge($rows, $this->actingAs($this->user, 'api')
                ->getJson($this->api('/transactions?per_page=100&page='.$page))->assertOk()->json('data'));
        }

        return $rows;
    }

    /** @return array<int, array> the rows keyed by their position in the download */
    private function byPosition(array $rows, string $plaidItemId = 'item-fixture-0001'): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $ids[$row['id']] = $row;
        }
        $out = [];
        for ($i = 0; $i < 400; $i++) {
            $id = DeterministicId::transaction($this->user->id, "tx-{$plaidItemId}-{$i}");
            if (isset($ids[$id])) {
                $out[$i] = $ids[$id];
            }
        }

        return $out;
    }

    private function withoutLogoId(array $rows): array
    {
        return array_map(function (array $row) {
            unset($row['logo_id']);

            return $row;
        }, $rows);
    }

    #[Test]
    public function a_download_with_addresses_gets_its_logos_after_the_logo_work_and_the_node_serves_them(): void
    {
        $a = $this->cdn->url('/a.png');
        $b = $this->cdn->url('/b.png');
        $this->cdn->script('/a.png', ['mode' => 'png', 'color' => [200, 0, 0]]);
        $this->cdn->script('/b.png', ['mode' => 'jpeg', 'color' => [0, 0, 200]]);
        $this->syncAddresses([$a, $b, null, 'https://logos.stand-in.test/gone.png']);
        $this->cdn->script('/gone.png', ['mode' => 'status', 'status' => 404]);

        $before = $this->byPosition($this->listAll());
        $this->assertCount(4, $before);
        foreach ($before as $i => $row) {
            $this->assertArrayHasKey('logo_id', $row, "row {$i} has the key before any logo work");
            $this->assertNull($row['logo_id'], "row {$i}: no logo before the logo work");
        }

        $this->runLogoWork(5);

        $after = $this->byPosition($this->listAll());
        $this->assertSame($this->withoutLogoId($before), $this->withoutLogoId($after), 'the list is otherwise identical');
        $this->assertNotNull($after[0]['logo_id'], 'the first address has a logo');
        $this->assertNotNull($after[1]['logo_id'], 'the second address has a logo');
        $this->assertNull($after[2]['logo_id'], 'no address, no logo');
        $this->assertNull($after[3]['logo_id'], 'a refused address, no logo');

        $first = $this->fetchLogo($this->user, $after[0]['logo_id'])->assertOk();
        $this->assertSame('image/png', $first->headers->get('Content-Type'));
        $this->assertSame("\x89PNG", substr((string) $first->getContent(), 0, 4));
        $second = $this->fetchLogo($this->user, $after[1]['logo_id'])->assertOk();
        $this->assertSame('image/jpeg', $second->headers->get('Content-Type'));

        $this->assertNotSame($after[0]['logo_id'], $after[1]['logo_id'], 'two addresses whose bytes differ get unrelated ids');
        $this->assertNotSame($first->getContent(), $second->getContent());
        foreach ([$a => $after[0]['logo_id'], $b => $after[1]['logo_id']] as $url => $logoId) {
            $this->assertMatchesRegularExpression(self::UUID_PATTERN, $logoId);
            $sha = (string) DB::table('plaid_logo_images')->where('id', $logoId)->value('content_sha256');
            $this->assertNotSame('', $sha, 'the served id is a stored picture');
            $this->assertFalse($this->isDerivedFrom($logoId, $sha), 'not derived from the bytes');
            $this->assertFalse($this->isDerivedFrom($logoId, hash('sha256', $url)), 'not derived from the address');
        }
    }

    #[Test]
    public function two_hundred_transactions_sharing_one_address_fetch_it_once_and_all_show_it(): void
    {
        $url = $this->cdn->url('/shared.png');
        $this->syncAddresses(array_fill(0, 200, $url));

        $this->runLogoWork(5);

        $rows = $this->byPosition($this->listAll());
        $this->assertCount(200, $rows);
        $ids = array_unique(array_column($rows, 'logo_id'));
        $this->assertCount(1, $ids, 'one logo for all of them');
        $this->assertNotNull($ids[array_key_first($ids)], 'and it is a real one');
        $this->assertSame(1, $this->cdn->requestCount('/shared.png'), 'fetched once');
        $this->fetchLogo($this->user, (string) $ids[array_key_first($ids)])->assertOk();
    }

    #[Test]
    public function with_the_stand_in_stopped_the_stored_logo_is_still_served(): void
    {
        $url = $this->cdn->url('/offline.png');
        $this->syncAddresses([$url]);
        $this->runLogoWork(5);
        $logoId = $this->byPosition($this->listAll())[0]['logo_id'] ?? null;
        $this->assertNotNull($logoId, 'premise: stored while online');
        $bytes = (string) $this->fetchLogo($this->user, $logoId)->assertOk()->getContent();

        $this->cdn->stop();
        $requests = $this->cdn->requestCount();

        $again = $this->fetchLogo($this->user, $logoId)->assertOk();
        $this->assertSame($bytes, $again->getContent(), 'served from the node alone');
        $this->assertSame($logoId, $this->byPosition($this->listAll())[0]['logo_id'] ?? null, 'the list still carries it offline');
        $this->assertSame($requests, $this->cdn->requestCount(), 'nothing contacted the address');
    }
}
