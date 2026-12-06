<?php

namespace ClarionApp\PlaidIntegration\Controllers;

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
                    ->createLinkToken($userId, $accessToken, false, ConsentProducts::updateShape($product));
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
     * A new link's token asks for the optional product unless the switch is
     * off or this owner's keys are remembered as lacking it. A refusal for a
     * plan or institution reason is retried once without the optional
     * product, so the product can never block linking; at most two calls.
     *
     * @return array<string, mixed>
     *
     * @throws PlaidError
     */
    private function newLinkToken(PlaidClient $client, string $userId, PlaidCredential $credential): array
    {
        if (config('plaid-integration.liabilities_on_new_links', true) !== true) {
            return $client->createLinkToken($userId);
        }

        $now = Carbon::now();
        $fingerprint = LinkAvailability::fingerprintOf($credential);
        if (ProductRefusals::live($userId, $fingerprint, OnDemandCatalog::ACTION_LIABILITIES, $now) !== null) {
            return $client->createLinkToken($userId);
        }

        try {
            return $client->createLinkToken($userId, optionalProducts: ConsentProducts::NEW_LINK_OPTIONAL);
        } catch (PlaidError $error) {
            $class = OnDemandCatalog::classify($error, OnDemandCatalog::ACTION_LIABILITIES);
            if (($class['kind'] ?? null) !== OnDemandCatalog::KIND_UNAVAILABLE) {
                throw $error;
            }
            if (($class['reason'] ?? null) === OnDemandCatalog::REASON_PLAN && $fingerprint !== null) {
                ProductRefusals::remember($userId, $fingerprint, OnDemandCatalog::ACTION_LIABILITIES, $error->errorCode, $now);
            }
        }

        return $client->createLinkToken($userId);
    }

    public static function unavailable(): JsonResponse
    {
        return response()->json(['error' => 'plaid_unavailable', 'message' => self::UNAVAILABLE_MESSAGE], 502);
    }
}
