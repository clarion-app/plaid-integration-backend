<?php

namespace Tests\Feature\Investments;

use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ConsentsLiabilities;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * The owner's refusals of a product for their Plaid keys are read once for a
 * whole list and handed to each product's own view: a refusal of investments
 * never shows as one of liabilities, and a list of any number of links reads
 * the refusal table once.
 */
class ItemKeysRefusalTest extends TestCase
{
    use ConsentsLiabilities;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpConsent();
    }

    private function link(string $key): string
    {
        $this->useScript();
        $id = $this->linkAccountsLink($this->owner, $this->plaid, $key, [
            ['card', 'credit', 'credit card'],
            ['brokerage', 'investment', 'brokerage'],
            ['checking', 'depository', 'checking'],
        ]);
        $this->predateLiabilities($id);
        $this->predateInvestments($id, allowEmpty: true);
        $this->useStandIn();

        return $id;
    }

    private function refuse(string $product, string $itemId): void
    {
        $this->tokenAnswers(['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'INVALID_INPUT', 'error_code' => 'INVALID_PRODUCT']);
        $this->actingAs($this->owner, 'api')
            ->postJson($this->api('/link-token'), ['item_id' => $itemId, 'mode' => 'consent', 'product' => $product])
            ->assertStatus(409);
    }

    #[Test]
    public function a_list_reads_the_refusals_in_one_query_and_the_liabilities_block_shows_the_liabilities_refusal_only(): void
    {
        $ids = [$this->link('one'), $this->link('two'), $this->link('three')];
        $this->refuse('investments', $ids[0]);
        $this->travel(2)->hours();
        $this->refuse('liabilities', $ids[1]);
        $refusals = DB::table('plaid_product_refusals')->orderBy('product')->get();
        $this->assertSame(['investments', 'liabilities'], $refusals->pluck('product')->all(), 'premise: one refusal of each');
        $this->assertNotSame($refusals[0]->retry_at, $refusals[1]->retry_at, 'premise: they differ in time');

        $statements = $this->sqlDuring(fn () => $this->listItems($this->owner));

        $this->assertSame(1, $this->readsFrom($statements, 'plaid_product_refusals'), 'one read of the refusals however many links there are');
        foreach ($this->listItems($this->owner) as $item) {
            $view = $item['liabilities'];
            $this->assertSame('unavailable', $view['state'], "{$item['id']}: the liabilities refusal shows");
            $this->assertSame('plan', $view['reason']);
            $this->assertSame(OnDemandCatalog::PLAN_MESSAGES['liabilities'], $view['message']);
            $this->assertSame(Carbon::parse((string) $refusals[1]->retry_at)->toIso8601ZuluString(), $view['next_check_at'], 'the time is the liabilities refusal\'s, not the investments one');
            $this->assertFalse($view['consent_offered']);
        }
    }

    #[Test]
    public function a_refusal_of_investments_alone_leaves_the_liabilities_block_offering_the_action(): void
    {
        $ids = [$this->link('one'), $this->link('two')];
        $this->refuse('investments', $ids[0]);
        $this->assertSame(['investments'], DB::table('plaid_product_refusals')->pluck('product')->all(), 'premise');

        foreach ($ids as $id) {
            $view = $this->listedItem($this->owner, $id)['liabilities'];
            $this->assertSame('not_consented', $view['state'], 'the other product\'s refusal is not liabilities\'');
            $this->assertTrue($view['consent_offered']);
        }
        $this->assertSame(1, $this->readsFrom($this->sqlDuring(fn () => $this->listItems($this->owner)), 'plaid_product_refusals'));
    }

    #[Test]
    public function one_link_read_alone_shows_the_same_liabilities_block_as_in_the_list(): void
    {
        $id = $this->link('one');
        $this->refuse('liabilities', $id);
        $this->refuse('investments', $id);

        $listed = $this->listedItem($this->owner, $id)['liabilities'];
        $single = $this->actingAs($this->owner, 'api')->getJson($this->api('/items/'.$id))->assertOk()->json('data.liabilities');

        $this->assertSame($listed, $single);
        $this->assertSame('plan', $single['reason']);
    }
}
