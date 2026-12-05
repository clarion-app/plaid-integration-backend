<?php

namespace ClarionApp\PlaidIntegration\Controllers;

use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Support\KeyFingerprint;
use ClarionApp\PlaidIntegration\Sync\ItemStatusBroadcast;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * The user's own Plaid keys (contracts/api.md §Plaid keys; FR-029 to FR-031,
 * research R1). Responses go through PlaidCredential::toPublicArray(), an
 * allow-list; validation messages are Laravel's defaults, which never echo
 * the input.
 *
 * No link row is written when keys change: keys_changed is an overlay
 * computed when a link is read (data-model.md).
 */
class CredentialController
{
    /**
     * Show whether the owner has saved their Plaid keys, without revealing the secret
     *
     * @operationId plaidIntegration.keys.show
     */
    public function show(Request $request): JsonResponse
    {
        $credential = $this->current($request);

        return response()->json($credential ? $credential->toPublicArray() : ['configured' => false]);
    }

    /**
     * Save or replace the owner's Plaid keys
     *
     * @operationId plaidIntegration.keys.save
     */
    public function upsert(Request $request): JsonResponse
    {
        $credential = $this->current($request);
        $creating = $credential === null;

        $validated = $request->validate([
            'environment'  => ['required', 'string', Rule::in(PlaidCredential::ENVIRONMENTS)],
            'client_id'    => [$creating ? 'required' : 'nullable', 'string', 'max:255'],
            'secret'       => [$creating ? 'required' : 'nullable', 'string', 'max:255'],
            'redirect_uri' => ['nullable', 'string', 'max:512', 'url', 'starts_with:https://'],
        ]);

        if ($creating) {
            $credential = new PlaidCredential();
            $credential->user_id = (string) $request->user()->id;
        }

        try {
            $fingerprintChanged = $this->apply($credential, $validated, $creating);
        } catch (UniqueConstraintViolationException) {
            // Another first save for this user won the race (unique user_id):
            // apply this one to the row it created, as an update.
            $credential = $this->current($request);
            if ($credential === null) {
                throw new \LogicException('The competing key set disappeared.');
            }
            $fingerprintChanged = $this->apply($credential, $validated, false);
        }

        if ($fingerprintChanged) {
            $this->broadcastLinks((string) $credential->user_id);
        }

        return response()->json($credential->toPublicArray());
    }

    /**
     * Delete the owner's saved Plaid keys
     *
     * Removing the keys (FR-030) force-deletes every row of the user's, so no
     * encrypted secret or client id stays at rest (as for an access token,
     * data-model.md PlaidItemSecret).
     *
     * @operationId plaidIntegration.keys.delete
     */
    public function destroy(Request $request): Response
    {
        $userId = (string) $request->user()->id;
        $rows = PlaidCredential::withTrashed()->where('user_id', $userId)->get();
        foreach ($rows as $row) {
            $row->forceDelete();
        }
        if ($rows->isNotEmpty()) {
            $this->broadcastLinks($userId);
        }

        return response()->noContent();
    }

    /**
     * After the fingerprint changes (a switch, a restore, a deletion), tell
     * open screens each link's reported status, which now includes or drops
     * the keys_changed overlay. Nothing is written to any link: the payload is
     * computed when read. Each event() is in its own try/catch
     * (ItemStatusBroadcast), so a broadcast never changes this response.
     */
    private function broadcastLinks(string $userId): void
    {
        PlaidItem::where('user_id', $userId)->orderBy('created_at')->orderBy('id')->get()
            ->each(fn (PlaidItem $item) => ItemStatusBroadcast::send($item));
    }

    /**
     * Write the validated keys to $credential. Returns whether the key
     * fingerprint changed (a switch, a restore or a first save).
     */
    private function apply(PlaidCredential $credential, array $validated, bool $creating): bool
    {
        $credential->environment = $validated['environment'];

        $clientId = $validated['client_id'] ?? null;
        if (is_string($clientId) && $clientId !== '') {
            $credential->client_id = $clientId;
        }

        // A blank secret keeps the stored one and its timestamp.
        $secret = $validated['secret'] ?? null;
        if (is_string($secret) && $secret !== '') {
            $credential->secret = $secret;
            $credential->secret_updated_at = Carbon::now();
        }

        $redirect = $validated['redirect_uri'] ?? null;
        $credential->redirect_uri = is_string($redirect) && $redirect !== '' ? $redirect : null;

        $previousFingerprint = $creating ? null : $credential->getOriginal('key_fingerprint');
        $credential->key_fingerprint = KeyFingerprint::forCredential($credential);
        $credential->save();

        return $previousFingerprint !== $credential->key_fingerprint;
    }

    private function current(Request $request): ?PlaidCredential
    {
        return PlaidCredential::where('user_id', (string) $request->user()->id)->first();
    }
}
