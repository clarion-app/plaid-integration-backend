<?php

namespace Tests\Unit\Models;

use ClarionApp\EloquentMultiChainBridge\EloquentMultiChainBridge;
use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * T013 — the bridge boundary and secret containment of the models
 * (constitution §III v1.5.0, §IV; SC-007). Checked through the trait list
 * and the models' runtime output, never through source text.
 */
class ModelBoundaryTest extends TestCase
{
    #[Test]
    public function only_items_accounts_and_transactions_use_the_bridge(): void
    {
        foreach ([PlaidItem::class, PlaidAccount::class, PlaidTransaction::class] as $bridged) {
            $this->assertContains(
                EloquentMultiChainBridge::class,
                class_uses_recursive($bridged),
                "{$bridged} must be bridged (FR-032)"
            );
        }

        foreach ([PlaidCredential::class, PlaidItemSecret::class, PlaidItemSyncState::class] as $unbridged) {
            $this->assertNotContains(
                EloquentMultiChainBridge::class,
                class_uses_recursive($unbridged),
                "{$unbridged} must never be bridged (constitution §III)"
            );
        }
    }

    #[Test]
    public function the_bridged_models_name_their_streams(): void
    {
        $this->assertSame('plaid_items', $this->streamOf(new PlaidItem()));
        $this->assertSame('plaid_accounts', $this->streamOf(new PlaidAccount()));
        $this->assertSame('plaid_transactions', $this->streamOf(new PlaidTransaction()));
    }

    #[Test]
    public function credential_serialization_contains_neither_the_client_id_nor_the_secret(): void
    {
        $credential = $this->sentinelCredentials($this->makeUser());

        foreach ([json_encode($credential->toArray()), $credential->toJson()] as $out) {
            $this->assertStringNotContainsString(self::SENTINEL_CLIENT_ID, $out);
            $this->assertStringNotContainsString(self::SENTINEL_SECRET, $out);
        }

        // The values are still readable through the model (encrypted cast round trip).
        $this->assertSame(self::SENTINEL_CLIENT_ID, $credential->client_id);
        $this->assertSame(self::SENTINEL_SECRET, $credential->secret);
    }

    #[Test]
    public function item_secret_serialization_does_not_contain_the_access_token(): void
    {
        $secret = $this->makeItemSecret();

        foreach ([json_encode($secret->toArray()), $secret->toJson()] as $out) {
            $this->assertStringNotContainsString(self::SENTINEL_ACCESS_TOKEN, $out);
        }

        $this->assertSame(self::SENTINEL_ACCESS_TOKEN, $secret->access_token);
    }

    #[Test]
    public function debug_output_of_each_secret_model_contains_no_sentinel(): void
    {
        $credential = $this->sentinelCredentials($this->makeUser());
        $secret = $this->makeItemSecret();

        // Reading the attribute first puts any decrypted value the model might
        // cache on the object, which is what a careless dump would show.
        $credential->secret;
        $credential->client_id;
        $secret->access_token;

        foreach ([$credential, $secret] as $model) {
            ob_start();
            var_dump($model);
            $dump = (string) ob_get_clean();

            foreach ([
                'var_export' => var_export($model, true),
                'print_r'    => print_r($model, true),
                'var_dump'   => $dump,
            ] as $how => $out) {
                foreach ([self::SENTINEL_CLIENT_ID, self::SENTINEL_SECRET, self::SENTINEL_ACCESS_TOKEN] as $sentinel) {
                    $this->assertStringNotContainsString($sentinel, $out, $how.' of '.get_class($model).' leaks a sentinel');
                }
            }
        }
    }

    #[Test]
    public function the_secret_columns_hold_ciphertext_in_the_raw_row(): void
    {
        $this->sentinelCredentials($this->makeUser());
        $this->makeItemSecret();

        $rawClientId = (string) DB::table('plaid_credentials')->value('client_id');
        $rawSecret = (string) DB::table('plaid_credentials')->value('secret');
        $rawToken = (string) DB::table('plaid_item_secrets')->value('access_token');

        $this->assertNotSame('', $rawSecret);
        $this->assertStringNotContainsString(self::SENTINEL_CLIENT_ID, $rawClientId);
        $this->assertStringNotContainsString(self::SENTINEL_SECRET, $rawSecret);
        $this->assertStringNotContainsString(self::SENTINEL_ACCESS_TOKEN, $rawToken);

        // Ciphertext produced by the app's encrypter, not some other mangling.
        $this->assertSame(self::SENTINEL_SECRET, decrypt($rawSecret, false));
        $this->assertSame(self::SENTINEL_ACCESS_TOKEN, decrypt($rawToken, false));
    }

    private function makeItemSecret(): PlaidItemSecret
    {
        $secret = new PlaidItemSecret();
        $secret->forceFill([
            'plaid_item_id' => (string) Str::uuid(),
            'user_id'       => (string) Str::uuid(),
            'access_token'  => self::SENTINEL_ACCESS_TOKEN,
        ])->save();

        return $secret->fresh();
    }

    private function streamOf(object $model): ?string
    {
        if (!property_exists($model, 'stream')) {
            return null;
        }

        return (new \ReflectionProperty($model, 'stream'))->getValue($model);
    }
}
