<?php

namespace Tests\Feature\Concerns;

use ClarionApp\Backend\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\PlaidStandInServer;
use Tests\Support\ScriptedPlaidTransport;

/**
 * A link whose statements Plaid answers from the local stand-in through the
 * real Guzzle client: the stand-in's list starts with no statements and each
 * test adds the ones it needs, with the issue dates it needs. The link is made
 * the way a user makes it (POST /items and its queued first download, against
 * the scripted transport) and the stand-in is bound afterwards. Open accounts
 * of the statement type are acc-checking and acc-savings; acc-closed is closed
 * by a real accounts update.
 *
 * For a Tests\TestCase; it brings DownloadsStatements along.
 */
trait RefreshesStatements
{
    use DownloadsStatements;

    protected const REFRESH_T0 = '2026-12-06 09:00:00';

    protected const DAY_SECONDS = 86400;

    protected User $owner;
    protected ScriptedPlaidTransport $plaid;
    protected PlaidStandInServer $server;
    protected Carbon $t0;

    /** @var list<array{account_id: string, statement: array}> what the stand-in's list adds */
    protected array $addedStatements = [];

    protected function setUpRefresh(string $at = self::REFRESH_T0): void
    {
        $this->travelTo(Carbon::parse($at));
        $this->t0 = Carbon::now()->startOfSecond();
        $this->owner = $this->makeUser();
        $this->sentinelCredentials($this->owner);
        $this->plaid = $this->scriptPlaidRoutes();
        $this->addedStatements = [];
    }

    /**
     * The consenting link with its closed account closed, and a stand-in that
     * lists no statement (until addStatement()) and accepts refreshes.
     */
    protected function refreshLink(): string
    {
        $itemId = $this->linkWithStatementAccounts($this->owner, $this->plaid);
        $accounts = array_values(array_filter(
            PlaidResponses::statementAccountList(),
            fn (array $account) => $account['account_id'] !== 'acc-closed'
        ));
        $this->syncAgain($itemId, $this->plaid, [PlaidResponses::syncPage(nextCursor: 'cursor-refresh-2', updateStatus: 'HISTORICAL_UPDATE_COMPLETE')], $accounts);
        $closed = DB::table('plaid_accounts')->where('plaid_item_id', $itemId)->where('plaid_account_id', 'acc-closed')->first();
        $this->assertNotNull($closed, 'premise: the closed account exists');
        $this->assertNotNull($closed->closed_at, 'premise: a real accounts update closed it');
        $this->recordStatementConsent([$itemId]);

        $this->server = $this->startPlaidStandIn();
        $this->server->scriptFor(self::STATEMENTS_LIST_PATH, $this->okList());
        $this->server->scriptFor(self::STATEMENTS_REFRESH_PATH, ['mode' => 'statements_refresh']);
        $this->server->scriptFor(self::STATEMENTS_DOWNLOAD_PATH, ['mode' => 'statement_pdf']);
        $this->server->bind($this->app, 2.0);

        return $itemId;
    }

    /** @return array<string, mixed> the stand-in's list with no statement but those added */
    protected function okList(): array
    {
        return ['mode' => 'statements_list', 'no_statements' => true];
    }

    /** @return array<string, mixed> a temporary failure of Plaid's */
    protected function serverFailure(): array
    {
        return ['mode' => 'plaid_error', 'status' => 500, 'error_type' => 'API_ERROR', 'error_code' => 'INTERNAL_SERVER_ERROR', 'display_message' => null];
    }

    /** @return array<string, mixed> Plaid still collecting */
    protected function notReadyAnswer(): array
    {
        return ['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'ITEM_ERROR', 'error_code' => 'PRODUCT_NOT_READY', 'display_message' => null];
    }

    /** The stand-in's list now holds a statement of $plaidAccountId issued on $postedOn (the period is that month). */
    protected function addStatement(string $plaidAccountId, string $statementId, string $postedOn, bool $unknownDate = false, ?int $year = null, ?int $month = null): void
    {
        $date = Carbon::parse($postedOn);
        $this->addedStatements[] = ['account_id' => $plaidAccountId, 'statement' => [
            'statement_id' => $statementId,
            'month'        => $month ?? (int) $date->format('n'),
            'year'         => $year ?? (int) $date->format('Y'),
            'date_posted'  => $unknownDate ? null : $date->toDateString(),
        ]];
        $this->server->changeStatements(['add' => $this->addedStatements]);
    }

    protected function at(int $secondsAfterT0): void
    {
        $this->travelTo($this->t0->copy()->addSeconds($secondsAfterT0));
    }

    protected function runAt(int $secondsAfterT0): void
    {
        $this->at($secondsAfterT0);
        $this->runStatementCheck();
    }

    protected function listsAsked(): int
    {
        return count($this->statementRequests($this->server, self::STATEMENTS_LIST_PATH));
    }

    protected function refreshesAsked(): int
    {
        return count($this->refreshBodies());
    }

    /** @return list<array> the bodies of the refresh requests the stand-in saw, in order */
    protected function refreshBodies(): array
    {
        return $this->statementRequests($this->server, self::STATEMENTS_REFRESH_PATH);
    }

    protected function checkRowOf(string $itemId): array
    {
        $row = DB::table('plaid_statement_checks')->where('plaid_item_id', $itemId)->first();
        $this->assertNotNull($row, 'premise: the link has a check row');

        return (array) $row;
    }

    /** The test grants consent again, as a step the owner completed at $at (a later second than the last request owes a check, rule b). */
    protected function grantConsentStep(string $itemId, Carbon $at): void
    {
        $existing = DB::table('plaid_consent_steps')->where('plaid_item_id', $itemId)->where('product', 'statements')->first();
        if ($existing !== null) {
            DB::table('plaid_consent_steps')->where('id', $existing->id)->update(['confirmed_at' => $at, 'outcome' => 'granted', 'updated_at' => $at]);

            return;
        }
        DB::table('plaid_consent_steps')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(), 'plaid_item_id' => $itemId, 'user_id' => (string) $this->owner->id,
            'product' => 'statements', 'state' => 'idle', 'started_at' => $at->copy()->subMinute(), 'confirm_attempts' => 1,
            'confirmed_at' => $at, 'outcome' => 'granted', 'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    protected function today(): string
    {
        return Carbon::now()->toDateString();
    }
}
