<?php

namespace Tests\Feature\Logos;

use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\LogoJourneys;
use Tests\Feature\Concerns\ServesLogos;
use Psr\Http\Message\RequestInterface;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * Quickstart §8, the user-story-1 half: from a real link and a queued
 * download to a served logo, through `plaid:tend-logos`, the queue and
 * GET /transactions. The story-3 steps (earlier data) follow.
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

    /** Answer /item/get and /institutions/get_by_id for every link, the institution carrying $logo. */
    private function scriptHealthWithLogo(?string $logo): void
    {
        $this->plaid->routeAlways('/item/get', fn () => PlaidResponses::itemGet(
            consentExpiresAt: null,
            lastSuccess: now()->subHour()->toIso8601ZuluString(),
            lastFailure: null,
            institutionId: 'ins_fixture_1',
        ));
        $this->plaid->routeAlways('/institutions/get_by_id', function (RequestInterface $request) use ($logo) {
            $body = json_decode((string) $request->getBody(), true) ?? [];

            return PlaidResponses::institution((string) ($body['institution_id'] ?? 'ins_fixture_1'), logo: $logo);
        });
    }

    private function listedInstitutionLogoIds(): array
    {
        $items = $this->actingAs($this->user, 'api')->getJson($this->api('/items'))->assertOk()->json('data');
        $out = [];
        foreach ($items as $item) {
            $out[$item['id']] = $item['institution']['logo_id'] ?? null;
        }

        return $out;
    }

    private function syncCalls(): int
    {
        return count(array_filter($this->plaid->paths(), fn (string $p) => $p === '/transactions/sync'));
    }

    #[Test]
    public function earlier_links_gain_their_logos_within_a_day_with_nothing_relinked_or_redownloaded(): void
    {
        $a = $this->cdn->url('/a.png');
        $b = $this->cdn->url('/b.png');
        $dead = $this->cdn->url('/dead.png');
        $this->cdn->script('/a.png', ['mode' => 'png', 'color' => [200, 0, 0]]);
        $this->cdn->script('/b.png', ['mode' => 'jpeg', 'color' => [0, 0, 200]]);
        $this->cdn->script('/dead.png', ['mode' => 'status', 'status' => 404]);

        // A spec 139 link with addresses, then a spec 137 link whose transactions have none.
        $withUrls = $this->syncAddresses([$a, $b, $a, $dead]);
        $nullTransactions = [
            PlaidResponses::transaction('tx-old-0', 'acc-2', logoUrl: null),
            PlaidResponses::transaction('tx-old-1', 'acc-2', logoUrl: null),
        ];
        $oldLink = $this->linkAndSync(
            $this->user,
            $this->plaid,
            $nullTransactions,
            [PlaidResponses::account('acc-2', mask: '0002')],
            $this->linkRequestBody('ins_old', 'Old Bank', [['id' => 'acc-2', 'mask' => '0002', 'type' => 'depository', 'subtype' => 'checking']], 'public-sandbox-old'),
            'item-fixture-0002',
        );
        $this->markAsPredatingDetail($oldLink);
        $this->predateHealth($withUrls);
        $this->predateHealth($oldLink);
        $this->predateLogos();

        $oldIds = array_map(fn (string $id) => DeterministicId::transaction($this->user->id, $id), ['tx-old-0', 'tx-old-1']);
        $nullRowsBefore = DB::table('plaid_transactions')->whereIn('id', $oldIds)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $this->assertCount(2, $nullRowsBefore, 'premise: the spec 137 transactions exist');
        $itemsBefore = DB::table('plaid_items')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $syncCallsBefore = $this->syncCalls();
        $exchangesBefore = count(array_filter($this->plaid->paths(), fn (string $p) => $p === '/item/public_token/exchange'));

        $before = $this->listAll();
        $this->assertCount(6, $before);
        foreach ($before as $row) {
            $this->assertArrayHasKey('logo_id', $row);
            $this->assertNull($row['logo_id'], 'the pre-feature state has no logos');
        }

        // Within a simulated 24 hours of the every-minute command.
        $this->runLogoWork(24 * 60, 5);

        $this->assertSame($syncCallsBefore, $this->syncCalls(), 'no new download was requested');
        $this->assertSame($exchangesBefore, count(array_filter($this->plaid->paths(), fn (string $p) => $p === '/item/public_token/exchange')), 'nothing was re-linked');
        $this->assertSame(0, DB::table('jobs')->count(), 'no job is left waiting');
        $this->assertNoFailedJobs();
        $this->assertSame($itemsBefore, DB::table('plaid_items')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), 'the links are untouched');

        $rows = $this->byPosition($this->listAll());
        $this->assertCount(4, $rows);
        $this->assertNotNull($rows[0]['logo_id'], 'a reachable address is stored');
        $this->assertNotNull($rows[1]['logo_id']);
        $this->assertSame($rows[0]['logo_id'], $rows[2]['logo_id'], 'one address, one logo');
        $this->assertNotSame($rows[0]['logo_id'], $rows[1]['logo_id']);
        $this->assertNull($rows[3]['logo_id'], 'an unreachable address has none');
        $this->fetchLogo($this->user, $rows[0]['logo_id'])->assertOk();
        $this->fetchLogo($this->user, $rows[1]['logo_id'])->assertOk();
        $this->assertSame('stored', $this->rowOf($a)->status);
        $this->assertSame('stored', $this->rowOf($b)->status);
        $this->assertSame(1, $this->cdn->requestCount('/a.png'), 'fetched once');

        // US3 scenario 3: the null-address transactions are untouched.
        $nullRowsAfter = DB::table('plaid_transactions')->whereIn('id', $oldIds)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $this->assertSame($nullRowsBefore, $nullRowsAfter, 'byte-identical rows');
        $byId = [];
        foreach ($this->listAll() as $row) {
            $byId[$row['id']] = $row;
        }
        foreach ($oldIds as $id) {
            $this->assertArrayHasKey('logo_id', $byId[$id]);
            $this->assertNull($byId[$id]['logo_id']);
        }
        $beforeById = [];
        foreach ($before as $row) {
            $beforeById[$row['id']] = $row;
        }
        foreach ($oldIds as $id) {
            $this->assertSame($beforeById[$id], $byId[$id], 'the served row is the same');
        }
    }

    #[Test]
    public function an_earlier_links_institution_gains_its_logo_at_its_next_health_check_and_not_before(): void
    {
        $linkId = $this->syncAddresses([null]);
        $this->predateHealth($linkId);
        $this->predateLogos();
        $this->scriptHealthWithLogo(base64_encode($this->pictureBytes('png', 90)));

        $this->assertNull($this->listedInstitutionLogoIds()[$linkId], 'premise: no logo before');
        $this->runLogoWork(30, 5);
        $this->assertNull($this->listedInstitutionLogoIds()[$linkId], 'the merchant logo work does not give the institution a logo');
        $this->assertSame([], array_filter($this->plaid->paths(), fn (string $p) => $p === '/institutions/get_by_id'), 'no check ran yet');
        $this->assertSame(0, DB::table('plaid_institution_logos')->count());

        $this->assertSame(0, $this->runHealthCheck());

        $logoId = $this->listedInstitutionLogoIds()[$linkId];
        $this->assertNotNull($logoId, 'the next scheduled check gives it');
        $this->fetchLogo($this->user, $logoId)->assertOk();
        $this->assertSame(1, DB::table('plaid_institution_logos')->count());
    }
}
