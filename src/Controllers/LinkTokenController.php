<?php

namespace ClarionApp\PlaidIntegration\Controllers;

use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Plaid\PlaidClientFactory;
use ClarionApp\PlaidIntegration\Plaid\PlaidError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /link-token (contracts/api.md §POST /link-token; FR-001, FR-006,
 * FR-007). The token is created with the calling user's id as
 * client_user_id. Plaid failures give a fixed plain message, never text from
 * Plaid or the transport.
 *
 * US1 scope (T039): new links. With item_id it makes an update-mode token for
 * the caller's own link; the state rules for repair and accounts mode
 * (409 keys_changed, transactions_unavailable, …) land in T070.
 */
class LinkTokenController
{
    public const UNAVAILABLE_MESSAGE = 'Plaid could not be reached. Please try again in a few minutes.';

    public function __construct(private readonly PlaidClientFactory $factory)
    {
    }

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
        $itemId = $validated['item_id'] ?? null;
        if (is_string($itemId) && $itemId !== '') {
            $item = PlaidItem::where('user_id', $userId)->where('id', $itemId)->first();
            if ($item === null) {
                return response()->json(['error' => 'not_found'], 404);
            }
            $accessToken = $item->secret?->access_token;
            if (!is_string($accessToken) || $accessToken === '') {
                return response()->json(['error' => 'disconnected'], 409);
            }
        }

        try {
            $token = $this->factory->forCredential($credential)->createLinkToken(
                $userId,
                $accessToken,
                $accessToken !== null && ($validated['mode'] ?? null) === 'accounts',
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
