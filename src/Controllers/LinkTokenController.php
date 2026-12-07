<?php

namespace ClarionApp\PlaidIntegration\Controllers;

use Carbon\CarbonImmutable;
use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use ClarionApp\PlaidIntegration\Plaid\ConsentCatalog;
use ClarionApp\PlaidIntegration\Plaid\ConsentProducts;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use ClarionApp\PlaidIntegration\Plaid\PlaidClient;
use ClarionApp\PlaidIntegration\Plaid\PlaidClientFactory;
use ClarionApp\PlaidIntegration\Plaid\PlaidError;
use ClarionApp\PlaidIntegration\Sync\ConsentSteps;
use ClarionApp\PlaidIntegration\Sync\LinkAvailability;
use ClarionApp\PlaidIntegration\Sync\ProductRefusals;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * POST /link-token (contracts/api.md §POST /link-token; FR-001, FR-006,
 * FR-007). The token is created with the calling user's id as
 * client_user_id. Plaid failures give a fixed plain message, never text from
 * Plaid or the transport.
 *
 * Without item_id the token is for a new link. With item_id it is an
 * update-mode token for the caller's own link (mode repair, the default, or
 * accounts), refused with 409 by LinkAvailability::updateModeRefusal()
 * before Plaid is called (T070). With mode consent and a product it starts
 * the consent step for that product: update-mode Link that asks the bank for
 * one more permission. It never changes the link itself.
 *
 * A new link's token runs the optional-product ladder described on
 * newLinkToken(): at most 4 /link/token/create calls per click.
 */
class LinkTokenController
{
    public const UNAVAILABLE_MESSAGE = 'Plaid could not be reached. Please try again in a few minutes.';

    public function __construct(
        private readonly PlaidClientFactory $factory,
        private readonly ConsentSteps $consent,
    ) {
    }

    /**
     * Start the bank sign-in that connects a new bank or repairs an existing link
     *
     * @operationId plaidIntegration.signIn.start
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'item_id' => ['nullable', 'required_if:mode,consent', 'string', 'max:64'],
            'mode'    => ['nullable', 'string', 'in:repair,accounts,consent'],
            'product' => ['exclude_unless:mode,consent', 'required', 'string', 'in:'.implode(',', ConsentProducts::CONSENTABLE)],
        ]);

        $userId = (string) $request->user()->id;
        if (($validated['mode'] ?? null) === 'consent') {
            return $this->startConsent($userId, (string) $validated['item_id'], (string) $validated['product']);
        }

        $credential = PlaidCredential::where('user_id', $userId)->first();
        if ($credential === null) {
            return response()->json(['error' => 'credentials_missing'], 409);
        }

        $accessToken = null;
        $mode = $validated['mode'] ?? LinkAvailability::MODE_REPAIR;
        $itemId = $validated['item_id'] ?? null;
        if (is_string($itemId) && $itemId !== '') {
            $item = PlaidItem::where('user_id', $userId)->where('id', $itemId)->with('syncState')->first();
            if ($item === null) {
                return response()->json(['error' => 'not_found'], 404);
            }

            // Update mode (repair or accounts): the state rules come before
            // any Plaid call (contracts/api.md §POST /link-token).
            $refusal = LinkAvailability::updateModeRefusal($item, $item->syncState, $mode, $credential);
            if ($refusal !== null) {
                return response()->json(array_filter($refusal, fn ($v) => $v !== null), 409);
            }

            $accessToken = $item->secret?->access_token;
            if (!is_string($accessToken) || $accessToken === '') {
                return response()->json(['error' => 'link_unavailable'], 409);
            }
        }

        $client = $this->factory->forCredential($credential);
        $accountSelection = $accessToken !== null && $mode === LinkAvailability::MODE_ACCOUNTS;

        try {
            $token = $accessToken === null
                ? $this->newLinkToken($client, $userId, $credential)
                : $client->createLinkToken($userId, $accessToken, $accountSelection);
        } catch (PlaidError) {
            return self::unavailable();
        }

        $linkToken = $token['link_token'] ?? null;
        if (!is_string($linkToken) || $linkToken === '') {
            return self::unavailable();
        }

        return response()->json([
            'link_token' => $linkToken,
            'expiration' => is_string($token['expiration'] ?? null) ? $token['expiration'] : null,
        ]);
    }

    /**
     * The consent step's start (contracts/api.md §POST /link-token, mode
     * consent): the offer rule and the started step come first and call
     * nothing; only then is Plaid asked for a token that adds the product.
     * A refusal from Plaid ends the step with one fixed sentence.
     */
    private function startConsent(string $userId, string $itemId, string $product): JsonResponse
    {
        $item = PlaidItem::where('user_id', $userId)->where('id', $itemId)->first();
        if ($item === null) {
            return response()->json(['error' => 'not_found'], 404);
        }

        $startedAt = Carbon::now()->startOfSecond();
        $refusal = $this->consent->start($item, $product, $startedAt);
        if ($refusal !== null) {
            return response()->json($refusal, 409);
        }

        // The offer rule passed, so the owner's keys and the link's token exist.
        $credential = PlaidCredential::where('user_id', $userId)->first();
        $accessToken = PlaidItemSecret::where('plaid_item_id', $item->id)->first()?->access_token;

        $token = null;
        $refused = null;
        if ($credential !== null && is_string($accessToken) && $accessToken !== '') {
            try {
                $token = $this->factory->forCredential($credential)
                    ->createLinkToken($userId, $accessToken, false, ConsentProducts::updateShape($product, CarbonImmutable::now('UTC')->startOfDay()));
            } catch (PlaidError $error) {
                $token = null;
                $refused = $error;
            }
        }

        $linkToken = is_array($token) ? ($token['link_token'] ?? null) : null;
        if (!is_string($linkToken) || $linkToken === '') {
            $class = $refused === null ? null : OnDemandCatalog::classify($refused, OnDemandCatalog::productOf($product));
            $reason = ($class['kind'] ?? null) === OnDemandCatalog::KIND_UNAVAILABLE ? ($class['reason'] ?? null) : null;
            if ($refused !== null && in_array($reason, [OnDemandCatalog::REASON_PLAN, OnDemandCatalog::REASON_INSTITUTION], true)) {
                return response()->json(
                    $this->consent->markProductUnavailable($item, $product, $startedAt, $reason, $refused->errorCode),
                    409,
                );
            }

            $this->consent->markStartFailed($item, $product, $startedAt);

            return response()->json(['error' => 'plaid_unavailable', 'message' => ConsentCatalog::START_FAILED_MESSAGES[$product] ?? ConsentCatalog::START_FAILED], 502);
        }

        return response()->json([
            'link_token' => $linkToken,
            'expiration' => is_string($token['expiration'] ?? null) ? $token['expiration'] : null,
        ]);
    }

