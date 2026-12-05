<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Support\KeyFingerprint;

/**
 * The keys_changed overlay (research R1, R5; data-model.md §Link state
 * machine): a link is in effect needs_attention/keys_changed whenever the
 * user has no keys or their keys' fingerprint differs from the one the link
 * was made with. It is computed when read and never written to the link.
 *
 * Introduced with refresh (T054); T070 extends its use to the Item resource,
 * repair and update-accounts.
 */
final class LinkAvailability
{
    public static function keysChanged(PlaidItem $item, ?PlaidCredential $credential = null): bool
    {
        $credential ??= PlaidCredential::where('user_id', (string) $item->user_id)->first();

        return $credential === null || KeyFingerprint::forCredential($credential) !== $item->key_fingerprint;
    }
}
