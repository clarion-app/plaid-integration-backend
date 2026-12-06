<?php

namespace Tests\Feature\Liabilities;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Plaid\ConsentCatalog;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use ClarionApp\PlaidIntegration\Plaid\PlaidError;
use ClarionApp\PlaidIntegration\Sync\ActionMemos;
use ClarionApp\PlaidIntegration\Sync\LinkAvailability;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ConsentsLiabilities;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * When the consent step is and is not offered, and that a refusal never
 * reaches Plaid. One
 * owner (and three others for the key rows) holds a link in each state of the
 * offer rule; every link is made through POST /items and its queued download
 * and then put out of reach the way the product does it (removal, key
 * deletion, key change, a health check, a refused token). Each is read
 * through GET /items and asked both endpoints, and the Plaid transports are
 * counted: none may be called.
 */
class ConsentAvailabilityTest extends TestCase
{
    use ConsentsLiabilities;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpConsent();
    }

    private function planOrInstitutionMemo(string $itemId, string $code, ?Carbon $retryAt = null): void
    {
        $answer = PlaidResponses::error('INVALID_INPUT', $code, 'a display message');
        $error = PlaidError::fromResponse(new Response($answer['status'], ['Content-Type' => 'application/json'], json_encode($answer['body'])));
        $class = OnDemandCatalog::classify($error, OnDemandCatalog::ACTION_LIABILITIES);
        $this->assertSame('unavailable', $class['kind'] ?? null, 'premise: Plaid\'s own refusal classifies as unavailable');
        ActionMemos::remember($itemId, (string) $this->owner->id, OnDemandCatalog::ACTION_LIABILITIES, $class, $error->errorCode, Carbon::now(), $retryAt);
    }

    /** A link of $user's, record and institution flag as a link from before the feature has them. */
    private function cardLink(User $user, string $key, bool $historyComplete = true): string
    {
        $this->useScript();
        $id = $this->linkAccountsLink($user, $this->plaid, $key, [['card', 'credit', 'credit card'], ['checking', 'depository', 'checking']], $historyComplete);
        $this->predateLiabilities($id);

        return $id;
    }

    /**
     * Every link of the scene.
     *
     * @return array<string, array{0: User, 1: string, 2: string, 3: string}> label => [owner, id, error of both endpoints, what the completion answers]
     */
    private function scene(): array
    {
        $scene = [];
        $owner = $this->owner;
        $this->useScript();

        // The institution row says the institution lacks the product, written by a real health check. The
        // row is the owner's own, so this owner has no other link, and the check runs before any other exists.
        $noInstitution = $this->makeUser();
        $this->sentinelCredentials($noInstitution);
        $id = $this->cardLink($noInstitution, 'noinst');
        $this->grantByHealthCheck($this->plaid, products: ['transactions'], institutionProducts: ['transactions']);
        $flag = DB::table('plaid_institutions')->where('user_id', $noInstitution->id)->value('supports_liabilities');
        $this->assertNotNull($flag, 'premise: the check wrote the flag');
        $this->assertSame(0, (int) $flag, 'premise: the institution is known not to offer it');
        $scene['institution lacks it'] = [$noInstitution, $id, 'product_unavailable', 'nothing_to_confirm'];

        $scene['first history running'] = [$owner, $this->cardLink($owner, 'history', false), 'waiting', '409'];
        $scene['deposit accounts only'] = [$owner, $this->predated($this->linkAccountsLink($owner, $this->plaid, 'deposits', [['checking', 'depository', 'checking'], ['savings', 'depository', 'savings']])), 'no_accounts', 'nothing_to_confirm'];

        $id = $this->cardLink($owner, 'consented');
        $this->recordConsent([$id]);
        $scene['already consented'] = [$owner, $id, 'already_consented', 'already_consented'];

        $id = $this->cardLink($owner, 'planmemo');
        $this->planOrInstitutionMemo($id, 'INVALID_PRODUCT');
        $scene['live plan memo'] = [$owner, $id, 'product_unavailable', 'nothing_to_confirm'];

        $id = $this->cardLink($owner, 'instmemo');
        $this->planOrInstitutionMemo($id, 'PRODUCTS_NOT_SUPPORTED', Carbon::now()->addDays(7)->addSecond());
        $scene['live institution memo'] = [$owner, $id, 'product_unavailable', 'nothing_to_confirm'];

        $login = $this->cardLink($owner, 'login');
        DB::table('plaid_item_sync_states')->where('plaid_item_id', $login)->update(['status' => 'needs_attention', 'attention_reason' => 'ITEM_LOGIN_REQUIRED']);
        $scene['needs attention'] = [$owner, $login, 'needs_repair', '409'];

        $unavailable = $this->cardLink($owner, 'txunavail');
        DB::table('plaid_item_sync_states')->where('plaid_item_id', $unavailable)->update(['status' => 'needs_attention', 'attention_reason' => 'transactions_unavailable']);
        $scene['transactions unavailable'] = [$owner, $unavailable, 'needs_repair', '409'];

        $expired = $this->cardLink($owner, 'expired');
        DB::table('plaid_items')->where('id', $expired)->update(['consent_expires_at' => Carbon::now()->subDay(), 'health_checked_at' => Carbon::now()]);
        $scene['consent expired overlay'] = [$owner, $expired, 'needs_repair', '409'];

        $id = $this->cardLink($owner, 'nosecret');
        DB::table('plaid_item_secrets')->where('plaid_item_id', $id)->delete();
        $scene['peer without a secret'] = [$owner, $id, 'other_node', '409'];

        $id = $this->cardLink($owner, 'nostate');
        DB::table('plaid_item_sync_states')->where('plaid_item_id', $id)->delete();
        $scene['no sync state'] = [$owner, $id, 'link_unavailable', '409'];

        $id = $this->cardLink($owner, 'ended');
        DB::table('plaid_items')->where('id', $id)->update(['disconnected_at' => Carbon::now()]);
        $scene['removed with its data kept'] = [$owner, $id, 'link_unavailable', '409'];

        $kept = $this->cardLink($owner, 'kept');
        $this->plaid->route('/item/remove', PlaidResponses::itemRemove());
        $this->actingAs($owner, 'api')->deleteJson($this->api('/items/'.$kept.'?keep_data=true'))->assertStatus(202);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $scene['disconnected'] = [$owner, $kept, 'link_unavailable', '409'];

        // Another owner whose keys were deleted, a third whose keys changed.
        $deleter = $this->makeUser();
        $this->sentinelCredentials($deleter);
        $id = $this->cardLink($deleter, 'keysgone');
        $this->actingAs($deleter, 'api')->deleteJson($this->api('/credentials'))->assertSuccessful();
        $scene['keys missing'] = [$deleter, $id, 'keys_changed', '409'];

        $changer = $this->makeUser();
        $this->sentinelCredentials($changer);
        $id = $this->cardLink($changer, 'keyschanged');
        $this->actingAs($changer, 'api')->putJson($this->api('/credentials'), [
            'environment' => 'sandbox', 'client_id' => self::SENTINEL_CLIENT_ID.'-OTHER', 'secret' => '', 'redirect_uri' => null,
        ])->assertOk();
        $scene['keys changed'] = [$changer, $id, 'keys_changed', '409'];

        // A fourth owner whose keys were refused the product by Plaid when a new link's token was asked for.
        $refused = $this->makeUser();
        $this->sentinelCredentials($refused);
        $id = $this->cardLink($refused, 'planrefused');
        $this->useStandIn();
        $this->tokenAnswers(
            ['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'INVALID_INPUT', 'error_code' => 'INVALID_PRODUCT'],
            $this->tokenOk('link-sandbox-after-refusal'),
        );
        $this->actingAs($refused, 'api')->postJson($this->api('/link-token'), [])->assertOk();
        $this->assertSame(1, DB::table('plaid_product_refusals')->where('user_id', $refused->id)->count(), 'premise: Plaid\'s refusal was remembered for the keys');
        $scene['live keys refusal'] = [$refused, $id, 'product_unavailable', 'nothing_to_confirm'];

        // Requested last: linking another link runs a real worker over the queue, which would run its job.
        $this->useScript();
        $removing = $this->cardLink($owner, 'removing');
        $this->actingAs($owner, 'api')->deleteJson($this->api('/items/'.$removing.'?keep_data=true'))->assertStatus(202);
        $this->assertSame('removing', DB::table('plaid_item_sync_states')->where('plaid_item_id', $removing)->value('status'), 'premise');
        $scene['removing'] = [$owner, $removing, 'link_unavailable', '409'];

        return $scene;
    }

    private function predated(string $itemId): string
    {
        $this->predateLiabilities($itemId);

        return $itemId;
    }

    #[Test]
    public function in_every_state_of_the_offer_rule_the_action_is_not_offered_both_endpoints_refuse_and_plaid_is_never_called(): void
    {
        $scene = $this->scene();
        $this->useStandIn();
        $this->tokenAnswers($this->tokenOk());
        $this->itemAnswers($this->itemReports());
        $scripted = $this->plaid->requestCount();
        $standIn = count($this->server->requests());

        foreach ($scene as $label => [$user, $id, $error, $completion]) {
            $item = $this->listedItem($user, $id);
            $this->assertFalse($item['liabilities']['consent_offered'], "{$label}: not offered");

            $start = $this->startConsent($id, $user);
            $start->assertStatus(409);
            $this->assertSame($error, $start->json('error'), "{$label}: the start's refusal");

            $finish = $this->finishConsent($id, $user);
            if ($completion === '409') {
                $finish->assertStatus(409);
                $this->assertSame($error, $finish->json('error'), "{$label}: the completion's refusal");
            } else {
                $this->assertConsentOutcome($finish, $completion);
            }
            $this->assertNull($this->stepOf($id), "{$label}: no step was started");
        }

        $this->assertSame($scripted, $this->plaid->requestCount(), 'no scripted Plaid call was made');
        $this->assertSame($standIn, count($this->server->requests()), 'no call reached the stand-in either');
    }

    #[Test]
    public function the_refusals_carry_the_sentences_and_times_the_screen_shows(): void
    {
        $scene = $this->scene();

        $refusal = fn (string $label) => $this->startConsent($scene[$label][1], $scene[$label][0]);

        $this->assertSame(ConsentCatalog::NEEDS_REPAIR, $refusal('needs attention')->json('message'));
        $this->assertSame(ConsentCatalog::NEEDS_REPAIR, $refusal('consent expired overlay')->json('message'));
        $this->assertSame(LinkAvailability::KEYS_CHANGED_MESSAGE, $refusal('keys changed')->json('message'));

        $institution = $refusal('institution lacks it');
        $this->assertSame('institution', $institution->json('reason'));
        $this->assertArrayHasKey('retry_at', $institution->json());
        $this->assertNull($institution->json('retry_at'), 'the institution\'s report has no time to ask again');
        $this->assertSame(OnDemandCatalog::INSTITUTION_UNSUPPORTED_MESSAGES['liabilities'], $institution->json('message'));

        $plan = $refusal('live keys refusal');
        $this->assertSame('plan', $plan->json('reason'));
        $this->assertSame(OnDemandCatalog::PLAN_MESSAGES['liabilities'], $plan->json('message'));
        $this->assertSame(
            Carbon::parse(DB::table('plaid_product_refusals')->value('retry_at'))->toIso8601ZuluString(),
            $plan->json('retry_at'),
            'the time the refusal can be asked again'
        );

        $memo = $refusal('live institution memo');
        $this->assertSame('institution', $memo->json('reason'));
        $this->assertSame(Carbon::now()->addDays(7)->addSecond()->toIso8601ZuluString(), $memo->json('retry_at'));
    }

    #[Test]
    public function active_failed_and_history_complete_syncing_links_with_a_card_are_offered_it_whatever_the_institution_flag_is(): void
    {
        $owner = $this->owner;
        $links = [];
        foreach (['active', 'failed', 'syncing'] as $key) {
            $links[$key] = $this->cardLink($owner, $key);
        }
        DB::table('plaid_item_sync_states')->where('plaid_item_id', $links['failed'])->update(['status' => 'failed']);
        DB::table('plaid_item_sync_states')->where('plaid_item_id', $links['syncing'])->update(['status' => 'syncing_history']);
        // The flag is null (never checked) on two links and true on the third.
        $institutionId = DB::table('plaid_items')->where('id', $links['active'])->value('institution_id');
        DB::table('plaid_institutions')->where('user_id', $owner->id)->where('institution_id', $institutionId)->update(['supports_liabilities' => true]);
        $this->useStandIn();
        $this->tokenAnswers($this->tokenOk());

        foreach ($links as $key => $id) {
            $this->assertTrue($this->listedItem($owner, $id)['liabilities']['consent_offered'], "{$key}: offered");
            $this->startConsent($id)->assertOk();
            $this->assertSame('started', $this->stepOf($id)['state'], "{$key}: the step started");
        }
        $this->assertCount(3, $this->standInCalls(self::TOKEN_PATH));
    }

    #[Test]
    public function a_link_needing_repair_offers_repair_as_before_and_consent_only_after_a_repair_and_a_successful_download(): void
    {
        $id = $this->cardLink($this->owner, 'repair');
        DB::table('plaid_item_sync_states')->where('plaid_item_id', $id)->update(['status' => 'needs_attention', 'attention_reason' => 'ITEM_LOGIN_REQUIRED']);
        $this->useStandIn();
        $this->tokenAnswers($this->tokenOk('link-sandbox-repair'));

        $item = $this->listedItem($this->owner, $id);
        $this->assertSame('needs_attention', $item['status']);
        $this->assertFalse($item['liabilities']['consent_offered']);
        $this->startConsent($id)->assertStatus(409)->assertJsonPath('error', 'needs_repair');
        $repair = $this->actingAs($this->owner, 'api')->postJson($this->api('/link-token'), ['item_id' => $id, 'mode' => 'repair']);
        $repair->assertOk();
        $this->assertSame('link-sandbox-repair', $repair->json('link_token'), 'repair works as it did');

        $this->actingAs($this->owner, 'api')->postJson($this->api('/items/'.$id.'/repaired'), ['mode' => 'repair'])->assertOk();
        $this->useScript();
        $this->runQueuedSync($this->plaid, [PlaidResponses::syncPage(nextCursor: 'cursor-repair-3')], $this->accountList('repair'));

        $this->assertSame('active', $this->listedItem($this->owner, $id)['status']);
        $this->assertTrue($this->listedItem($this->owner, $id)['liabilities']['consent_offered'], 'now the step is offered');
        $this->useStandIn();
        $this->tokenAnswers($this->tokenOk());
        $this->startConsent($id)->assertOk();
    }

    public static function badBodies(): array
    {
        return [
            'no product'           => [['mode' => 'consent']],
            'an empty product'     => [['mode' => 'consent', 'product' => '']],
            'an unknown product'   => [['mode' => 'consent', 'product' => 'investments']],
            'a product list'       => [['mode' => 'consent', 'product' => ['liabilities']]],
        ];
    }

    #[DataProvider('badBodies')]
    #[Test]
    public function a_consent_request_without_a_known_product_is_a_422_on_both_endpoints_and_calls_nothing(array $body): void
    {
        $id = $this->preFeatureLink();
        $this->useStandIn();
        $this->tokenAnswers($this->tokenOk());
        $this->itemAnswers($this->itemReports());
        $before = $this->linkSnapshot($id);

        $start = $this->actingAs($this->owner, 'api')->postJson($this->api('/link-token'), $body + ['item_id' => $id]);
        $finish = $this->actingAs($this->owner, 'api')->postJson($this->api('/items/'.$id.'/repaired'), $body);

        $start->assertStatus(422);
        $finish->assertStatus(422);
        $this->assertArrayHasKey('product', $start->json('errors'), 'the start names the product as the problem');
        $this->assertArrayHasKey('product', $finish->json('errors'), 'so does the completion');
        $this->assertCount(0, $this->server->requests());
        $this->assertNull($this->stepOf($id));
        $this->assertSame($before, $this->linkSnapshot($id));
    }
}
