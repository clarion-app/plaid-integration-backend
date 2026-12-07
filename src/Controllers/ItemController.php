<?php

namespace ClarionApp\PlaidIntegration\Controllers;

use ClarionApp\PlaidIntegration\Http\Resources\ItemResource;
use ClarionApp\PlaidIntegration\Jobs\RemovePlaidItemJob;
use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidInstitution;
use ClarionApp\PlaidIntegration\Models\PlaidInstitutionLogo;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use ClarionApp\PlaidIntegration\Models\PlaidItemHealthPoll;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Plaid\ConsentProducts;
use ClarionApp\PlaidIntegration\Plaid\PlaidClientFactory;
use ClarionApp\PlaidIntegration\Plaid\PlaidCountries;
use ClarionApp\PlaidIntegration\Plaid\PlaidError;
use ClarionApp\PlaidIntegration\Support\KeyFingerprint;
use ClarionApp\PlaidIntegration\Sync\BankFetchRequests;
use ClarionApp\PlaidIntegration\Sync\ConsentSteps;
use ClarionApp\PlaidIntegration\Sync\DuplicateLinkDetector;
use ClarionApp\PlaidIntegration\Sync\HealthWriter;
use ClarionApp\PlaidIntegration\Sync\ItemStatusBroadcast;
use ClarionApp\PlaidIntegration\Sync\LinkAvailability;
use ClarionApp\PlaidIntegration\Sync\PollLadder;
use ClarionApp\PlaidIntegration\Sync\SyncDispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Institution links (contracts/api.md §POST /items, §GET /items). Every query
 * is scoped to the caller; another user's link is a 404.
 */
class ItemController
{
    public function __construct(
        private readonly PlaidClientFactory $factory,
        private readonly DuplicateLinkDetector $duplicates,
        private readonly SyncDispatcher $dispatcher,
        private readonly BankFetchRequests $bankFetches,
        private readonly ConsentSteps $consent,
        private readonly HealthWriter $health,
    ) {
    }

    /**
     * List the owner's bank links (connected banks and card issuers) with their accounts, balances, status and last update time
     *
     * @operationId plaidIntegration.links.list
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $items = PlaidItem::where('user_id', (string) $request->user()->id)
            ->with(self::LIST_RELATIONS)
            ->withExists('secret')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        // The caller's institution rows, once, keyed by institution id: never
        // a lookup on institution_id alone, which would cross owners.
        $institutions = PlaidInstitution::where('user_id', (string) $request->user()->id)
            ->get()
            ->keyBy('institution_id');
        $items->each(fn (PlaidItem $item) => $item->setRelation(
            'institution',
            $item->institution_id === null ? null : $institutions->get($item->institution_id),
        ));

        $this->loadLogos($items, (string) $request->user()->id);
        $this->shareFingerprint($items, (string) $request->user()->id);

        return ItemResource::collection($items);
    }

    /**
     * Show one of the owner's bank links by id, with its accounts, balances, status and last update time
     *
     * @operationId plaidIntegration.links.show
     */
    public function show(Request $request, string $id): ItemResource
    {
        $item = PlaidItem::where('user_id', (string) $request->user()->id)
            ->where('id', $id)
            ->with(self::LIST_RELATIONS)
            ->withExists('secret')
            ->firstOrFail();

        $this->loadLogos(collect([$item]), (string) $request->user()->id);
        $this->shareFingerprint(collect([$item]), (string) $request->user()->id);

        return ItemResource::make($item);
    }

    /** The relations an Item is served with, eager-loaded (spec 142: no per-item query). */
    private const LIST_RELATIONS = ['syncState', 'accounts.balanceRead', 'bankFetch', 'actionMemos', 'liabilityRows', 'liabilityCheck', 'investmentCheck', 'investmentReceipts', 'consentSteps', 'statementCheck'];

    /** The owner's key fingerprint, keys refusals and newest stored statements, each read once and set on each item. */
    private function shareFingerprint(iterable $items, string $userId): void
    {
        $credential = PlaidCredential::where('user_id', $userId)->first();
        $fingerprint = LinkAvailability::fingerprintOf($credential);
        ItemResource::shareKeyFingerprint($items, $fingerprint);
        ItemResource::shareKeysRefusal($items, $userId, $fingerprint);
        // One grouped read serves every link's statements block.
        ItemResource::shareStatementsStored($items, $userId);
    }

