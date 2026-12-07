<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidActionMemo;
use ClarionApp\PlaidIntegration\Models\PlaidConsentStep;
use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidStatementCheck;
use ClarionApp\PlaidIntegration\Models\PlaidStatementDownload;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The claim of one statement document's download, in one transaction and
 * before any HTTP call. Lock order: sync state, then the check row, then the
 * download row; the check row and the download row are inserted first (INSERT
 * IGNORE on their unique keys) and only then locked.
 *
 * It also holds the time bound of a download that the claim and the screen
 * both read.
 */
final class StatementDownloadClaims
{
    /** Seconds added to the download and connect timeouts. */
    public const IN_PROGRESS_MARGIN_SECONDS = 60;

    private const PRODUCT = 'statements';

    /** How long a download that has not finished still counts as running. */
    public static function inProgressBound(): int
    {
        return (int) config('plaid-integration.statements_download_timeout_seconds', 90)
            + (int) config('plaid-integration.statements_http_connect_timeout_seconds', 10)
            + self::IN_PROGRESS_MARGIN_SECONDS;
    }

    /**
     * The most a stored file can exceed its plaintext: header 68 bytes, then
     * 21 bytes per chunk (length and tag) with one chunk more for a final tag
     * on an exact multiple.
     */
    public static function overheadBytes(): int
    {
        $cap = self::documentCap();

        return 68 + 21 * ((int) ceil($cap / 65536) + 1);
    }

    public static function documentCap(): int
    {
        return (int) config('plaid-integration.statements_max_document_bytes', 26214400);
    }

    public static function storageBound(): int
    {
        return (int) config('plaid-integration.statements_storage_bytes', 5368709120);
    }

    /** Whether a download claim set at $startedAt still counts as running at $now. */
    public static function inProgress(?Carbon $startedAt, Carbon $now): bool
    {
        return $startedAt !== null && $now->getTimestamp() < $startedAt->getTimestamp() + self::inProgressBound();
    }

    public function claim(string $itemId, Carbon $now): ?StatementDownloadClaim
    {
        $now = $now->copy()->startOfSecond();
        $changed = false;

        $claim = DB::transaction(function () use ($itemId, $now, &$changed) {
            // 1. The sync state is the first lock.
            $state = PlaidItemSyncState::where('plaid_item_id', $itemId)->lockForUpdate()->first();
            if ($state === null) {
                return null;
            }

            // 2. Plain reads: the link, the keys, the token, the accounts.
            $item = PlaidItem::find($itemId);
            if ($item === null) {
                return null;
            }
            $credential = PlaidCredential::where('user_id', (string) $item->user_id)->first();
            $secret = PlaidItemSecret::where('plaid_item_id', $itemId)->first();
            $keysChanged = LinkAvailability::keysChangedAgainst($item, LinkAvailability::fingerprintOf($credential));
            $accounts = PlaidAccount::where('plaid_item_id', $itemId)->get();

            if ($credential === null || $secret === null
                || StatementEligibility::refusal($item, $state, $keysChanged, true, StatementAccounts::hasAny($accounts), $now) !== null) {
                return null;
            }

            // 3. A live "not available" memo holds downloads off as it holds checks off.
            $grantedAt = PlaidConsentStep::where('plaid_item_id', $itemId)
                ->where('product', self::PRODUCT)
                ->where('outcome', 'granted')
                ->first()?->confirmed_at;
            $memo = PlaidActionMemo::where('plaid_item_id', $itemId)
                ->where('action', OnDemandCatalog::ACTION_STATEMENTS)
                ->first();
            if (ConsentAvailability::liveMemo($memo, $grantedAt, $now) !== null) {
                return null;
            }

            // 4. Insert first, then lock.
            PlaidStatementCheck::insertOrIgnore([[
                'id'            => (string) Str::uuid(),
                'plaid_item_id' => $itemId,
                'state'         => 'idle',
                'created_at'    => $now,
                'updated_at'    => $now,
            ]]);
            $check = PlaidStatementCheck::where('plaid_item_id', $itemId)->lockForUpdate()->first();
            if ($check === null) {
                return null;
            }

            // The queued job is running now, whatever it finds: the slot is free again.
            if ($check->download_queued_at !== null) {
                $check->forceFill(['download_queued_at' => null])->save();
            }

            // 5. One download per link: a claim within its bound is still running.
            if ($check->download_attempt_id !== null && self::inProgress($check->download_started_at, $now)) {
                return null;
            }

            // 6. The store gate, conservative: a document that could not fit is never requested.
            $usage = (int) DB::table('plaid_statement_downloads')->where('outcome', 'stored')->sum('file_bytes');
            if ($usage + self::documentCap() + self::overheadBytes() > self::storageBound()) {
                if ($check->storage_full_at === null) {
                    $check->forceFill(['storage_full_at' => $now])->save();
                    $changed = true;
                }

                return null;
            }

            // 7. The newest period first among the documents that are due.
            $chosen = DB::table('plaid_statements as s')
                ->leftJoin('plaid_statement_downloads as d', 'd.statement_id', '=', 's.id')
                ->where('s.plaid_item_id', $itemId)
                ->whereNull('s.deleted_at')
                ->where('s.document_state', 'waiting')
                ->where(fn ($q) => $q->whereNull('d.statement_id')
                    ->orWhereNull('d.outcome')
                    ->orWhere('d.next_attempt_at', '<=', $now))
                ->orderByRaw('CASE WHEN s.period_year IS NULL THEN 1 ELSE 0 END')
                ->orderByDesc('s.period_year')
                ->orderByDesc('s.period_month')
                ->orderBy('s.plaid_statement_id')
                ->first(['s.id', 's.plaid_statement_id']);
            if ($chosen === null) {
                if ($check->storage_full_at !== null) {
                    $check->forceFill(['storage_full_at' => null])->save();
                    $changed = true;
                }

                return null;
            }

            // 8. Insert first, then lock; the row may have been settled meanwhile.
            PlaidStatementDownload::insertOrIgnore([[
                'statement_id'  => (string) $chosen->id,
                'plaid_item_id' => $itemId,
                'attempts'      => 0,
                'created_at'    => $now,
                'updated_at'    => $now,
            ]]);
            $download = PlaidStatementDownload::where('statement_id', (string) $chosen->id)->lockForUpdate()->first();
            if ($download === null
                || ($download->outcome !== null && ($download->next_attempt_at === null || $download->next_attempt_at->getTimestamp() > $now->getTimestamp()))) {
                return null;
            }

            // 9. Write the attempt on both rows.
            $attemptId = (string) Str::uuid();
            $download->forceFill([
                'attempts'         => (int) $download->attempts + 1,
                'first_attempt_at' => $download->first_attempt_at ?? $now,
                'last_attempt_at'  => $now,
                'attempt_id'       => $attemptId,
            ])->save();
            $check->forceFill([
                'download_attempt_id'   => $attemptId,
                'download_statement_id' => (string) $chosen->id,
                'download_started_at'   => $now,
                'download_queued_at'    => null,
            ])->save();
            $changed = true;

            return new StatementDownloadClaim(
                $attemptId,
                $item,
                (string) $chosen->id,
                (string) $chosen->plaid_statement_id,
                $credential,
                (string) $secret->access_token,
            );
        });

        if ($changed) {
            $userId = PlaidItem::where('id', $itemId)->value('user_id');
            if (is_string($userId)) {
                StatementBroadcast::send($userId, $itemId);
            }
        }

        return $claim;
    }
}
