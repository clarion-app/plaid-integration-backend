<?php

namespace ClarionApp\PlaidIntegration\Controllers;

use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Plaid\PlaidClientFactory;
use ClarionApp\PlaidIntegration\Plaid\PlaidError;
use ClarionApp\PlaidIntegration\Sync\LinkAvailability;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /link-token (contracts/api.md §POST /link-token; FR-001, FR-006,
 * FR-007). The token is created with the calling user's id as
 * client_user_id. Plaid failures give a fixed plain message, never text from
 * Plaid or the transport.
 *
 * Without item_id the token is for a new link. With item_id it is an
 * update-mode token for the caller's own link (mode repair, the default, or
 * accounts), refused with 409 by LinkAvailability::updateModeRefusal()
 * before Plaid is called (T070).
 */
class LinkTokenController
{
    public const UNAVAILABLE_MESSAGE = 'Plaid could not be reached. Please try again in a few minutes.';

    public function __construct(private readonly PlaidClientFactory $factory)
    {
    }

    /**
     * Start the bank sign-in that connects a new bank or repairs an existing link
     *
     * @operationId plaidIntegration.signIn.start
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'item_id' => ['nullable', 'string', 'max:64'],
            'mode'    => ['nullable', 'string', 'in:repair,accounts'],
        ]);

        $userId = (string) $request->user()->id;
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

        try {
            $token = $this->factory->forCredential($credential)->createLinkToken(
                $userId,
                $accessToken,
                $accessToken !== null && $mode === LinkAvailability::MODE_ACCOUNTS,
            );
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

    public static function unavailable(): JsonResponse
    {
        return response()->json(['error' => 'plaid_unavailable', 'message' => self::UNAVAILABLE_MESSAGE], 502);
    }
}
