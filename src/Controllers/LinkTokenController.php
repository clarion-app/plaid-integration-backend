<?php

namespace ClarionApp\PlaidIntegration\Controllers;

use Carbon\CarbonImmutable;
use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use ClarionApp\PlaidIntegration\Plaid\ConsentCatalog;
use ClarionApp\PlaidIntegration\Plaid\ConsentProducts;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use ClarionApp\PlaidIntegration\Plaid\ErrorCatalog;
use ClarionApp\PlaidIntegration\Plaid\LinkLocale;
use ClarionApp\PlaidIntegration\Plaid\LinkTokenCalls;
use ClarionApp\PlaidIntegration\Plaid\PlaidCountries;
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
 * newLinkToken(): at most 6 /link/token/create calls per click (4 for two products or fewer).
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
            return $this->startConsent($request, $userId, (string) $validated['item_id'], (string) $validated['product']);
        }

        $credential = PlaidCredential::where('user_id', $userId)->first();
        if ($credential === null) {
            return response()->json(['error' => 'credentials_missing'], 409);
        }

        $isNewLink = !is_string($request->input('item_id')) || $request->input('item_id') === '';
        if ($isNewLink && PlaidCountries::newLinkRefusal() !== null) {
            return self::countriesUnsupported();
        }

        $accessToken = null;
        $item = null;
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

        $calls = new LinkTokenCalls(
            $this->factory->forCredential($credential),
            $item === null ? LinkLocale::forNewLink($request) : LinkLocale::forExistingLink($item, $request),
        );
        $accountSelection = $accessToken !== null && $mode === LinkAvailability::MODE_ACCOUNTS;

        try {
            $token = $accessToken === null
                ? $this->newLinkToken($calls, $userId, $credential)
                : $calls->create($userId, $accessToken, $accountSelection);
        } catch (PlaidError $error) {
            $countries = $calls->locale()->countryCodes;
            if (ErrorCatalog::isCountryRefusal($error, $countries)) {
                return self::countryNotEnabled();
            }
            if ($accessToken === null && ErrorCatalog::isUnnamedCountryOrProductRefusal($error, $countries)) {
                return self::countryOrProductUnavailable();
            }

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
    private function startConsent(Request $request, string $userId, string $itemId, string $product): JsonResponse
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
        $locale = LinkLocale::forExistingLink($item, $request);
        if ($credential !== null && is_string($accessToken) && $accessToken !== '') {
            try {
                $token = (new LinkTokenCalls($this->factory->forCredential($credential), $locale))
                    ->create($userId, $accessToken, false, ConsentProducts::updateShape($product, CarbonImmutable::now('UTC')->startOfDay()));
            } catch (PlaidError $error) {
                $token = null;
                $refused = $error;
            }
        }

        $linkToken = is_array($token) ? ($token['link_token'] ?? null) : null;
        if (!is_string($linkToken) || $linkToken === '') {
            if (!$locale->isDefaultCountries()) {
                // A token with non-default countries never marks a product unavailable.
                $this->consent->markStartFailed($item, $product, $startedAt);
                if ($refused !== null && ErrorCatalog::isCountryRefusal($refused, $locale->countryCodes)) {
                    return self::countryNotEnabled();
                }

                return response()->json(['error' => 'plaid_unavailable', 'message' => ConsentCatalog::START_FAILED_MESSAGES[$product] ?? ConsentCatalog::START_FAILED], 502);
            }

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
     * last product, and every call whose set holds statements carrying its
     * date object.
     *
     * 1. S = the enabled, non-refused products, in NEW_LINK_OPTIONAL order.
     *    S empty: one call with transactions only.
     * 2. Call with S. Accepted: done.
     * 3. Refused for the plan, L(S): with one product, remember it. With
     *    more, call with the head H (S without its last product t). Accepted:
     *    remember an inferred refusal for t (stored as `{product}:inferred`,
     *    skipped by the next new link but never hiding the consent action).
     *    Refused for the plan: run L(H) first. If it found an accepted set A,
     *    call with A plus t (accepted: done; refused for the plan: remember t
     *    as inferred); otherwise call with t alone (accepted: done; refused
     *    for the plan: remember t). A ladder that found no accepted set ends
     *    with one call with transactions only.
     * 4. Refused because the institution lacks the product at the first
     *    step: one call with transactions only, nothing remembered. At a later
     *    step that step ends, nothing remembered.
     * 5. A refusal with INVALID_FIELD or INVALID_REQUEST of a set holding
     *    statements (its date object was refused): statements is remembered as
     *    inferred and the ladder goes on without it; the same refusal of a set
     *    without statements is thrown as any other failure.
     * 6. Any other failure: thrown, no further call.
     *
     * Two rules sit ahead of the rest. A refusal naming the country field of
     * a token with non-default countries (kind `country`) is handled like an
     * institution refusal: one transactions-only call at the first step, the
     * step ends at a later one, nothing remembered. A language refusal after
     * the English retry is spent ends the click. With non-default countries
     * no refusal is ever remembered: plan, institution and dropped products
     * are left out for this click only.
     *
     * For two products or fewer this is the two-product ladder call for call
     * (at most 4 calls). For three it is at most 6 /link/token/create calls
     * per click, and only on the first refused click: the remembered refusals
     * make the next click's S exact. Each refusal is one upsert. With every
     * switch off the refusals are never read. A product can never block
     * linking.
     *
     * @return array<string, mixed>
     *
     * @throws PlaidError
     */
    private function newLinkToken(LinkTokenCalls $client, string $userId, PlaidCredential $credential): array
    {
        $enabled = array_values(array_filter(ConsentProducts::NEW_LINK_OPTIONAL, fn (string $p) => ConsentProducts::onNewLinks($p)));
        if ($enabled === []) {
            return $client->create($userId);
        }

        $now = Carbon::now();
        $today = CarbonImmutable::now('UTC')->startOfDay();
        $fingerprint = LinkAvailability::fingerprintOf($credential);
        $refused = ProductRefusals::refusedForNewLink($userId, $fingerprint, $enabled, $now);
        $set = array_values(array_diff($enabled, $refused));
        if ($set === []) {
            return $client->create($userId);
        }

        // One call. Returns the token, or the kind of refusal ('country', 'plan', 'institution' or 'dropped') with its error; throws for any other failure.
        $attempt = function (array $products) use ($client, $userId, $today): array {
            try {
                return ['token' => $client->create($userId, optionalProducts: $products, productOptions: ConsentProducts::newLinkOptions($products, $today))];
            } catch (PlaidError $error) {
                // A country refusal (non-default countries only) comes first.
                if (ErrorCatalog::isCountryRefusal($error, $client->locale()->countryCodes)) {
                    return ['error' => $error, 'kind' => 'country'];
                }
                // A language refusal after the English retry is spent ends the click; nothing is remembered.
                if ($client->retriedInEnglish() && ErrorCatalog::isLanguageRefusal($error)) {
                    throw $error;
                }

                $class = OnDemandCatalog::classify($error, OnDemandCatalog::productOf(end($products)));
                if (($class['kind'] ?? null) === OnDemandCatalog::KIND_UNAVAILABLE) {
                    return ['error' => $error, 'kind' => ($class['reason'] ?? null) === OnDemandCatalog::REASON_PLAN ? 'plan' : 'institution'];
                }
                if (in_array('statements', $products, true) && ($error->errorCode === 'INVALID_FIELD' || $error->errorType === 'INVALID_REQUEST')) {
                    return ['error' => $error, 'kind' => 'dropped'];
                }

                throw $error;
            }
        };
        $remember = function (string $product, PlaidError $error, bool $inferred = false) use ($userId, $fingerprint, $now, $client): void {
            if ($fingerprint !== null && $client->locale()->isDefaultCountries()) {
                ProductRefusals::remember($userId, $fingerprint, $product, $error->errorCode, $now, $inferred);
            }
        };

        // L(S) for a set Plaid refused for the plan: the accepted token and its set, or null.
        $ladder = function (array $products, PlaidError $refusal) use (&$ladder, $attempt, $remember): ?array {
            if (count($products) === 1) {
                $remember($products[0], $refusal);

                return null;
            }

            $tail = $products[count($products) - 1];
            $head = array_slice($products, 0, -1);
            $first = $attempt($head);
            if (isset($first['token'])) {
                $remember($tail, $refusal, true);

                return ['token' => $first['token'], 'set' => $head];
            }
            if ($first['kind'] !== 'plan') {
                return null;
            }

            $found = $ladder($head, $first['error']);
            $next = $found === null ? [$tail] : [...$found['set'], $tail];
            $second = $attempt($next);
            if (isset($second['token'])) {
                return ['token' => $second['token'], 'set' => $next];
            }
            if ($second['kind'] === 'plan') {
                $remember($tail, $second['error'], $found !== null);
            } elseif ($second['kind'] === 'dropped') {
                $remember('statements', $second['error'], true);
            }

            return $found;
        };

        $run = function (array $products) use (&$run, $attempt, $remember, $ladder, $client, $userId): array {
            if ($products === []) {
                return $client->create($userId);
            }

            $first = $attempt($products);
            if (isset($first['token'])) {
                return $first['token'];
            }
            if ($first['kind'] === 'dropped') {
                $remember('statements', $first['error'], true);

                return $run(array_values(array_diff($products, ['statements'])));
            }
            if ($first['kind'] === 'institution' || $first['kind'] === 'country') {
                return $client->create($userId);
            }

            return $ladder($products, $first['error'])['token'] ?? $client->create($userId);
        };

        return $run($set);
    }

    public static function countriesUnsupported(): JsonResponse
    {
        return response()->json(['error' => 'countries_unsupported', 'message' => ErrorCatalog::COUNTRY_UNSUPPORTED_MESSAGE], 409);
    }

    public static function countryNotEnabled(): JsonResponse
    {
        return response()->json(['error' => 'country_not_enabled', 'message' => ErrorCatalog::COUNTRY_NOT_ENABLED_MESSAGE], 409);
    }

    public static function countryOrProductUnavailable(): JsonResponse
    {
        return response()->json(['error' => 'country_or_product_unavailable', 'message' => ErrorCatalog::COUNTRY_OR_PRODUCT_MESSAGE], 409);
    }

    public static function unavailable(): JsonResponse
    {
        return response()->json(['error' => 'plaid_unavailable', 'message' => self::UNAVAILABLE_MESSAGE], 502);
    }
}