    /**
     * A new link's token asks for every enabled optional product that this
     * owner's keys are not remembered as lacking (explicit or inferred
     * refusal). Plaid's refusal does not say which product it refused, so a
     * plan refusal climbs a ladder, every step classified with the step's
     * product action:
     *
     * 1. S = the enabled, non-refused products, in NEW_LINK_OPTIONAL order.
     *    S empty: one call with transactions only.
     * 2. Call with S. Accepted: done.
     * 3. Refused for the plan: with one product in S remember it and call
     *    with transactions only. With two, call with S[0] alone. Accepted:
     *    remember an inferred refusal for S[1] (stored as `{product}:inferred`,
     *    skipped by the next new link but never hiding the consent action).
     *    Refused for the plan: remember S[0], call with S[1] alone; accepted:
     *    done; refused for the plan: remember S[1] and call with transactions
     *    only.
     * 4. Refused because the institution lacks the product at any step: one
     *    call with transactions only, nothing remembered.
     * 5. Any other failure: thrown, no further call.
     *
     * At most 4 /link/token/create calls per click, and only on the first
     * refused click: the remembered refusals make the next click's S exact.
     * Each refusal is one upsert. With both switches off the refusals are
     * never read. A product can never block linking.
     *
     * @return array<string, mixed>
     *
     * @throws PlaidError
     */
    private function newLinkToken(PlaidClient $client, string $userId, PlaidCredential $credential): array
    {
        $enabled = array_values(array_filter(ConsentProducts::NEW_LINK_OPTIONAL, fn (string $p) => ConsentProducts::onNewLinks($p)));
        if ($enabled === []) {
            return $client->createLinkToken($userId);
        }

        $now = Carbon::now();
        $fingerprint = LinkAvailability::fingerprintOf($credential);
        $refused = ProductRefusals::refusedForNewLink($userId, $fingerprint, $enabled, $now);
        $set = array_values(array_diff($enabled, $refused));
        if ($set === []) {
            return $client->createLinkToken($userId);
        }

        // Returns the token, or the refusal and whether it was for the plan; throws for any other failure.
        $attempt = function (array $products) use ($client, $userId): array {
            try {
                return ['token' => $client->createLinkToken($userId, optionalProducts: $products)];
            } catch (PlaidError $error) {
                $class = OnDemandCatalog::classify($error, OnDemandCatalog::productOf(end($products)));
                if (($class['kind'] ?? null) !== OnDemandCatalog::KIND_UNAVAILABLE) {
                    throw $error;
                }

                return ['error' => $error, 'plan' => ($class['reason'] ?? null) === OnDemandCatalog::REASON_PLAN];
            }
        };
        $remember = function (string $product, PlaidError $error, bool $inferred = false) use ($userId, $fingerprint, $now): void {
            if ($fingerprint !== null) {
                ProductRefusals::remember($userId, $fingerprint, $product, $error->errorCode, $now, $inferred);
            }
        };

        $first = $attempt($set);
        if (isset($first['token'])) {
            return $first['token'];
        }
        if (!$first['plan']) {
            return $client->createLinkToken($userId);
        }
        if (count($set) === 1) {
            $remember($set[0], $first['error']);

            return $client->createLinkToken($userId);
        }

        $second = $attempt([$set[0]]);
        if (isset($second['token'])) {
            $remember($set[1], $first['error'], true);

            return $second['token'];
        }
        if (!$second['plan']) {
            return $client->createLinkToken($userId);
        }
        $remember($set[0], $second['error']);

        $third = $attempt([$set[1]]);
        if (isset($third['token'])) {
            return $third['token'];
        }
        if ($third['plan']) {
            $remember($set[1], $third['error']);
        }

        return $client->createLinkToken($userId);
    }

    public static function unavailable(): JsonResponse
    {
        return response()->json(['error' => 'plaid_unavailable', 'message' => self::UNAVAILABLE_MESSAGE], 502);
    }
}
