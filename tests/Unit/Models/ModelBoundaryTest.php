<?php

namespace Tests\Unit\Models;

use ClarionApp\EloquentMultiChainBridge\EloquentMultiChainBridge;
use ClarionApp\PlaidIntegration\Casts\PlainDecimalCast;
use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidActionMemo;
use ClarionApp\PlaidIntegration\Models\PlaidBalanceRead;
use ClarionApp\PlaidIntegration\Models\PlaidBankFetch;
use ClarionApp\PlaidIntegration\Models\PlaidCredential;
use ClarionApp\PlaidIntegration\Models\Concerns\CutsPlaidText;
use ClarionApp\PlaidIntegration\Models\PlaidInstitution;
use ClarionApp\PlaidIntegration\Models\PlaidInstitutionLogo;
use ClarionApp\PlaidIntegration\Models\PlaidLogoImage;
use ClarionApp\PlaidIntegration\Models\PlaidMerchantLogo;
use ClarionApp\PlaidIntegration\Models\PlaidInstitutionPoll;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemHealthPoll;
use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidRecurringCheck;
use ClarionApp\PlaidIntegration\Models\PlaidRecurringStream;
use ClarionApp\PlaidIntegration\Models\PlaidTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\SoftDeletes;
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
                "{$unbridged} must never be bridged"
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

    private const HEALTH_COLUMNS = [
        'consent_expires_at', 'bank_last_success_at', 'bank_last_failure_at',
        'health_checked_at', 'health_problem', 'repaired_at',
    ];

    #[Test]
    public function the_six_connection_health_columns_are_fillable_on_an_item(): void
    {
        $fillable = (new PlaidItem())->getFillable();

        foreach (self::HEALTH_COLUMNS as $column) {
            $this->assertContains($column, $fillable, "{$column} must be fillable");
        }
    }

    #[Test]
    public function the_five_health_instants_on_an_item_read_as_datetimes(): void
    {
        $item = new PlaidItem();
        $item->setRawAttributes([
            'consent_expires_at'   => '2027-03-01 12:00:00',
            'bank_last_success_at' => '2026-12-05 08:00:00',
            'bank_last_failure_at' => '2026-12-04 20:30:00',
            'health_checked_at'    => '2026-12-06 09:00:00',
            'repaired_at'          => '2026-12-06 09:30:00',
        ], true);

        foreach (['consent_expires_at', 'bank_last_success_at', 'bank_last_failure_at', 'health_checked_at', 'repaired_at'] as $column) {
            $this->assertInstanceOf(\Carbon\CarbonInterface::class, $item->{$column}, "{$column} reads as a date");
        }
        $this->assertSame('2027-03-01 12:00:00', $item->consent_expires_at->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function an_item_cuts_a_long_health_problem_to_255_characters(): void
    {
        $bounds = (new \ReflectionMethod(PlaidItem::class, 'textBounds'))->invoke(new PlaidItem());
        $this->assertSame(255, $bounds['health_problem'] ?? null);

        $item = new PlaidItem();
        $item->health_problem = str_repeat('é', 300);

        $this->assertSame(255, mb_strlen((string) $item->health_problem, 'UTF-8'));
    }

    #[Test]
    public function an_items_institution_record_is_the_owners_own_row(): void
    {
        $owner = $this->makeUser();
        $other = $this->makeUser();

        $mine = $this->saveInstitution($owner->id, 'ins_shared_1', 'Mine');
        $theirs = $this->saveInstitution($other->id, 'ins_shared_1', 'Theirs');

        $item = new PlaidItem();
        $item->forceFill(['user_id' => $owner->id, 'institution_id' => 'ins_shared_1']);

        $record = $item->institutionRecord();
        $this->assertNotNull($record, 'the owner has a row for this institution');
        $this->assertSame($mine->id, $record->id);
        $this->assertSame('Mine', $record->name);
        $this->assertNotSame($theirs->id, $record->id, 'never another user\'s row for the same institution id');

        $stranger = new PlaidItem();
        $stranger->forceFill(['user_id' => $this->makeUser()->id, 'institution_id' => 'ins_shared_1']);
        $this->assertNull($stranger->institutionRecord(), 'a user with no row of their own gets none');
    }

    #[Test]
    public function an_item_without_an_institution_id_has_no_institution_record(): void
    {
        $owner = $this->makeUser();
        $this->saveInstitution($owner->id, 'ins_shared_1', 'Mine');

        $item = new PlaidItem();
        $item->forceFill(['user_id' => $owner->id, 'institution_id' => null]);

        $this->assertNull($item->institutionRecord());
    }

    #[Test]
    public function the_institution_model_is_bridged_uuid_keyed_and_soft_deleted(): void
    {
        $uses = class_uses_recursive(PlaidInstitution::class);

        $this->assertContains(EloquentMultiChainBridge::class, $uses, 'institution facts are bridged');
        $this->assertContains(HasUuids::class, $uses);
        $this->assertContains(SoftDeletes::class, $uses);
        $this->assertContains(CutsPlaidText::class, $uses);
        $this->assertSame('plaid_institutions', $this->streamOf(new PlaidInstitution()));
    }

    #[Test]
    public function the_institution_model_bounds_its_text_and_casts_its_values(): void
    {
        $bounds = (new \ReflectionMethod(PlaidInstitution::class, 'textBounds'))->invoke(new PlaidInstitution());
        $this->assertSame(['institution_id' => 64, 'name' => 255, 'website' => 512, 'health' => 16], array_intersect_key(
            $bounds,
            ['institution_id' => 1, 'name' => 1, 'website' => 1, 'health' => 1]
        ));

        $institution = new PlaidInstitution();
        $institution->setRawAttributes(['oauth' => 1, 'health_checked_at' => '2026-12-06 09:00:00'], true);
        $this->assertTrue($institution->oauth, 'oauth reads as a boolean');
        $this->assertInstanceOf(\Carbon\CarbonInterface::class, $institution->health_checked_at);

        $institution->setRawAttributes(['oauth' => 0], true);
        $this->assertFalse($institution->oauth);
    }

    #[Test]
    public function an_institution_save_publishes_on_its_own_stream(): void
    {
        $bridge = $this->enableRecordingBridge();

        $this->saveInstitution($this->makeUser()->id, 'ins_fixture_1', 'First Platypus Bank');

        $this->assertContains('plaid_institutions', $bridge->streams());
    }

    #[Test]
    public function the_poll_models_have_uuid_keys_but_no_soft_deletes_and_no_bridge(): void
    {
        foreach ([PlaidItemHealthPoll::class, PlaidInstitutionPoll::class] as $model) {
            $uses = class_uses_recursive($model);

            $this->assertContains(HasUuids::class, $uses, "{$model} has a UUID key");
            $this->assertNotContains(SoftDeletes::class, $uses, "{$model}: a soft-deleted row would keep its unique key and block every later claim");
            $this->assertNotContains(EloquentMultiChainBridge::class, $uses, "{$model} is per-node bookkeeping and never bridged");
        }
    }

    #[Test]
    public function saving_the_poll_rows_publishes_nothing_on_the_bridge(): void
    {
        $user = $this->makeUser();
        $bridge = $this->enableRecordingBridge();

        $itemPoll = new PlaidItemHealthPoll();
        $itemPoll->forceFill([
            'plaid_item_id'        => (string) Str::uuid(),
            'user_id'              => $user->id,
            'next_check_at'        => now()->addHours(12),
            'last_error_code'      => 'RATE_LIMIT_EXCEEDED',
            'consecutive_failures' => 1,
        ])->save();

        $institutionPoll = new PlaidInstitutionPoll();
        $institutionPoll->forceFill([
            'user_id'        => $user->id,
            'institution_id' => 'ins_fixture_1',
            'next_check_at'  => now()->addHours(24),
        ])->save();

        $this->assertNotNull($itemPoll->fresh(), 'premise: the item poll row was written');
        $this->assertNotNull($institutionPoll->fresh(), 'premise: the institution poll row was written');
        $this->assertSame([], $bridge->streams(), 'poll rows publish nothing');
    }

    #[Test]
    public function the_poll_models_read_their_instants_as_dates_and_cut_the_error_code_to_64(): void
    {
        $itemPoll = new PlaidItemHealthPoll();
        $itemPoll->setRawAttributes([
            'next_check_at'    => '2026-12-06 21:00:00',
            'last_attempt_at'  => '2026-12-06 09:00:00',
            'recheck_due_at'   => '2026-12-06 09:02:00',
            'last_recheck_at'  => '2026-12-05 09:02:00',
        ], true);
        foreach (['next_check_at', 'last_attempt_at', 'recheck_due_at', 'last_recheck_at'] as $column) {
            $this->assertInstanceOf(\Carbon\CarbonInterface::class, $itemPoll->{$column}, "{$column} reads as a date");
        }

        $institutionPoll = new PlaidInstitutionPoll();
        $institutionPoll->setRawAttributes(['next_check_at' => '2026-12-07 09:00:00', 'last_attempt_at' => '2026-12-06 09:00:00'], true);
        foreach (['next_check_at', 'last_attempt_at'] as $column) {
            $this->assertInstanceOf(\Carbon\CarbonInterface::class, $institutionPoll->{$column}, "{$column} reads as a date");
        }

        foreach ([new PlaidItemHealthPoll(), new PlaidInstitutionPoll()] as $poll) {
            $poll->last_error_code = str_repeat('E', 100);
            $this->assertSame(64, mb_strlen((string) $poll->last_error_code), get_class($poll).' last_error_code cut');
        }
    }

    private function saveInstitution(string $userId, string $institutionId, string $name): PlaidInstitution
    {
        $institution = new PlaidInstitution();
        $institution->forceFill([
            'id'             => (string) Str::uuid(),
            'user_id'        => $userId,
            'institution_id' => $institutionId,
            'name'           => $name,
        ])->save();

        return $institution;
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

    #[Test]
    public function the_merchant_logo_and_image_models_are_unbridged_uuid_keyed_and_never_soft_deleted(): void
    {
        foreach ([PlaidMerchantLogo::class, PlaidLogoImage::class] as $model) {
            $uses = class_uses_recursive($model);
            $this->assertNotContains(EloquentMultiChainBridge::class, $uses, "{$model} is per-node bookkeeping and never bridged (FR-018)");
            $this->assertNotContains(SoftDeletes::class, $uses, "{$model} has no soft deletes");
            $this->assertContains(HasUuids::class, $uses, "{$model} has a UUID key");
        }

        $this->assertSame('plaid_merchant_logos', (new PlaidMerchantLogo())->getTable());
        $this->assertSame('plaid_logo_images', (new PlaidLogoImage())->getTable());
        $this->assertNull($this->streamOf(new PlaidMerchantLogo()));
        $this->assertNull($this->streamOf(new PlaidLogoImage()));
        $this->assertContains(CutsPlaidText::class, class_uses_recursive(PlaidMerchantLogo::class));
    }

    #[Test]
    public function the_institution_logo_model_is_bridged_uuid_keyed_and_soft_deleted(): void
    {
        $uses = class_uses_recursive(PlaidInstitutionLogo::class);

        $this->assertContains(EloquentMultiChainBridge::class, $uses, 'institution logos replicate to peers');
        $this->assertContains(HasUuids::class, $uses);
        $this->assertContains(SoftDeletes::class, $uses);
        $this->assertContains(CutsPlaidText::class, $uses);
        $this->assertSame('plaid_institution_logos', (new PlaidInstitutionLogo())->getTable());
        $this->assertSame('plaid_institution_logos', $this->streamOf(new PlaidInstitutionLogo()));
        $this->assertTrue((new PlaidInstitutionLogo())->usesTimestamps());
    }

    #[Test]
    public function the_image_data_is_hidden_from_every_serialisation(): void
    {
        $image = new PlaidLogoImage();
        $image->forceFill([
            'content_sha256' => str_repeat('a', 64),
            'format'         => 'png',
            'width'          => 8,
            'height'         => 8,
            'byte_size'      => 24,
            'data'           => 'RAW-BYTES-SENTINEL-141',
        ]);

        $this->assertContains('data', $image->getHidden());
        $this->assertArrayNotHasKey('data', $image->toArray());
        $this->assertStringNotContainsString('RAW-BYTES-SENTINEL-141', $image->toJson());
        $this->assertSame('RAW-BYTES-SENTINEL-141', $image->data, 'still readable through the model');
    }

    #[Test]
    public function the_logo_models_cut_text_at_the_data_model_bounds_and_never_cut_an_address(): void
    {
        $bound = fn (string $class) => (new \ReflectionMethod($class, 'textBounds'))->invoke(new $class());

        $merchant = $bound(PlaidMerchantLogo::class);
        $this->assertSame(['failure' => 32, 'status' => 16], array_intersect_key($merchant, ['failure' => 1, 'status' => 1]));
        $this->assertArrayNotHasKey('url', $merchant, 'a cut address is a different address (data-model §1)');

        $this->assertSame(['format' => 8], array_intersect_key($bound(PlaidLogoImage::class), ['format' => 1]));
        $this->assertSame(
            ['institution_id' => 64, 'format' => 8],
            array_intersect_key($bound(PlaidInstitutionLogo::class), ['institution_id' => 1, 'format' => 1])
        );

        $logo = new PlaidMerchantLogo();
        $logo->failure = str_repeat('f', 40);
        $logo->url = 'https://logos.example/'.str_repeat('p', 400);
        $this->assertSame(32, strlen($logo->failure));
        $this->assertSame(422, strlen($logo->url), 'the address is stored whole');
    }

    #[Test]
    public function the_logo_models_fill_exactly_the_data_model_columns(): void
    {
        $fillable = fn (object $model) => array_values(array_diff($model->getFillable(), ['id']));

        $this->assertEqualsCanonicalizing(
            ['url', 'status', 'attempts', 'next_attempt_at', 'claim_token', 'last_attempt_at', 'failure', 'http_status', 'image_id', 'stored_at'],
            $fillable(new PlaidMerchantLogo())
        );
        $this->assertEqualsCanonicalizing(
            ['content_sha256', 'format', 'width', 'height', 'byte_size', 'data'],
            $fillable(new PlaidLogoImage())
        );
        $this->assertEqualsCanonicalizing(
            ['user_id', 'institution_id', 'served_id', 'content_sha256', 'format', 'width', 'height', 'byte_size', 'data'],
            $fillable(new PlaidInstitutionLogo())
        );
    }

    private const ON_DEMAND_MODELS = [PlaidBankFetch::class, PlaidBalanceRead::class, PlaidActionMemo::class];

    #[Test]
    public function the_three_on_demand_models_are_uuid_keyed_unbridged_and_never_soft_deleted(): void
    {
        foreach (self::ON_DEMAND_MODELS as $model) {
            $uses = class_uses_recursive($model);

            $this->assertContains(HasUuids::class, $uses, "{$model} has a UUID key");
            $this->assertContains(CutsPlaidText::class, $uses, "{$model} cuts its text at the bounds");
            $this->assertNotContains(SoftDeletes::class, $uses, "{$model}: a soft-deleted row would keep its unique key and block every later claim");
            $this->assertNotContains(EloquentMultiChainBridge::class, $uses, "{$model} is per-node bookkeeping and never bridged");
        }
    }

    #[Test]
    public function the_on_demand_models_cut_every_string_column_at_the_data_model_length(): void
    {
        $bound = fn (string $class) => (new \ReflectionMethod($class, 'textBounds'))->invoke(new $class());

        $this->assertSame(
            ['state' => 16, 'outcome' => 24, 'message' => 255, 'last_error_code' => 64],
            $bound(PlaidBankFetch::class)
        );
        $this->assertSame(
            ['state' => 16, 'outcome' => 24, 'message' => 255, 'last_error_code' => 64],
            $bound(PlaidBalanceRead::class)
        );
        $this->assertSame(
            ['action' => 24, 'kind' => 16, 'message' => 255, 'last_error_code' => 64],
            $bound(PlaidActionMemo::class)
        );

        foreach ([[PlaidBankFetch::class, 'message', 255], [PlaidBalanceRead::class, 'outcome', 24], [PlaidActionMemo::class, 'kind', 16], [PlaidActionMemo::class, 'last_error_code', 64]] as [$class, $column, $length]) {
            $model = new $class();
            $model->{$column} = str_repeat('x', $length + 40);

            $this->assertSame($length, mb_strlen((string) $model->{$column}), "{$class}::{$column} is cut to {$length}");
        }
    }

    #[Test]
    public function the_balance_read_baselines_are_scale_four_decimal_strings(): void
    {
        $casts = (new PlaidBalanceRead())->getCasts();
        $this->assertSame(PlainDecimalCast::class.':4', $casts['baseline_current'] ?? null);
        $this->assertSame(PlainDecimalCast::class.':4', $casts['baseline_available'] ?? null);

        $read = new PlaidBalanceRead();
        $read->setRawAttributes(['baseline_current' => '1234567890123456.5', 'baseline_available' => null], true);
        $this->assertSame('1234567890123456.5000', $read->baseline_current);
        $this->assertNull($read->baseline_available);
    }

    #[Test]
    public function the_on_demand_models_cast_their_instants_as_dates(): void
    {
        $columns = [
            PlaidBankFetch::class   => ['requested_at', 'accepted_at', 'next_check_at', 'check_requested_at', 'ended_at'],
            PlaidBalanceRead::class => ['requested_at', 'started_at', 'ended_at'],
            PlaidActionMemo::class  => ['answered_at', 'retry_at'],
        ];

        foreach ($columns as $class => $names) {
            $model = new $class();
            $model->setRawAttributes(array_fill_keys($names, '2026-12-08 10:00:00'), true);
            foreach ($names as $name) {
                $this->assertInstanceOf(\Carbon\CarbonInterface::class, $model->{$name}, "{$class}::{$name} reads as a date");
            }
        }
    }

    #[Test]
    public function an_account_carries_its_real_time_mark_and_stays_bridged(): void
    {
        $account = new PlaidAccount();

        $this->assertContains('balance_realtime_at', $account->getFillable());
        $this->assertContains(EloquentMultiChainBridge::class, class_uses_recursive(PlaidAccount::class), 'the mark replicates with the account');

        $account->setRawAttributes(['balance_realtime_at' => '2026-12-08 10:00:00'], true);
        $this->assertInstanceOf(\Carbon\CarbonInterface::class, $account->balance_realtime_at);
        $account->setRawAttributes(['balance_realtime_at' => null], true);
        $this->assertNull($account->balance_realtime_at);
    }

    #[Test]
    public function the_sync_state_hides_the_changed_instant_as_it_hides_the_cursor(): void
    {
        $state = new PlaidItemSyncState();

        $this->assertContains('cursor', $state->getHidden(), 'premise');
        $this->assertContains('transactions_changed_at', $state->getHidden());
        $this->assertContains('transactions_changed_at', $state->getFillable());

        $state->setRawAttributes(['transactions_changed_at' => '2026-12-08 10:00:00', 'status' => 'active'], true);
        $this->assertInstanceOf(\Carbon\CarbonInterface::class, $state->transactions_changed_at);
        $this->assertArrayNotHasKey('transactions_changed_at', $state->toArray());
    }

    #[Test]
    public function the_on_demand_relations_exist_and_return_the_right_related_model(): void
    {
        $this->assertTrue(method_exists(PlaidItem::class, 'bankFetch'), 'PlaidItem::bankFetch()');
        $this->assertTrue(method_exists(PlaidItem::class, 'actionMemos'), 'PlaidItem::actionMemos()');
        $this->assertTrue(method_exists(PlaidAccount::class, 'balanceRead'), 'PlaidAccount::balanceRead()');

        $bankFetch = (new PlaidItem())->bankFetch();
        $this->assertInstanceOf(\Illuminate\Database\Eloquent\Relations\HasOne::class, $bankFetch);
        $this->assertInstanceOf(PlaidBankFetch::class, $bankFetch->getRelated());
        $this->assertSame('plaid_item_id', $bankFetch->getForeignKeyName());

        $memos = (new PlaidItem())->actionMemos();
        $this->assertInstanceOf(\Illuminate\Database\Eloquent\Relations\HasMany::class, $memos);
        $this->assertInstanceOf(PlaidActionMemo::class, $memos->getRelated());
        $this->assertSame('plaid_item_id', $memos->getForeignKeyName());

        $balanceRead = (new PlaidAccount())->balanceRead();
        $this->assertInstanceOf(\Illuminate\Database\Eloquent\Relations\HasOne::class, $balanceRead);
        $this->assertInstanceOf(PlaidBalanceRead::class, $balanceRead->getRelated());
        $this->assertSame('plaid_account_id', $balanceRead->getForeignKeyName());
    }

    // ---- Spec 143 (data-model; research R5, R6, R10): recurring streams ----

    /** data-model.md: every column of plaid_recurring_streams except id, the timestamps and deleted_at. */
    private const RECURRING_STREAM_FILLABLE = [
        'user_id', 'plaid_item_id', 'plaid_account_id', 'plaid_stream_id', 'direction', 'description',
        'merchant_name', 'frequency', 'category_primary', 'category_detailed',
        'average_amount', 'average_currency_code', 'average_currency_is_official',
        'last_amount', 'last_currency_code', 'last_currency_is_official',
        'first_date', 'last_date', 'predicted_next_date',
        'plaid_is_active', 'plaid_status', 'ended_at', 'end_reason', 'transaction_ids',
    ];

    private function textBoundsOf(string $class): array
    {
        return (new \ReflectionMethod($class, 'textBounds'))->invoke(new $class());
    }

    #[Test]
    public function a_recurring_stream_is_bridged_uuid_keyed_soft_deleted_timestamped_and_names_its_stream(): void
    {
        $uses = class_uses_recursive(PlaidRecurringStream::class);
        foreach ([EloquentMultiChainBridge::class, CutsPlaidText::class, SoftDeletes::class, HasUuids::class] as $trait) {
            $this->assertContains($trait, $uses, PlaidRecurringStream::class.' uses '.$trait);
        }

        $stream = new PlaidRecurringStream();
        $this->assertSame('plaid_recurring_streams', $this->streamOf($stream), 'the bridge stream');
        $this->assertSame('plaid_recurring_streams', $stream->getTable());
        $this->assertSame('string', $stream->getKeyType());
        $this->assertFalse($stream->getIncrementing());
        $this->assertTrue($stream->usesTimestamps());
        $this->assertSame([], (new \ReflectionProperty($stream, 'with'))->getValue($stream), 'no $with: a relation never rides along into toArray()');
        $this->assertSame([], (new \ReflectionProperty($stream, 'appends'))->getValue($stream), 'no $appends');
    }

    #[Test]
    public function a_recurring_stream_fills_exactly_the_data_model_columns(): void
    {
        $fillable = (new PlaidRecurringStream())->getFillable();

        $expected = self::RECURRING_STREAM_FILLABLE;
        sort($expected);
        sort($fillable);
        $this->assertSame($expected, $fillable);
        foreach (['id', 'created_at', 'updated_at', 'deleted_at'] as $never) {
            $this->assertNotContains($never, $fillable, "{$never} is never mass-assigned");
        }
    }

    #[Test]
    public function a_recurring_stream_casts_amounts_as_scale_four_strings_flags_as_booleans_and_leaves_ids_and_dates_raw(): void
    {
        $stream = new PlaidRecurringStream();
        $casts = $stream->getCasts();

        $this->assertSame(PlainDecimalCast::class.':4', $casts['average_amount'] ?? null);
        $this->assertSame(PlainDecimalCast::class.':4', $casts['last_amount'] ?? null);
        foreach (['average_currency_is_official', 'last_currency_is_official', 'plaid_is_active'] as $flag) {
            $this->assertSame('boolean', $casts[$flag] ?? null, $flag);
        }
        $this->assertSame('datetime', $casts['ended_at'] ?? null);
        foreach (['transaction_ids', 'first_date', 'last_date', 'predicted_next_date'] as $raw) {
            $this->assertArrayNotHasKey($raw, $casts, "{$raw} has no cast");
        }

        $json = '["txn-a","txn-b"]';
        $stream->setRawAttributes([
            'average_amount'      => '1234567890123.45',
            'transaction_ids'     => $json,
            'first_date'          => '2026-01-01',
            'last_date'           => '2026-11-01',
            'predicted_next_date' => '2026-12-01',
            'plaid_is_active'     => 1,
            'ended_at'            => '2026-12-05 08:00:00',
        ], true);

        $this->assertSame('1234567890123.4500', $stream->average_amount);
        $this->assertTrue($stream->plaid_is_active);
        $this->assertInstanceOf(\Carbon\CarbonInterface::class, $stream->ended_at);
        $this->assertSame($json, $stream->transaction_ids, 'the raw JSON string');
        $this->assertSame($json, $stream->toArray()['transaction_ids'], 'the bridge publishes the string (a peer binds each key as a column value)');
        foreach (['first_date' => '2026-01-01', 'last_date' => '2026-11-01', 'predicted_next_date' => '2026-12-01'] as $column => $date) {
            $this->assertSame($date, $stream->{$column}, "{$column} reads as a plain Y-m-d string");
            $this->assertSame($date, $stream->toArray()[$column], "{$column} is published as a plain Y-m-d string");
        }
    }

    #[Test]
    public function a_recurring_stream_cuts_every_string_column_at_the_data_model_length(): void
    {
        $this->assertSame([
            'plaid_stream_id'       => 64,
            'direction'             => 8,
            'description'           => 512,
            'merchant_name'         => 255,
            'frequency'             => 16,
            'category_primary'      => 128,
            'category_detailed'     => 128,
            'average_currency_code' => 16,
            'last_currency_code'    => 16,
            'plaid_status'          => 24,
            'end_reason'            => 16,
        ], $this->textBoundsOf(PlaidRecurringStream::class));

        $stream = new PlaidRecurringStream();
        $stream->description = str_repeat('é', 600);
        $stream->category_detailed = str_repeat('漢', 200);
        $this->assertSame(512, mb_strlen((string) $stream->description));
        $this->assertSame(128, mb_strlen((string) $stream->category_detailed));
    }

    #[Test]
    public function member_ids_is_total_and_never_throws(): void
    {
        $stream = new PlaidRecurringStream();

        $stream->setRawAttributes(['transaction_ids' => '["txn-a","txn-b"]'], true);
        $this->assertSame(['txn-a', 'txn-b'], $stream->memberIds(), 'premise: a good list decodes');

        foreach ([
            'null'            => null,
            'empty string'    => '',
            'invalid JSON'    => '["txn-a",',
            'a JSON object'   => '{"a":"txn-a"}',
            'a JSON string'   => '"txn-a"',
            'a JSON number'   => '42',
            'a JSON literal'  => 'true',
            'non-string entries only' => '[1,null,{"a":1},["x"],true]',
        ] as $label => $raw) {
            $stream->setRawAttributes(['transaction_ids' => $raw], true);
            $this->assertSame([], $stream->memberIds(), "{$label} decodes to an empty list");
        }
    }

    #[Test]
    public function a_recurring_stream_is_ended_exactly_when_ended_at_is_set_and_caps_its_ids_at_500(): void
    {
        $stream = new PlaidRecurringStream();
        $stream->setRawAttributes(['ended_at' => null], true);
        $this->assertFalse($stream->isEnded());

        $stream->setRawAttributes(['ended_at' => '2026-12-05 08:00:00'], true);
        $this->assertTrue($stream->isEnded());

        $this->assertSame(500, PlaidRecurringStream::MAX_TRANSACTION_IDS);
    }

    #[Test]
    public function a_recurring_stream_belongs_to_its_item_and_account(): void
    {
        $stream = new PlaidRecurringStream();

        $item = $stream->item();
        $this->assertInstanceOf(\Illuminate\Database\Eloquent\Relations\BelongsTo::class, $item);
        $this->assertInstanceOf(PlaidItem::class, $item->getRelated());
        $this->assertSame('plaid_item_id', $item->getForeignKeyName());

        $account = $stream->account();
        $this->assertInstanceOf(\Illuminate\Database\Eloquent\Relations\BelongsTo::class, $account);
        $this->assertInstanceOf(PlaidAccount::class, $account->getRelated());
        $this->assertSame('plaid_account_id', $account->getForeignKeyName());
    }

    #[Test]
    public function a_recurring_check_is_uuid_keyed_cuts_its_text_and_is_neither_bridged_nor_soft_deleted(): void
    {
        $uses = class_uses_recursive(PlaidRecurringCheck::class);

        $this->assertContains(HasUuids::class, $uses);
        $this->assertContains(CutsPlaidText::class, $uses);
        $this->assertNotContains(EloquentMultiChainBridge::class, $uses, 'per-node bookkeeping is never bridged');
        $this->assertNotContains(SoftDeletes::class, $uses, 'a soft-deleted row would keep its unique key and block every later claim');
        $this->assertSame('plaid_recurring_checks', (new PlaidRecurringCheck())->getTable());
    }

    #[Test]
    public function a_recurring_check_cuts_its_text_casts_its_instants_and_counters(): void
    {
        $this->assertSame(
            ['state' => 16, 'outcome' => 24, 'message' => 255, 'last_error_code' => 64],
            $this->textBoundsOf(PlaidRecurringCheck::class)
        );

        $check = new PlaidRecurringCheck();
        foreach ([['message', 255], ['outcome', 24], ['state', 16], ['last_error_code', 64]] as [$column, $length]) {
            $check->{$column} = str_repeat('x', $length + 40);
            $this->assertSame($length, mb_strlen((string) $check->{$column}), "{$column} is cut to {$length}");
        }

        $casts = $check->getCasts();
        $this->assertSame('datetime', $casts['requested_at'] ?? null);
        $this->assertSame('datetime', $casts['received_at'] ?? null);
        $this->assertSame('integer', $casts['claimed_change_seq'] ?? null);
        $this->assertSame('integer', $casts['seen_change_seq'] ?? null);

        $check->setRawAttributes(['requested_at' => '2026-12-09 10:00:00', 'received_at' => null, 'claimed_change_seq' => '7', 'seen_change_seq' => '3'], true);
        $this->assertInstanceOf(\Carbon\CarbonInterface::class, $check->requested_at);
        $this->assertNull($check->received_at);
        $this->assertSame(7, $check->claimed_change_seq);
        $this->assertSame(3, $check->seen_change_seq);

        foreach (['plaid_item_id', 'user_id', 'state', 'attempt_id', 'requested_at', 'received_at', 'claimed_change_seq', 'seen_change_seq', 'outcome', 'message', 'last_error_code'] as $column) {
            $this->assertContains($column, $check->getFillable(), "{$column} fillable");
        }
    }

    #[Test]
    public function saving_a_recurring_check_publishes_nothing_on_the_bridge(): void
    {
        $user = $this->makeUser();
        $bridge = $this->enableRecordingBridge();

        $check = new PlaidRecurringCheck();
        $check->forceFill([
            'plaid_item_id'      => (string) Str::uuid(),
            'user_id'            => $user->id,
            'state'              => 'requesting',
            'attempt_id'         => (string) Str::uuid(),
            'requested_at'       => now(),
            'claimed_change_seq' => 3,
        ])->save();

        $this->assertNotNull($check->fresh(), 'premise: the row was written');
        $this->assertSame([], $bridge->streams(), 'check rows publish nothing');
    }

    #[Test]
    public function an_item_carries_recurring_received_at_stays_bridged_and_relates_to_its_streams_and_check(): void
    {
        $item = new PlaidItem();

        $this->assertContains('recurring_received_at', $item->getFillable());
        $this->assertSame('datetime', $item->getCasts()['recurring_received_at'] ?? null);
        $this->assertContains(EloquentMultiChainBridge::class, class_uses_recursive(PlaidItem::class), 'the time replicates with the link');

        $item->setRawAttributes(['recurring_received_at' => '2026-12-09 10:00:00'], true);
        $this->assertInstanceOf(\Carbon\CarbonInterface::class, $item->recurring_received_at);
        $item->setRawAttributes(['recurring_received_at' => null], true);
        $this->assertNull($item->recurring_received_at);

        $streams = $item->recurringStreams();
        $this->assertInstanceOf(\Illuminate\Database\Eloquent\Relations\HasMany::class, $streams);
        $this->assertInstanceOf(PlaidRecurringStream::class, $streams->getRelated());
        $this->assertSame('plaid_item_id', $streams->getForeignKeyName());

        $check = $item->recurringCheck();
        $this->assertInstanceOf(\Illuminate\Database\Eloquent\Relations\HasOne::class, $check);
        $this->assertInstanceOf(PlaidRecurringCheck::class, $check->getRelated());
        $this->assertSame('plaid_item_id', $check->getForeignKeyName());
    }

    #[Test]
    public function the_sync_state_carries_a_hidden_integer_change_counter_that_starts_at_zero(): void
    {
        $state = new PlaidItemSyncState();

        $this->assertContains('transactions_change_seq', $state->getFillable());
        $this->assertContains('transactions_change_seq', $state->getHidden(), 'never served, like transactions_changed_at');
        $this->assertSame('integer', $state->getCasts()['transactions_change_seq'] ?? null);
        $this->assertSame(0, $state->transactions_change_seq, 'a new instance defaults to 0');

        $state->setRawAttributes(['transactions_change_seq' => '12', 'status' => 'active'], true);
        $this->assertSame(12, $state->transactions_change_seq);
        $this->assertArrayNotHasKey('transactions_change_seq', $state->toArray());
    }

    private function streamOf(object $model): ?string
    {
        if (!property_exists($model, 'stream')) {
            return null;
        }

        return (new \ReflectionProperty($model, 'stream'))->getValue($model);
    }
}