    /**
     * The owner's institution logos, once, keyed by institution id, set as
     * each link's `institutionLogo` relation (owner-scoped, non-deleted,
     * non-empty).
     *
     * @param iterable<PlaidItem> $items
     */
    private function loadLogos(iterable $items, string $userId): void
    {
        $logos = PlaidInstitutionLogo::where('user_id', $userId)
            ->where('byte_size', '>', 0)
            ->get()
            ->keyBy('institution_id');
        foreach ($items as $item) {
            $item->setRelation('institutionLogo', $item->institution_id === null ? null : $logos->get($item->institution_id));
        }
    }

    /**
     * Request a refresh of one of the owner's bank links: the new transactions Plaid already holds for it are downloaded in the background; it starts no sign-in and does not change the link's connection or accounts
     *
     * POST /items/{id}/refresh (contracts/api.md, FR-012): request a download
     * now through SyncDispatcher. 202 {queued: true}, or {queued: false,
     * reason: already_syncing} when the stamps show one queued or running.
     * 409 when the link is needs_attention (including the keys_changed
     * overlay), removing or disconnected; nothing is requested then.
     *
     * @operationId plaidIntegration.links.refresh
     */
    public function refresh(Request $request, string $id): JsonResponse
    {
        $item = PlaidItem::where('user_id', (string) $request->user()->id)
            ->where('id', $id)
            ->with('syncState')
            ->firstOrFail();

        $status = $item->syncState?->status;
        if ($status === null || in_array($status, SyncDispatcher::UNSYNCABLE_STATUSES, true)) {
            return response()->json(['error' => 'not_syncable', 'status' => $status], 409);
        }
        if (LinkAvailability::keysChanged($item)) {
            return response()->json(['error' => 'not_syncable', 'status' => PlaidItemSyncState::STATUS_NEEDS_ATTENTION, 'attention_reason' => 'keys_changed'], 409);
        }

        $outcome = $this->dispatcher->request((string) $item->id);
        if ($outcome === SyncDispatcher::QUEUED) {
            return response()->json(['queued' => true], 202);
        }
        if ($outcome === SyncDispatcher::ALREADY_SYNCING) {
            return response()->json(['queued' => false, 'reason' => SyncDispatcher::ALREADY_SYNCING], 202);
        }
        if ($outcome === SyncDispatcher::NOT_SYNCABLE) {
            // The state changed between the check above and the dispatcher's lock.
            return response()->json(['error' => 'not_syncable'], 409);
        }

        abort(404);
    }

    /**
     * Ask Plaid to fetch this link's newest transactions from the bank now (billed by Plaid per call); Clarion then downloads the result by itself over the next minutes
     *
     * POST /items/{id}/bank-fetch (contracts/api.md, spec 142): the only way
     * a billed /transactions/refresh call is made. 202 {data: Item} with the
     * fetch in progress once Plaid accepts it; 200 {data: Item} when Plaid
     * answered with an error or the link was removed meanwhile; 409
     * {error, message, retry_at?, status?, attention_reason?} when refused
     * locally, with no Plaid call; 404 for a link that is not the caller's.
     *
     * @operationId plaidIntegration.links.fetchFromBank
     */
    public function fetchFromBank(Request $request, string $id): JsonResponse
    {
        $item = PlaidItem::where('user_id', (string) $request->user()->id)
            ->where('id', $id)
            ->firstOrFail();

        $outcome = $this->bankFetches->request($item, Carbon::now());
        if ($outcome['result'] === BankFetchRequests::REFUSED) {
            $refusal = $outcome['refusal'];
            $refusal['message'] = $refusal['message'] ?? null;

            return response()->json($refusal, 409);
        }

        $item = $this->freshItem($item);

        return ItemResource::make($item)->response()->setStatusCode($outcome['result'] === BankFetchRequests::ACCEPTED ? 202 : 200);
    }

    /** The link as it is now, with everything an Item shows. */
    private function freshItem(PlaidItem $item): PlaidItem
    {
        $fresh = PlaidItem::whereKey($item->id)->with(self::LIST_RELATIONS)->withExists('secret')->firstOrFail();
        $this->shareFingerprint([$fresh], (string) $fresh->user_id);
        $this->loadLogos([$fresh], (string) $fresh->user_id);

        return $fresh;
    }

