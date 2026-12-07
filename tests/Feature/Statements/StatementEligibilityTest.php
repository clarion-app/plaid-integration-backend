<?php

namespace Tests\Feature\Statements;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksStatements;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * Which links the statements command asks Plaid about, and which never cost a
 * request (eligibility rows 1 to 8). Links come from POST /items and the
 * queued download; the unavailable ones are then put out of reach the way the
 * product does it (removal, key deletion, key change, a later download
 * without the account), so the guard is checked against real earlier state.
 * The command is driven through Artisan and Plaid calls are counted at the
 * transport.
 */
class StatementEligibilityTest extends TestCase
{
    use ChecksStatements;

    private const T0 = '2026-12-06 09:00:00';

    private User $owner;
    private ScriptedPlaidTransport $plaid;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
        $this->owner = $this->makeUser();
        $this->sentinelCredentials($this->owner);
        $this->plaid = $this->scriptPlaidRoutes();
    }

    /** Plaid answers each link's list with one statement of that link's checking account. */
    private function answerOneStatementPerLink(): void
    {
        $this->plaid->routeAlways(self::STATEMENTS_LIST_PATH, function ($request) {
            $key = $this->statementLinkKeyOfToken((string) (json_decode((string) $request->getBody(), true)['access_token'] ?? ''));
            $this->statementRequestLog[] = ['path' => self::STATEMENTS_LIST_PATH, 'at' => Carbon::now()->getTimestamp()];

            return PlaidResponses::statementsList([
                PlaidResponses::statementAccount('acc-'.$key.'-checking', [PlaidResponses::statement('stmt-'.$key, 3, 2026, '2026-04-01')]),
            ]);
        });
    }

    /** @return list<string> the access tokens of the list requests, sorted */
    private function askedTokens(): array
    {
        $tokens = array_map(fn (array $body) => (string) ($body['access_token'] ?? ''), $this->statementRequests($this->plaid, self::STATEMENTS_LIST_PATH));
        sort($tokens);

        return $tokens;
    }

    private function nothingChecked(string $itemId): bool
    {
        return DB::table('plaid_statement_checks')->where('plaid_item_id', $itemId)->count() === 0;
    }

    #[Test]
    public function only_links_that_can_still_be_asked_are_asked_and_the_rest_cost_no_request_and_leave_no_check_row(): void
    {
        $plaid = $this->plaid;
        $owner = $this->owner;
        $ids = [];
        // The four that are asked: three by their sync status, one whose only checking account closed.
        foreach (['active', 'failed', 'doneHistory'] as $key) {
            $ids[$key] = $this->linkStatementsLink($owner, $plaid, $key);
        }
        $ids['closedOnly'] = $this->linkStatementsLink($owner, $plaid, 'closedOnly', [['checking', 'depository', 'checking'], ['brokerage', 'investment', 'brokerage']]);
        // The ones that are not.
        $ids['firstHistory'] = $this->linkStatementsLink($owner, $plaid, 'firstHistory', historyComplete: false);
        foreach (['attention', 'removing', 'disconnected', 'ended', 'gone', 'noSecret', 'notConsented', 'extraToken'] as $key) {
            $ids[$key] = $this->linkStatementsLink($owner, $plaid, $key);
        }
        $ids['brokerageAndLoan'] = $this->linkStatementsLink($owner, $plaid, 'brokerageAndLoan', [['brokerage', 'investment', 'brokerage'], ['loan', 'loan', 'student']]);
        $ids['cardOnly'] = $this->linkStatementsLink($owner, $plaid, 'cardOnly', [['card', 'credit', 'credit card']]);

        $deleter = $this->makeUser();
        $this->sentinelCredentials($deleter);
        $ids['keysDeleted'] = $this->linkStatementsLink($deleter, $plaid, 'keysDeleted');
        $changer = $this->makeUser();
        $this->sentinelCredentials($changer);
        $ids['keysChanged'] = $this->linkStatementsLink($changer, $plaid, 'keysChanged');

        $this->recordStatementConsent(array_values($ids));
        DB::table('plaid_items')->where('id', $ids['notConsented'])->update(['consented_products' => 'transactions']);
        DB::table('plaid_items')->where('id', $ids['extraToken'])->update(['consented_products' => 'statements_extra,transactions']);

        // The checking account closes: the next download no longer lists it.
        $this->syncAgain($ids['closedOnly'], $plaid, [PlaidResponses::syncPage(nextCursor: 'cursor-closed-2')], [
            PlaidResponses::account('acc-closedOnly-brokerage', name: 'Fixture brokerage', mask: $this->maskFor('closedOnly-brokerage'), type: 'investment', subtype: 'brokerage'),
        ]);
        $this->assertNotNull(DB::table('plaid_accounts')->where('plaid_account_id', 'acc-closedOnly-checking')->value('closed_at'), 'premise: the checking account is closed');

        DB::table('plaid_item_sync_states')->where('plaid_item_id', $ids['failed'])->update(['status' => 'failed']);
        DB::table('plaid_item_sync_states')->where('plaid_item_id', $ids['doneHistory'])->update(['status' => 'syncing_history']);
        DB::table('plaid_item_sync_states')->where('plaid_item_id', $ids['attention'])->update(['status' => 'needs_attention', 'attention_reason' => 'ITEM_LOGIN_REQUIRED']);

        $plaid->route('/item/remove', PlaidResponses::itemRemove(), PlaidResponses::itemRemove());
        $this->actingAs($owner, 'api')->deleteJson($this->api('/items/'.$ids['disconnected'].'?keep_data=true'))->assertStatus(202);
        $this->workQueueOnce();
        $this->actingAs($owner, 'api')->deleteJson($this->api('/items/'.$ids['gone'].'?keep_data=false'))->assertStatus(202);
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $this->assertNull(PlaidItem::where('id', $ids['gone'])->first(), 'premise: the link removed with its data is gone');

        DB::table('plaid_items')->where('id', $ids['ended'])->update(['disconnected_at' => Carbon::now()]);
        DB::table('plaid_item_secrets')->where('plaid_item_id', $ids['noSecret'])->delete();

        $this->actingAs($deleter, 'api')->deleteJson($this->api('/credentials'))->assertSuccessful();
        $this->actingAs($changer, 'api')->putJson($this->api('/credentials'), [
            'environment' => 'sandbox', 'client_id' => self::SENTINEL_CLIENT_ID.'-OTHER', 'secret' => '', 'redirect_uri' => null,
        ])->assertOk();

        // A peer's link: the bridged rows only (no sync state, no secret), with a checking account and the record.
        $peer = new PlaidItem();
        $peer->forceFill([
            'user_id' => $owner->id, 'plaid_item_id' => 'item-peer', 'institution_id' => 'ins_peer',
            'institution_name' => 'Peer Bank', 'key_fingerprint' => str_repeat('a', 64),
            'consented_products' => 'statements,transactions', 'consented_products_at' => Carbon::now(),
        ])->save();
        $ids['peer'] = (string) $peer->id;
        DB::table('plaid_accounts')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $owner->id, 'plaid_item_id' => $ids['peer'],
            'plaid_account_id' => 'acc-peer-checking', 'name' => 'Peer checking', 'mask' => '9999', 'type' => 'depository', 'subtype' => 'checking',
            'currency_code' => 'USD', 'currency_is_official' => 1, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
        ]);

        // The removal accepted but not yet run (`removing`), requested last.
        $this->actingAs($owner, 'api')->deleteJson($this->api('/items/'.$ids['removing'].'?keep_data=true'))->assertStatus(202);

        $this->assertSame('removing', PlaidItemSyncState::where('plaid_item_id', $ids['removing'])->sole()->status, 'premise');
        $this->assertSame('disconnected', PlaidItemSyncState::where('plaid_item_id', $ids['disconnected'])->sole()->status, 'premise');
        $this->assertNull(PlaidItemSyncState::where('plaid_item_id', $ids['peer'])->first(), 'premise: a peer has no sync state');
        $this->assertSame('statements,transactions', DB::table('plaid_items')->where('id', $ids['active'])->value('consented_products'), 'premise: the record names the product');

        $this->answerOneStatementPerLink();
        $this->runStatementCheck();

        $expected = array_map(fn (string $k) => $this->accessTokenFor($k), ['active', 'failed', 'doneHistory', 'closedOnly']);
        sort($expected);
        $this->assertSame($expected, $this->askedTokens(), 'active, failed, syncing-with-history-complete links and the link whose checking account closed are asked once each; nothing else is');
        foreach (['firstHistory', 'attention', 'removing', 'disconnected', 'ended', 'noSecret', 'notConsented', 'extraToken', 'brokerageAndLoan', 'cardOnly', 'keysDeleted', 'keysChanged', 'peer'] as $key) {
            $this->assertTrue($this->nothingChecked($ids[$key]), "{$key} left no check row");
        }
        $this->assertSame(4, DB::table('plaid_statement_checks')->count(), 'a check row for each asked link only');

        $this->runStatementCheck();
        $this->assertCount(4, $this->statementRequests($this->plaid, self::STATEMENTS_LIST_PATH), 'a second run asks nothing more: the candidate query and the claim agree');
        $this->assertSame([], $this->plaid->unscriptedCalls());
    }

    /**
     * Each link is made eligible, put out of reach, shown to cost nothing,
     * and made eligible again: exactly one request at the next run.
     *
     * @return array<string, array{0: string}>
     */
    public static function reversibleRefusals(): array
    {
        return [
            'not consented'           => ['not_consented'],
            'no statement account'    => ['no_account'],
            'first history running'   => ['first_history'],
            'needs attention'         => ['attention'],
            'no secret on this node'  => ['no_secret'],
            'keys missing'            => ['keys_deleted'],
            'keys changed'            => ['keys_changed'],
        ];
    }

    #[Test]
    #[DataProvider('reversibleRefusals')]
    public function a_link_made_eligible_after_a_refusal_is_asked_exactly_once_at_the_next_run(string $case): void
    {
        $accounts = $case === 'no_account' ? [['brokerage', 'investment', 'brokerage'], ['loan', 'loan', 'student']] : [['checking', 'depository', 'checking']];
        $itemId = $this->linkStatementsLink($this->owner, $this->plaid, 'link', $accounts, historyComplete: $case !== 'first_history');
        $this->recordStatementConsent([$itemId], $case === 'not_consented' ? 'transactions' : 'statements,transactions');
        $this->answerOneStatementPerLink();
        $secret = (array) DB::table('plaid_item_secrets')->where('plaid_item_id', $itemId)->first();
        $this->assertNotEmpty($secret, 'premise: the node holds the secret');

        if ($case === 'attention') {
            DB::table('plaid_item_sync_states')->where('plaid_item_id', $itemId)->update(['status' => 'needs_attention', 'attention_reason' => 'ITEM_LOGIN_REQUIRED']);
        } elseif ($case === 'no_secret') {
            DB::table('plaid_item_secrets')->where('plaid_item_id', $itemId)->delete();
        } elseif ($case === 'keys_deleted') {
            $this->actingAs($this->owner, 'api')->deleteJson($this->api('/credentials'))->assertSuccessful();
        } elseif ($case === 'keys_changed') {
            $this->actingAs($this->owner, 'api')->putJson($this->api('/credentials'), [
                'environment' => 'sandbox', 'client_id' => self::SENTINEL_CLIENT_ID.'-OTHER', 'secret' => '', 'redirect_uri' => null,
            ])->assertOk();
        }

        $this->runStatementCheck();
        $this->assertSame([], $this->statementRequests($this->plaid), 'refused: not one request');
        $this->assertTrue($this->nothingChecked($itemId), 'and no check row');

        if ($case === 'not_consented') {
            $this->recordStatementConsent([$itemId]);
        } elseif ($case === 'no_account') {
            $this->syncAgain($itemId, $this->plaid, [PlaidResponses::syncPage(nextCursor: 'cursor-link-2', updateStatus: 'HISTORICAL_UPDATE_COMPLETE')], [
                PlaidResponses::account('acc-link-brokerage', name: 'Fixture brokerage', mask: $this->maskFor('link-brokerage'), type: 'investment', subtype: 'brokerage'),
                PlaidResponses::account('acc-link-loan', name: 'Fixture loan', mask: $this->maskFor('link-loan'), type: 'loan', subtype: 'student'),
                PlaidResponses::account('acc-link-checking', name: 'Fixture checking', mask: $this->maskFor('link-checking')),
            ]);
        } elseif ($case === 'first_history') {
            $this->syncAgain($itemId, $this->plaid, [PlaidResponses::syncPage(nextCursor: 'cursor-link-2', updateStatus: 'HISTORICAL_UPDATE_COMPLETE')], [
                PlaidResponses::account('acc-link-checking', name: 'Fixture checking', mask: $this->maskFor('link-checking')),
            ]);
        } elseif ($case === 'attention') {
            DB::table('plaid_item_sync_states')->where('plaid_item_id', $itemId)->update(['status' => 'active', 'attention_reason' => null]);
        } elseif ($case === 'no_secret') {
            DB::table('plaid_item_secrets')->insert($secret);
        } elseif ($case === 'keys_deleted') {
            $this->sentinelCredentials($this->owner);
        } elseif ($case === 'keys_changed') {
            $this->actingAs($this->owner, 'api')->putJson($this->api('/credentials'), [
                'environment' => 'sandbox', 'client_id' => self::SENTINEL_CLIENT_ID, 'secret' => '', 'redirect_uri' => null,
            ])->assertOk();
        }

        $this->runStatementCheck();
        $this->assertCount(1, $this->statementRequests($this->plaid, self::STATEMENTS_LIST_PATH), 'eligible again: exactly one request at the next run');
        $this->assertSame(1, DB::table('plaid_statement_checks')->where('plaid_item_id', $itemId)->count());
        $this->runStatementCheck();
        $this->assertCount(1, $this->statementRequests($this->plaid, self::STATEMENTS_LIST_PATH), 'and not another inside the hour');
    }

    #[Test]
    public function an_active_link_under_the_computed_consent_expired_overlay_is_not_asked(): void
    {
        $itemId = $this->linkStatementsLink($this->owner, $this->plaid, 'expiring');
        $expiresAt = Carbon::now()->addHour();
        $this->scriptHealth($this->plaid, item: fn (array $body) => PlaidResponses::itemGet(
            consentExpiresAt: $expiresAt->toIso8601ZuluString(),
            lastSuccess: Carbon::now()->subHour()->toIso8601ZuluString(),
            institutionId: 'ins_fixture_1',
            consentedProducts: ['statements', 'transactions'],
        ));
        $dueAt = DB::table('plaid_item_health_polls')->min('next_check_at');
        if ($dueAt !== null && Carbon::parse($dueAt)->isFuture()) {
            $this->travelTo(Carbon::parse($dueAt)->addMinute());
        }
        $this->runHealthCheck();
        $this->assertSame('statements,transactions', DB::table('plaid_items')->where('id', $itemId)->value('consented_products'), 'premise: the record names the product');
        $this->answerOneStatementPerLink();
        $this->runStatementCheck();
        $this->assertCount(1, $this->statementRequests($this->plaid, self::STATEMENTS_LIST_PATH), 'premise: before the expiry the link is asked');

        $this->travelTo($expiresAt->copy()->addDay()->addHour());
        $item = $this->statementLinkOf($this->owner, $itemId);
        $this->assertSame('needs_attention', $item['status'], 'premise: the overlay as today');
        $this->assertSame('consent_expired', $item['attention_reason']);
        $this->assertSame('paused', $item['statements']['state'], 'the statements block says paused');

        $this->runStatementCheck();
        $this->assertCount(1, $this->statementRequests($this->plaid, self::STATEMENTS_LIST_PATH), 'no request while the permission has run out, however long since the last');
    }
}
