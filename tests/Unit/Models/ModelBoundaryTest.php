<?php

namespace Tests\Unit\Models;

use ClarionApp\EloquentMultiChainBridge\EloquentMultiChainBridge;
use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidTransaction;
use Carbon\CarbonImmutable;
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

    /** The 28 detail columns of data-model.md §Transaction detail (literal copy). */
    private const DETAIL_COLUMNS = [
        'payment_channel', 'merchant_website', 'merchant_entity_id', 'category_confidence',
        'transaction_datetime', 'authorized_datetime', 'check_number', 'account_owner',
        'original_description', 'logo_url', 'category_icon_url',
        'location_address', 'location_city', 'location_region', 'location_postal_code',
        'location_country', 'location_store_number', 'location_lat', 'location_lon',
        'payment_reference_number', 'payment_ppd_id', 'payment_payee', 'payment_payer',
        'payment_by_order_of', 'payment_method', 'payment_processor', 'payment_reason',
        'counterparties',
    ];

    /** Every VARCHAR detail column and its length, copied from data-model.md. */
    private const DETAIL_VARCHAR_BOUNDS = [
        'payment_channel'          => 16,
        'merchant_website'         => 255,
        'merchant_entity_id'       => 64,
        'category_confidence'      => 16,
        'check_number'             => 64,
        'account_owner'            => 255,
        'original_description'     => 512,
        'logo_url'                 => 512,
        'category_icon_url'        => 512,
        'location_address'         => 255,
        'location_city'            => 128,
        'location_region'          => 128,
        'location_postal_code'     => 32,
        'location_country'         => 32,
        'location_store_number'    => 64,
        'payment_reference_number' => 128,
        'payment_ppd_id'           => 128,
        'payment_payee'            => 255,
        'payment_payer'            => 255,
        'payment_by_order_of'      => 255,
        'payment_method'           => 64,
        'payment_processor'        => 128,
        'payment_reason'           => 255,
    ];

    #[Test]
    public function the_transaction_detail_has_twenty_eight_columns_and_every_one_is_fillable(): void
    {
        $this->assertCount(28, self::DETAIL_COLUMNS);

        $fillable = (new PlaidTransaction())->getFillable();
        foreach (self::DETAIL_COLUMNS as $column) {
            $this->assertContains($column, $fillable, "{$column} must be fillable");
        }
    }

    #[Test]
    public function the_two_date_times_read_as_immutable_carbon(): void
    {
        $tx = new PlaidTransaction();
        $tx->setRawAttributes([
            'transaction_datetime' => '2026-12-01 10:15:30',
            'authorized_datetime'  => '2026-12-01 09:00:00',
        ], true);

        $this->assertInstanceOf(CarbonImmutable::class, $tx->transaction_datetime);
        $this->assertInstanceOf(CarbonImmutable::class, $tx->authorized_datetime);
        $this->assertSame('2026-12-01 10:15:30', $tx->transaction_datetime->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function coordinates_read_as_scale_six_decimal_strings_never_floats(): void
    {
        $tx = new PlaidTransaction();
        $tx->setRawAttributes(['location_lat' => 40.740352, 'location_lon' => -73.98765], true);

        $this->assertSame('40.740352', $tx->location_lat);
        $this->assertSame('-73.987650', $tx->location_lon);

        $tx->setRawAttributes(['location_lat' => '40.7403520000', 'location_lon' => '-73.987654'], true);
        $this->assertSame('40.740352', $tx->location_lat);
        $this->assertSame('-73.987654', $tx->location_lon);
    }

    #[Test]
    public function text_bounds_hold_every_varchar_detail_column_at_its_length(): void
    {
        $bounds = (new \ReflectionMethod(PlaidTransaction::class, 'textBounds'))->invoke(new PlaidTransaction());

        foreach (self::DETAIL_VARCHAR_BOUNDS as $column => $length) {
            $this->assertArrayHasKey($column, $bounds, "{$column} must have a bound");
            $this->assertSame($length, $bounds[$column], "{$column} bound");
        }
    }

    #[Test]
    public function counterparties_has_no_array_cast_and_serialises_as_the_raw_string(): void
    {
        $tx = new PlaidTransaction();
        $this->assertArrayNotHasKey('counterparties', $tx->getCasts());

        $json = '[{"name":"Acme","type":"merchant","website":null,"logo_url":null,"entity_id":null,"confidence_level":null}]';
        $tx->setRawAttributes(['counterparties' => $json], true);

        $this->assertSame($json, $tx->counterparties);
        $this->assertSame($json, $tx->toArray()['counterparties']);
    }

    #[Test]
    public function counterparty_list_is_total_and_never_throws(): void
    {
        $tx = new PlaidTransaction();

        foreach ([
            'null'           => null,
            'empty string'   => '',
            'invalid JSON'   => '[{"name":',
            'a JSON object'  => '{"name":"Acme"}',
            'a JSON string'  => '"Acme"',
            'a JSON number'  => '42',
            'a JSON literal' => 'true',
        ] as $label => $raw) {
            $tx->setRawAttributes(['counterparties' => $raw], true);
            $this->assertSame([], $tx->counterpartyList(), "{$label} decodes to an empty list");
        }

        $tx->setRawAttributes(['counterparties' => '[{"name":"Acme","type":"merchant"},{"name":"Bolt"}]'], true);
        $this->assertSame(
            [['name' => 'Acme', 'type' => 'merchant'], ['name' => 'Bolt']],
            $tx->counterpartyList()
        );
    }

    #[Test]
    public function an_account_credit_limit_is_fillable_and_reads_as_a_scale_four_string(): void
    {
        $account = new PlaidAccount();
        $this->assertContains('credit_limit', $account->getFillable());

        $account->setRawAttributes(['credit_limit' => 5000.5], true);
        $this->assertSame('5000.5000', $account->credit_limit);

        $account->setRawAttributes(['credit_limit' => '12000'], true);
        $this->assertSame('12000.0000', $account->credit_limit);

        $account->setRawAttributes(['credit_limit' => null], true);
        $this->assertNull($account->credit_limit);
    }

    #[Test]
    public function a_new_sync_state_defaults_the_backfill_marker_to_done(): void
    {
        $this->assertSame('done', (new PlaidItemSyncState())->detail_backfill);
        $this->assertNull((new PlaidItemSyncState())->detail_backfill_started_at);
    }

    #[Test]
    public function the_backfill_columns_are_fillable_hidden_and_cast(): void
    {
        $state = new PlaidItemSyncState();

        foreach (['detail_backfill', 'detail_backfill_started_at'] as $column) {
            $this->assertContains($column, $state->getFillable(), "{$column} fillable");
            $this->assertContains($column, $state->getHidden(), "{$column} hidden");
        }

        $state->setRawAttributes([
            'detail_backfill'            => 'running',
            'detail_backfill_started_at' => '2026-12-05 08:00:00',
        ], true);

        $this->assertInstanceOf(\Carbon\CarbonInterface::class, $state->detail_backfill_started_at);
        $this->assertArrayNotHasKey('detail_backfill', $state->toArray());
        $this->assertArrayNotHasKey('detail_backfill_started_at', $state->toArray());
        $this->assertArrayNotHasKey('cursor', $state->toArray());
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