    /**
     * Confirm that signing in again at the bank worked, so the link is usable again or its accounts are updated
     *
     * POST /items/{id}/repaired (contracts/api.md): called after update-mode
     * Link succeeds, with body {mode: repair|accounts} (default repair).
     *
     * - repair: the link must be needs_attention (not transactions_unavailable)
     *   or have a consent that expires within the warning window or has
     *   expired, and not be under the keys_changed overlay. A needs_attention
     *   link becomes active and its attention and error fields are cleared; a
     *   renewal keeps its status. Either way repaired_at is stamped, one
     *   health recheck is scheduled, and a download is requested through
     *   SyncDispatcher (which refuses needs_attention, so the status is
     *   written first, in the same transaction).
     * - accounts: the link must be active or failed and not under the
     *   overlay. A download is requested; a repeat while one is queued
     *   requests nothing more.
     *
     * - consent (with a product): confirms the consent step started by
     *   POST /link-token. One /item/get decides whether Plaid now reports the
     *   product; only the consented-products record is written. It never
     *   requests a download and never touches the link's status, sync state,
     *   repair stamps, health columns, accounts or transactions. 200
     *   {data: Item, consent: {product, outcome, message}}.
     *
     * Anything else is 409 with nothing written or queued. The rules are
     * LinkAvailability::updateModeRefusal(), re-checked under the row lock.
     *
     * @operationId plaidIntegration.links.confirmUpdate
     */
    public function repaired(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'mode'    => ['nullable', 'string', 'in:repair,accounts,consent'],
            'product' => ['exclude_unless:mode,consent', 'required', 'string', 'in:'.implode(',', ConsentProducts::CONSENTABLE)],
        ]);
        $mode = $validated['mode'] ?? LinkAvailability::MODE_REPAIR;

        $item = PlaidItem::where('user_id', (string) $request->user()->id)
            ->where('id', $id)
            ->firstOrFail();
        if ($mode === 'consent') {
            return $this->completeConsent($item, (string) $validated['product']);
        }
        $credential = PlaidCredential::where('user_id', (string) $item->user_id)->first();

        $refusal = DB::transaction(function () use ($item, $mode, $credential) {
            $state = PlaidItemSyncState::where('plaid_item_id', $item->id)->lockForUpdate()->first();

            $refusal = LinkAvailability::updateModeRefusal($item, $state, $mode, $credential);
            if ($refusal !== null) {
                return $refusal;
            }

            if ($mode === LinkAvailability::MODE_REPAIR) {
                // Only a link that needed attention is rewritten; a renewal
                // of an expiring consent keeps its status, error and retries.
                if ($state->status === PlaidItemSyncState::STATUS_NEEDS_ATTENTION) {
                    $state->status = PlaidItemSyncState::STATUS_ACTIVE;
                    $state->attention_reason = null;
                    $state->last_error_code = null;
                    $state->last_error_message = null;
                    $state->retry_count = 0;
                    $state->next_retry_at = null;
                    $state->save();
                }

                $this->recordRepair($item);
            }

            $outcome = $this->dispatcher->request((string) $item->id);
            if (!in_array($outcome, [SyncDispatcher::QUEUED, SyncDispatcher::ALREADY_SYNCING], true)) {
                // Cannot happen under the lock (active/failed are syncable);
                // refuse rather than report a download that was not requested.
                throw new \LogicException('SyncDispatcher refused a repaired link: '.$outcome);
            }

            return null;
        });

        if ($refusal !== null) {
            return response()->json(array_filter($refusal, fn ($v) => $v !== null), 409);
        }

        $item = $item->fresh(self::LIST_RELATIONS);
        ItemStatusBroadcast::send($item);

        return ItemResource::make($item)->response()->setStatusCode(200);
    }

    /**
     * The consent step's completion: claim one confirmation, ask Plaid with
     * no transaction open, store only the consented-products record, finish
     * the step. A failed question leaves the link exactly as it was.
     */
    private function completeConsent(PlaidItem $item, string $product): JsonResponse
    {
        $claim = $this->consent->claimConfirmation($item, $product, Carbon::now());
        if ($claim->refusal !== null) {
            return response()->json($claim->refusal, 409);
        }
        if ($claim->outcome !== null) {
            return $this->consentAnswer($item, $product, $claim->outcome);
        }

        $attemptId = (string) $claim->attemptId;
        $askedAt = $claim->askedAt;

        try {
            $response = $this->factory->forHealthChecks($claim->credential)->getItem($claim->accessToken());
        } catch (PlaidError $error) {
            $this->consent->releaseConfirmation($item, $product, $attemptId, $error->errorCode);

            return $this->consentAnswer($item, $product, ConsentSteps::UNCONFIRMED);
        } catch (\Throwable) {
            $this->consent->releaseConfirmation($item, $product, $attemptId, PlaidError::CODE_UNKNOWN);

            return $this->consentAnswer($item, $product, ConsentSteps::UNCONFIRMED);
        }

        $this->health->consentedProducts($item, $response, $askedAt);
        $outcome = $this->consent->finishConfirmation($item, $product, $attemptId, $askedAt);

        return $this->consentAnswer($item, $product, $outcome);
    }

    private function consentAnswer(PlaidItem $item, string $product, string $outcome): JsonResponse
    {
        return ItemResource::make($this->freshItem($item))->additional([
            'consent' => ['product' => $product, 'outcome' => $outcome, 'message' => ConsentSteps::message($outcome, $product)],
        ])->response()->setStatusCode(200);
    }

    /**
     * Stamp repaired_at and schedule the one post-repair health recheck, in
     * the caller's transaction. The sync-state row is already locked, so the
     * item row is locked second, as every other writer does.
     */
    private function recordRepair(PlaidItem $item): void
    {
        $now = Carbon::now();

        $row = PlaidItem::query()->whereKey($item->id)->lockForUpdate()->first();
        if ($row !== null) {
            $row->repaired_at = $now;
            $row->save();
        }

        $due = $now->copy()->addMinutes((int) config('plaid-integration.repair_recheck_delay_minutes', 2));
        $updated = PlaidItemHealthPoll::where('plaid_item_id', $item->id)->update(['recheck_due_at' => $due, 'updated_at' => $now]);
        if ($updated === 0) {
            PlaidItemHealthPoll::insertOrIgnore([[
                'id'             => (string) Str::uuid(),
                'plaid_item_id'  => $item->id,
                'user_id'        => $item->user_id,
                'recheck_due_at' => $due,
                'created_at'     => $now,
                'updated_at'     => $now,
            ]]);
            PlaidItemHealthPoll::where('plaid_item_id', $item->id)->update(['recheck_due_at' => $due]);
        }
    }

    /**
     * Remove one of the owner's bank links, keeping or deleting its downloaded data as chosen
     *
     * DELETE /items/{id}?keep_data=true|false (contracts/api.md, FR-024;
     * data-model.md §Removal semantics).
     *
     * keep_data is required and must be the literal `true` or `false`. Under
     * lockForUpdate on the sync-state row the link becomes `removing`, the
     * choice and removal_requested_at are stored (the give-up clock is not
     * restarted by a repeat request), and next_retry_at is set one retry step
     * ahead as a safety net, so the sweep re-queues the removal if its job is
     * lost. RemovePlaidItemJob is queued after commit. No Plaid call is made
     * here. Any link may be removed, including a disconnected one (a kept
     * removal, or a link Plaid disconnected). 202 {data: Item}.
     *
     * @operationId plaidIntegration.links.remove
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'keep_data' => ['required', 'string', 'in:true,false'],
        ]);
        $keepData = $validated['keep_data'] === 'true';

        $item = PlaidItem::where('user_id', (string) $request->user()->id)
            ->where('id', $id)
            ->firstOrFail();

        $accepted = DB::transaction(function () use ($item, $keepData) {
            $state = PlaidItemSyncState::where('plaid_item_id', $item->id)->lockForUpdate()->first();
            if ($state === null) {
                return false;
            }

            $now = Carbon::now();
            if ($state->status !== PlaidItemSyncState::STATUS_REMOVING || $state->removal_requested_at === null) {
                $state->removal_requested_at = $now;
                $state->retry_count = 0;
            }
            $state->status = PlaidItemSyncState::STATUS_REMOVING;
            $state->removal_keep_data = $keepData;
            $firstStep = (int) (array_values((array) config('plaid-integration.retry_ladder_minutes', [1]))[0] ?? 1);
            $state->next_retry_at = $now->copy()->addMinutes(max(1, $firstStep));
            $state->save();

            RemovePlaidItemJob::dispatch((string) $item->id)->afterCommit();

            return true;
        });

        if (!$accepted) {
            abort(404);
        }

        $item = $item->fresh(self::LIST_RELATIONS);
        ItemStatusBroadcast::send($item);

        return ItemResource::make($item)->response()->setStatusCode(202);
    }

    /**
     * Save a newly connected bank as one of the owner's links, unless it is already connected
     *
     * Exchange the public token, refuse a duplicate (removing the new Item at
     * Plaid), otherwise store the link, its token and its sync state in one
     * transaction and request the first download after commit.
     *
     * @operationId plaidIntegration.links.create
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'public_token'       => ['required', 'string', 'max:255'],
            'institution'        => ['required', 'array'],
            'institution.id'     => ['nullable', 'string', 'max:255'],
            'institution.name'   => ['required', 'string'],
            'accounts'           => ['present', 'array'],
            'accounts.*.id'      => ['nullable', 'string'],
            'accounts.*.mask'    => ['nullable', 'string'],
            'accounts.*.type'    => ['nullable', 'string'],
            'accounts.*.subtype' => ['nullable', 'string'],
        ]);

        $userId = (string) $request->user()->id;
        $credential = PlaidCredential::where('user_id', $userId)->first();
        if ($credential === null) {
            return response()->json(['error' => 'credentials_missing'], 409);
        }

        $client = $this->factory->forCredential($credential);

        try {
            $exchange = $client->exchangePublicToken($validated['public_token']);
        } catch (PlaidError) {
            return LinkTokenController::unavailable();
        }

        $accessToken = $exchange['access_token'] ?? null;
        $plaidItemId = $exchange['item_id'] ?? null;
        if (!is_string($accessToken) || $accessToken === '' || !is_string($plaidItemId) || $plaidItemId === '') {
            return LinkTokenController::unavailable();
        }

        $institutionId = $validated['institution']['id'] ?? null;
        $existingId = $this->duplicates->existingLinkId($userId, $institutionId, $validated['accounts']);
        if ($existingId !== null) {
            try {
                $client->removeItem($accessToken);
            } catch (PlaidError $e) {
                Log::warning('plaid-integration: could not remove a duplicate Item at Plaid', [
                    'error_code' => $e->errorCode,
                ]);
            }

            return response()->json(['error' => 'already_linked', 'item_id' => $existingId], 409);
        }

        $item = DB::transaction(function () use ($userId, $plaidItemId, $institutionId, $validated, $credential, $accessToken) {
            $item = new PlaidItem();
            $item->user_id = $userId;
            $item->plaid_item_id = $plaidItemId;
            $item->institution_id = $institutionId;
            $item->institution_name = $validated['institution']['name'];
            $item->key_fingerprint = KeyFingerprint::forCredential($credential);
            $item->country_codes = PlaidCountries::encode(PlaidCountries::offered());
            $item->save();

            $secret = new PlaidItemSecret();
            $secret->plaid_item_id = $item->id;
            $secret->user_id = $userId;
            $secret->access_token = $accessToken;
            $secret->save();

            $ladder = array_values((array) config('plaid-integration.readiness_poll_minutes', [1]));
            $state = new PlaidItemSyncState();
            $state->plaid_item_id = $item->id;
            $state->user_id = $userId;
            $state->status = PlaidItemSyncState::STATUS_SYNCING_HISTORY;
            // A new link's first download carries the detail already.
            $state->detail_backfill = 'done';
            $state->readiness_deadline = Carbon::now()->addMinutes(PollLadder::total($ladder));
            $state->save();

            return $item;
        });

        $this->dispatcher->request($item->id);

        $item = $item->fresh(self::LIST_RELATIONS);
        ItemStatusBroadcast::send($item);

        return ItemResource::make($item)->response()->setStatusCode(201);
    }
}
