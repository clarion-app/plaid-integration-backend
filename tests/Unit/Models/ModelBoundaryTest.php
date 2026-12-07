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
use ClarionApp\PlaidIntegration\Models\PlaidConsentStep;
use ClarionApp\PlaidIntegration\Models\PlaidInvestmentAccount;
use ClarionApp\PlaidIntegration\Models\PlaidInvestmentCheck;
use ClarionApp\PlaidIntegration\Models\PlaidInvestmentReceipt;
use ClarionApp\PlaidIntegration\Models\PlaidInvestmentTransaction;
use ClarionApp\PlaidIntegration\Models\PlaidSecurity;
use ClarionApp\PlaidIntegration\Models\PlaidStatement;
use ClarionApp\PlaidIntegration\Models\PlaidStatementCheck;
use ClarionApp\PlaidIntegration\Models\PlaidStatementDownload;
use ClarionApp\PlaidIntegration\Models\PlaidItem;
use ClarionApp\PlaidIntegration\Models\PlaidItemHealthPoll;
use ClarionApp\PlaidIntegration\Models\PlaidItemSecret;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Models\PlaidLiability;
use ClarionApp\PlaidIntegration\Models\PlaidLiabilityCheck;
use ClarionApp\PlaidIntegration\Models\PlaidProductRefusal;
use ClarionApp\PlaidIntegration\Models\PlaidRecurringCheck;
use ClarionApp\PlaidIntegration\Models\PlaidRecurringStream;
use ClarionApp\PlaidIntegration\Models\PlaidTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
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

    // ---- Liabilities, the consent step and the product refusal ----

    private const LIABILITY_FILLABLE = [
        'user_id', 'plaid_item_id', 'plaid_account_id', 'kind', 'aprs', 'is_overdue',
        'last_payment_amount', 'last_payment_date', 'last_statement_balance', 'last_statement_issue_date',
        'minimum_payment_amount', 'next_payment_due_date', 'interest_rate_percentage', 'interest_rate_type',
        'origination_principal_amount', 'origination_date', 'outstanding_interest_amount', 'expected_payoff_date',
        'loan_name', 'loan_status_type', 'loan_status_end_date', 'repayment_plan_type', 'repayment_plan_description',
        'maturity_date', 'next_monthly_payment', 'past_due_amount', 'current_late_fee', 'escrow_balance',
        'loan_type_description', 'loan_term', 'received_at',
    ];

    private const LIABILITY_MONEY = [
        'last_payment_amount', 'last_statement_balance', 'minimum_payment_amount', 'origination_principal_amount',
        'outstanding_interest_amount', 'next_monthly_payment', 'past_due_amount', 'current_late_fee', 'escrow_balance',
    ];

    private const LIABILITY_DATES = [
        'last_payment_date', 'last_statement_issue_date', 'next_payment_due_date', 'origination_date',
        'expected_payoff_date', 'loan_status_end_date', 'maturity_date',
    ];

    #[Test]
    public function a_liability_is_bridged_uuid_keyed_soft_deleted_timestamped_and_names_its_stream(): void
    {
        $uses = class_uses_recursive(PlaidLiability::class);
        foreach ([EloquentMultiChainBridge::class, CutsPlaidText::class, SoftDeletes::class, HasUuids::class] as $trait) {
            $this->assertContains($trait, $uses, PlaidLiability::class.' uses '.$trait);
        }

        $liability = new PlaidLiability();
        $this->assertSame('plaid_liabilities', $this->streamOf($liability), 'the bridge stream');
        $this->assertSame('plaid_liabilities', $liability->getTable());
        $this->assertSame('string', $liability->getKeyType());
        $this->assertFalse($liability->getIncrementing());
        $this->assertTrue($liability->usesTimestamps());
        $this->assertSame([], (new \ReflectionProperty($liability, 'with'))->getValue($liability), 'no $with: a relation never rides along into toArray()');
        $this->assertSame([], (new \ReflectionProperty($liability, 'appends'))->getValue($liability), 'no $appends');
        $this->assertSame(16, PlaidLiability::MAX_APRS);
    }

    #[Test]
    public function a_liability_fills_exactly_its_columns(): void
    {
        $fillable = (new PlaidLiability())->getFillable();

        $expected = self::LIABILITY_FILLABLE;
        sort($expected);
        sort($fillable);
        $this->assertSame($expected, $fillable);
        foreach (['id', 'created_at', 'updated_at', 'deleted_at'] as $never) {
            $this->assertNotContains($never, $fillable, "{$never} is never mass-assigned");
        }
    }

    #[Test]
    public function a_liability_casts_money_at_four_the_rate_at_six_and_leaves_aprs_and_dates_raw(): void
    {
        $liability = new PlaidLiability();
        $casts = $liability->getCasts();

        foreach (self::LIABILITY_MONEY as $column) {
            $this->assertArrayHasKey($column, $casts, $column);
            $this->assertSame(PlainDecimalCast::class.':4', $casts[$column], $column);
        }
        $this->assertArrayHasKey('interest_rate_percentage', $casts);
        $this->assertSame(PlainDecimalCast::class.':6', $casts['interest_rate_percentage']);
        $this->assertSame('boolean', $casts['is_overdue'] ?? null);
        $this->assertSame('datetime', $casts['received_at'] ?? null);
        $this->assertArrayNotHasKey('aprs', $casts, 'no cast on aprs: the bridge must publish the string');
        foreach (self::LIABILITY_DATES as $date) {
            $this->assertArrayNotHasKey($date, $casts, "{$date} has no cast");
        }

        $json = '[{"type":"purchase_apr","percentage":"15.240000","balance_subject_to_apr":"1200.0000","interest_charge_amount":null}]';
        $liability->setRawAttributes([
            'aprs'                     => $json,
            'last_payment_amount'      => '120.5',
            'interest_rate_percentage' => '5.25',
            'is_overdue'               => 1,
            'last_payment_date'        => '2026-11-20',
            'received_at'              => '2026-12-10 09:00:00',
        ], true);

        $this->assertSame($json, $liability->aprs, 'the raw JSON string');
        $this->assertSame($json, $liability->toArray()['aprs'], 'the bridge publishes the string (a peer binds each key as a column value)');
        $this->assertSame('120.5000', $liability->last_payment_amount);
        $this->assertSame('5.250000', $liability->interest_rate_percentage);
        $this->assertTrue($liability->is_overdue);
        $this->assertSame('2026-11-20', $liability->last_payment_date, 'a plain Y-m-d string');
        $this->assertSame('2026-11-20', $liability->toArray()['last_payment_date']);
        $this->assertInstanceOf(\Carbon\CarbonInterface::class, $liability->received_at);
    }

    #[Test]
    public function a_liability_cuts_every_string_column_at_its_length(): void
    {
        $this->assertSame([
            'kind'                       => 16,
            'interest_rate_type'         => 16,
            'loan_name'                  => 255,
            'loan_status_type'           => 32,
            'repayment_plan_type'        => 48,
            'repayment_plan_description' => 255,
            'loan_type_description'      => 255,
            'loan_term'                  => 64,
        ], $this->textBoundsOf(PlaidLiability::class));

        $liability = new PlaidLiability();
        foreach ($this->textBoundsOf(PlaidLiability::class) as $column => $length) {
            $liability->{$column} = str_repeat('é', $length + 40);
            $this->assertSame($length, mb_strlen((string) $liability->{$column}), "{$column} is cut to {$length}");
        }
    }

    #[Test]
    public function the_apr_list_is_total_and_never_throws(): void
    {
        $liability = new PlaidLiability();

        $liability->setRawAttributes(['aprs' => '[{"type":"purchase_apr","percentage":"15.240000","balance_subject_to_apr":null,"interest_charge_amount":"1.0000"}]'], true);
        $this->assertSame(
            [['type' => 'purchase_apr', 'percentage' => '15.240000', 'balance_subject_to_apr' => null, 'interest_charge_amount' => '1.0000']],
            $liability->aprList()
        );

        foreach (['not json', '{"type":"x"}', '"text"', '7', 'null', '', '[1,"x",null]'] as $raw) {
            $liability->setRawAttributes(['aprs' => $raw], true);
            $this->assertSame([], $liability->aprList(), 'malformed: '.var_export($raw, true));
        }

        $liability->setRawAttributes(['aprs' => '[1,{"type":"cash_apr","percentage":"2.000000","balance_subject_to_apr":null,"interest_charge_amount":null},"x"]'], true);
        $this->assertCount(1, $liability->aprList(), 'a non-object entry is skipped');
        $this->assertSame('cash_apr', $liability->aprList()[0]['type']);

        $liability->setRawAttributes(['aprs' => null], true);
        $this->assertSame([], $liability->aprList());
    }

    #[Test]
    public function a_liability_belongs_to_its_item_and_account(): void
    {
        $liability = new PlaidLiability();

        $item = $liability->item();
        $this->assertInstanceOf(\Illuminate\Database\Eloquent\Relations\BelongsTo::class, $item);
        $this->assertInstanceOf(PlaidItem::class, $item->getRelated());
        $this->assertSame('plaid_item_id', $item->getForeignKeyName());

        $account = $liability->account();
        $this->assertInstanceOf(\Illuminate\Database\Eloquent\Relations\BelongsTo::class, $account);
        $this->assertInstanceOf(PlaidAccount::class, $account->getRelated());
        $this->assertSame('plaid_account_id', $account->getForeignKeyName());
    }

    #[Test]
    public function the_three_per_node_liability_models_are_uuid_keyed_unbridged_and_never_soft_deleted(): void
    {
        foreach ([PlaidLiabilityCheck::class, PlaidConsentStep::class, PlaidProductRefusal::class] as $model) {
            $uses = class_uses_recursive($model);

            $this->assertContains(HasUuids::class, $uses, "{$model} has a UUID key");
            $this->assertContains(CutsPlaidText::class, $uses, "{$model} cuts its text");
            $this->assertNotContains(SoftDeletes::class, $uses, "{$model}: a soft-deleted row would keep its unique key and block every later claim");
            $this->assertNotContains(EloquentMultiChainBridge::class, $uses, "{$model} is per-node bookkeeping and never bridged");
        }
        $this->assertSame('plaid_liability_checks', (new PlaidLiabilityCheck())->getTable());
        $this->assertSame('plaid_consent_steps', (new PlaidConsentStep())->getTable());
        $this->assertSame('plaid_product_refusals', (new PlaidProductRefusal())->getTable());
    }

    #[Test]
    public function the_per_node_liability_models_hide_their_fences_and_error_codes(): void
    {
        $this->assertEqualsCanonicalizing(['attempt_id', 'last_error_code'], array_values(array_intersect((new PlaidLiabilityCheck())->getHidden(), ['attempt_id', 'last_error_code'])));
        $this->assertEqualsCanonicalizing(['confirm_attempt_id', 'last_error_code'], array_values(array_intersect((new PlaidConsentStep())->getHidden(), ['confirm_attempt_id', 'last_error_code'])));

        $check = (new PlaidLiabilityCheck())->forceFill(['attempt_id' => 'SENTINEL-ATTEMPT', 'last_error_code' => 'SENTINEL_CODE', 'outcome' => 'ok']);
        $this->assertStringNotContainsString('SENTINEL', json_encode($check->toArray()));
        $step = (new PlaidConsentStep())->forceFill(['confirm_attempt_id' => 'SENTINEL-ATTEMPT', 'last_error_code' => 'SENTINEL_CODE', 'outcome' => 'granted']);
        $this->assertStringNotContainsString('SENTINEL', json_encode($step->toArray()));
    }

    #[Test]
    public function the_per_node_liability_models_cut_their_text_and_cast_their_instants(): void
    {
        $this->assertSame(
            ['state' => 16, 'outcome' => 24, 'message' => 255, 'last_error_code' => 64],
            $this->textBoundsOf(PlaidLiabilityCheck::class)
        );
        $this->assertSame(
            ['state' => 16, 'product' => 32, 'outcome' => 24, 'last_error_code' => 64],
            $this->textBoundsOf(PlaidConsentStep::class)
        );
        $this->assertSame(
            ['key_fingerprint' => 64, 'product' => 32, 'last_error_code' => 64],
            $this->textBoundsOf(PlaidProductRefusal::class)
        );

        foreach ([PlaidLiabilityCheck::class, PlaidConsentStep::class, PlaidProductRefusal::class] as $class) {
            $model = new $class();
            foreach ($this->textBoundsOf($class) as $column => $length) {
                $model->{$column} = str_repeat('x', $length + 40);
                $this->assertSame($length, mb_strlen((string) $model->{$column}), "{$class} {$column} is cut to {$length}");
            }
        }

        $check = new PlaidLiabilityCheck();
        $check->setRawAttributes(['requested_at' => '2026-12-10 10:00:00', 'received_at' => '2026-12-10 10:00:05'], true);
        foreach (['requested_at', 'received_at'] as $column) {
            $this->assertInstanceOf(\Carbon\CarbonInterface::class, $check->{$column}, $column);
        }
        $step = new PlaidConsentStep();
        $step->setRawAttributes(['started_at' => '2026-12-10 10:00:00', 'confirm_claimed_at' => '2026-12-10 10:01:00', 'confirmed_at' => '2026-12-10 10:01:05'], true);
        foreach (['started_at', 'confirm_claimed_at', 'confirmed_at'] as $column) {
            $this->assertInstanceOf(\Carbon\CarbonInterface::class, $step->{$column}, $column);
        }
        $refusal = new PlaidProductRefusal();
        $refusal->setRawAttributes(['retry_at' => '2026-12-11 10:00:00'], true);
        $this->assertInstanceOf(\Carbon\CarbonInterface::class, $refusal->retry_at);
    }

    #[Test]
    public function saving_the_per_node_liability_rows_publishes_nothing_on_the_bridge(): void
    {
        $user = $this->makeUser();
        $bridge = $this->enableRecordingBridge();
        $itemId = (string) Str::uuid();

        (new PlaidLiabilityCheck())->forceFill([
            'plaid_item_id' => $itemId, 'user_id' => $user->id, 'state' => 'requesting',
            'attempt_id' => (string) Str::uuid(), 'requested_at' => now(), 'recent_requests' => (string) now()->getTimestamp(),
        ])->save();
        (new PlaidConsentStep())->forceFill([
            'plaid_item_id' => $itemId, 'user_id' => $user->id, 'product' => 'liabilities', 'state' => 'started', 'started_at' => now(),
        ])->save();
        (new PlaidProductRefusal())->forceFill([
            'user_id' => $user->id, 'key_fingerprint' => str_repeat('a', 64), 'product' => 'liabilities', 'retry_at' => now()->addDay(),
        ])->save();

        $this->assertSame(1, PlaidLiabilityCheck::count(), 'premise: the check row was written');
        $this->assertSame(1, PlaidConsentStep::count(), 'premise: the step row was written');
        $this->assertSame(1, PlaidProductRefusal::count(), 'premise: the refusal row was written');
        $this->assertSame([], $bridge->streams(), 'per-node rows publish nothing');
    }

    #[Test]
    public function a_consent_step_counts_its_confirmations_from_zero(): void
    {
        $step = new PlaidConsentStep();

        $this->assertContains('confirm_attempts', $step->getFillable());
        $this->assertSame('integer', $step->getCasts()['confirm_attempts'] ?? null);
        $this->assertSame(0, $step->confirm_attempts, 'a new instance defaults to 0');

        $step->setRawAttributes(['confirm_attempts' => '3'], true);
        $this->assertSame(3, $step->confirm_attempts);
    }

    #[Test]
    public function an_item_carries_its_consented_products_and_stays_bridged(): void
    {
        $item = new PlaidItem();

        $this->assertContains('consented_products', $item->getFillable());
        $this->assertContains('consented_products_at', $item->getFillable());
        $this->assertSame('datetime', $item->getCasts()['consented_products_at'] ?? null);
        $this->assertArrayNotHasKey('consented_products', $item->getCasts(), 'a string, not an array cast: the bridge publishes it as is');
        $this->assertSame(255, $this->textBoundsOf(PlaidItem::class)['consented_products'] ?? null);
        $this->assertContains(EloquentMultiChainBridge::class, class_uses_recursive(PlaidItem::class));

        $this->assertSame(['transactions'], $item->consentedProducts(), 'a new instance reads transactions');
        $this->assertTrue($item->hasConsented('transactions'));
        $this->assertFalse($item->hasConsented('liabilities'));

        $item->setRawAttributes(['consented_products' => 'transactions,liabilities', 'consented_products_at' => '2026-12-10 09:00:00'], true);
        $this->assertSame(['liabilities', 'transactions'], $item->consentedProducts(), 'sorted');
        $this->assertTrue($item->hasConsented('liabilities'));
        $this->assertInstanceOf(\Carbon\CarbonInterface::class, $item->consented_products_at);
        $this->assertSame('transactions,liabilities', $item->toArray()['consented_products'], 'published as the stored string');

        $item->setRawAttributes(['consented_products' => 'liabilities_extra,transactions'], true);
        $this->assertFalse($item->hasConsented('liabilities'), 'whole-token match only');
        $this->assertTrue($item->hasConsented('liabilities_extra'));

        $item->consented_products = str_repeat('x', 300);
        $this->assertSame(255, mb_strlen((string) $item->consented_products), 'cut to 255');
    }

    #[Test]
    public function an_item_relates_to_its_liability_rows_check_and_steps_and_has_no_relation_called_liabilities(): void
    {
        $item = new PlaidItem();

        $rows = $item->liabilityRows();
        $this->assertInstanceOf(\Illuminate\Database\Eloquent\Relations\HasMany::class, $rows);
        $this->assertInstanceOf(PlaidLiability::class, $rows->getRelated());
        $this->assertSame('plaid_item_id', $rows->getForeignKeyName());

        $check = $item->liabilityCheck();
        $this->assertInstanceOf(\Illuminate\Database\Eloquent\Relations\HasOne::class, $check);
        $this->assertInstanceOf(PlaidLiabilityCheck::class, $check->getRelated());
        $this->assertSame('plaid_item_id', $check->getForeignKeyName());

        $steps = $item->consentSteps();
        $this->assertInstanceOf(\Illuminate\Database\Eloquent\Relations\HasMany::class, $steps);
        $this->assertInstanceOf(PlaidConsentStep::class, $steps->getRelated());
        $this->assertSame('plaid_item_id', $steps->getForeignKeyName());

        $this->assertFalse(method_exists(PlaidItem::class, 'liabilities'), 'the resource key liabilities is a status, never a relation');
    }

    #[Test]
    public function an_account_has_one_liability_row(): void
    {
        $relation = (new PlaidAccount())->liability();

        $this->assertInstanceOf(\Illuminate\Database\Eloquent\Relations\HasOne::class, $relation);
        $this->assertInstanceOf(PlaidLiability::class, $relation->getRelated());
        $this->assertSame('plaid_account_id', $relation->getForeignKeyName());
    }

    #[Test]
    public function an_institution_carries_a_nullable_boolean_supports_liabilities_and_stays_bridged(): void
    {
        $institution = new PlaidInstitution();

        $this->assertContains('supports_liabilities', $institution->getFillable());
        $this->assertSame('boolean', $institution->getCasts()['supports_liabilities'] ?? null);
        $this->assertArrayNotHasKey('supports_liabilities', $this->textBoundsOf(PlaidInstitution::class), 'never text');

        $institution->setRawAttributes(['supports_liabilities' => 1], true);
        $this->assertTrue($institution->supports_liabilities);
        $institution->setRawAttributes(['supports_liabilities' => 0], true);
        $this->assertFalse($institution->supports_liabilities);
        $institution->setRawAttributes(['supports_liabilities' => null], true);
        $this->assertNull($institution->supports_liabilities, 'null stays null (not known)');

        $this->assertContains(EloquentMultiChainBridge::class, class_uses_recursive(PlaidInstitution::class));
    }

    #[Test]
    public function an_institution_publishes_supports_liabilities_as_a_boolean_or_null_never_a_string(): void
    {
        $bridge = $this->enableRecordingBridge();
        $userId = $this->makeUser()->id;

        foreach ([true, false, null] as $i => $flag) {
            $institution = new PlaidInstitution();
            $institution->forceFill([
                'id'                   => (string) Str::uuid(),
                'user_id'              => $userId,
                'institution_id'       => 'ins_flag_'.$i,
                'name'                 => 'Flag Bank '.$i,
                'supports_liabilities' => $flag,
            ])->save();
        }

        $payloads = $bridge->payloadsFor('plaid_institutions');
        $this->assertCount(3, $payloads);
        $published = [];
        foreach ($payloads as $payload) {
            $data = $payload['tableData'];
            $this->assertArrayHasKey('supports_liabilities', $data);
            $published[$data['institution_id']] = $data['supports_liabilities'];
        }
        $this->assertSame(['ins_flag_0' => true, 'ins_flag_1' => false, 'ins_flag_2' => null], $published);
    }

    // ---- Investments ----

    private const SECURITY_FILLABLE = [
        'user_id', 'plaid_security_id', 'name', 'ticker_symbol', 'type', 'currency_code', 'currency_is_official', 'described_at',
    ];

    private const INVESTMENT_ACCOUNT_FILLABLE = [
        'user_id', 'plaid_item_id', 'plaid_account_id', 'holdings', 'holdings_count', 'holdings_truncated',
    ];

    private const RECEIPT_FILLABLE = [
        'user_id', 'plaid_item_id', 'plaid_account_id', 'holdings_received_at', 'transactions_received_at',
    ];

    private const INVESTMENT_TRANSACTION_FILLABLE = [
        'user_id', 'plaid_item_id', 'plaid_account_id', 'plaid_investment_transaction_id', 'security_id', 'date', 'type', 'subtype',
        'name', 'quantity', 'price', 'amount', 'fees', 'currency_code', 'currency_is_official',
    ];

    /** @return array<string, array{0: class-string, 1: string, 2: bool}> model, stream, cuts text */
    public static function bridgedInvestmentModels(): array
    {
        return [
            'security'    => [PlaidSecurity::class, 'plaid_securities', true],
            'account'     => [PlaidInvestmentAccount::class, 'plaid_investment_accounts', true],
            'receipt'     => [PlaidInvestmentReceipt::class, 'plaid_investment_receipts', false],
            'transaction' => [PlaidInvestmentTransaction::class, 'plaid_investment_transactions', true],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('bridgedInvestmentModels')]
    #[Test]
    public function an_investment_model_is_bridged_uuid_keyed_soft_deleted_timestamped_and_names_its_stream(string $class, string $stream, bool $cutsText): void
    {
        $uses = class_uses_recursive($class);
        foreach ([EloquentMultiChainBridge::class, SoftDeletes::class, HasUuids::class] as $trait) {
            $this->assertContains($trait, $uses, $class.' uses '.$trait);
        }
        if ($cutsText) {
            $this->assertContains(CutsPlaidText::class, $uses, $class.' cuts its text');
        } else {
            $this->assertNotContains(CutsPlaidText::class, $uses, $class.' holds no Plaid text');
        }

        $model = new $class();
        $this->assertSame($stream, $this->streamOf($model), 'the bridge stream');
        $this->assertSame($stream, $model->getTable());
        $this->assertSame('string', $model->getKeyType());
        $this->assertFalse($model->getIncrementing());
        $this->assertTrue($model->usesTimestamps());
        $this->assertSame([], (new \ReflectionProperty($model, 'with'))->getValue($model), 'no $with: a relation never rides along into toArray()');
        $this->assertSame([], (new \ReflectionProperty($model, 'appends'))->getValue($model), 'no $appends');
    }

    #[Test]
    public function the_investment_models_fill_exactly_their_columns(): void
    {
        foreach ([
            PlaidSecurity::class               => self::SECURITY_FILLABLE,
            PlaidInvestmentAccount::class      => self::INVESTMENT_ACCOUNT_FILLABLE,
            PlaidInvestmentReceipt::class      => self::RECEIPT_FILLABLE,
            PlaidInvestmentTransaction::class  => self::INVESTMENT_TRANSACTION_FILLABLE,
        ] as $class => $expected) {
            $fillable = (new $class())->getFillable();
            sort($expected);
            sort($fillable);
            $this->assertSame($expected, $fillable, $class);
            foreach (['id', 'created_at', 'updated_at', 'deleted_at'] as $never) {
                $this->assertNotContains($never, $fillable, "{$class}: {$never} is never mass-assigned");
            }
        }
    }

    #[Test]
    public function the_investment_account_has_no_time_column_and_the_receipt_casts_both_times(): void
    {
        $this->assertNotContains('holdings_received_at', (new PlaidInvestmentAccount())->getFillable(), 'a time on the holdings row would republish the whole set at every check');
        $this->assertNotContains('transactions_received_at', (new PlaidInvestmentAccount())->getFillable());

        $receipt = new PlaidInvestmentReceipt();
        $casts = $receipt->getCasts();
        $this->assertSame('datetime', $casts['holdings_received_at'] ?? null);
        $this->assertSame('datetime', $casts['transactions_received_at'] ?? null);

        $receipt->setRawAttributes(['holdings_received_at' => '2026-12-10 09:00:00', 'transactions_received_at' => null], true);
        $this->assertInstanceOf(\Carbon\CarbonInterface::class, $receipt->holdings_received_at);
        $this->assertNull($receipt->transactions_received_at, 'never received');
    }

    #[Test]
    public function the_holdings_string_is_never_cast_and_the_bridge_publishes_it_as_it_is(): void
    {
        $account = new PlaidInvestmentAccount();
        $this->assertArrayNotHasKey('holdings', $account->getCasts(), 'no cast on holdings: the bridge must publish the string');
        $this->assertSame('boolean', $account->getCasts()['holdings_truncated'] ?? null);

        $json = '[{"security_id":"11111111-1111-5111-8111-111111111111","quantity":"10.0000000000","price":"100.0000000000","price_as_of":"2026-12-04","value":"1000.000000","cost_basis":null,"currency_code":"USD","currency_is_official":true}]';
        $account->setRawAttributes(['holdings' => $json, 'holdings_count' => '1', 'holdings_truncated' => 0], true);

        $this->assertSame($json, $account->holdings);
        $this->assertSame($json, $account->toArray()['holdings'], 'a peer binds each key as a column value');
        $this->assertSame(1, $account->holdings_count);
        $this->assertFalse($account->holdings_truncated);
        $this->assertSame(2000, PlaidInvestmentAccount::MAX_HOLDINGS);
        $this->assertSame(524288, PlaidInvestmentAccount::MAX_HOLDINGS_BYTES);
    }

    #[Test]
    public function the_holdings_list_is_total_and_never_throws(): void
    {
        $account = new PlaidInvestmentAccount();
        $entry = '{"security_id":"11111111-1111-5111-8111-111111111111","quantity":"10.0000000000","price":"100.0000000000","price_as_of":"2026-12-04","value":"1000.000000","cost_basis":null,"currency_code":"USD","currency_is_official":true}';

        $account->setRawAttributes(['holdings' => '['.$entry.']'], true);
        $list = $account->holdingList();
        $this->assertCount(1, $list);
        $this->assertSame('10.0000000000', $list[0]['quantity']);
        $this->assertNull($list[0]['cost_basis']);
        $this->assertSame('USD', $list[0]['currency_code']);
        $this->assertTrue($list[0]['currency_is_official']);

        foreach (['not json', '{"security_id":"x"}', '"text"', '7', 'null', '', '[1,"x",null]'] as $raw) {
            $account->setRawAttributes(['holdings' => $raw], true);
            $this->assertSame([], $account->holdingList(), 'malformed: '.var_export($raw, true));
        }

        $account->setRawAttributes(['holdings' => '[1,'.$entry.',"x"]'], true);
        $this->assertCount(1, $account->holdingList(), 'a non-object entry is skipped');

        $account->setRawAttributes(['holdings' => '[{"security_id":null,"quantity":12.5,"price":[1],"price_as_of":"soon","value":true,"cost_basis":"7","currency_code":null,"currency_is_official":false}]'], true);
        $revalidated = $account->holdingList()[0];
        $this->assertNull($revalidated['security_id']);
        $this->assertNull($revalidated['quantity'], 'a float is not a decimal string');
        $this->assertNull($revalidated['price'], 'an array is not a decimal string');
        $this->assertNull($revalidated['value'], 'a boolean is not a decimal string');
        $this->assertNull($revalidated['price_as_of'], 'an unreadable date is none');
        $this->assertSame('7', $revalidated['cost_basis'], 'a decimal string is kept');

        $account->setRawAttributes(['holdings' => null], true);
        $this->assertSame([], $account->holdingList());
    }

    #[Test]
    public function an_investment_transaction_casts_decimals_at_their_scale_and_leaves_the_date_a_plain_string(): void
    {
        $transaction = new PlaidInvestmentTransaction();
        $casts = $transaction->getCasts();

        foreach (['quantity', 'price'] as $column) {
            $this->assertSame(PlainDecimalCast::class.':10', $casts[$column] ?? null, $column);
        }
        foreach (['amount', 'fees'] as $column) {
            $this->assertSame(PlainDecimalCast::class.':6', $casts[$column] ?? null, $column);
        }
        $this->assertSame('boolean', $casts['currency_is_official'] ?? null);
        $this->assertArrayNotHasKey('date', $casts, 'a plain Y-m-d string, as a bank transaction\'s date');

        $transaction->setRawAttributes(['quantity' => '0.0000000092', 'price' => '101', 'amount' => '-252.5', 'fees' => '0', 'date' => '2026-12-01', 'currency_is_official' => 1], true);
        $this->assertSame('0.0000000092', $transaction->quantity);
        $this->assertSame('101.0000000000', $transaction->price);
        $this->assertSame('-252.500000', $transaction->amount);
        $this->assertSame('0.000000', $transaction->fees);
        $this->assertSame('2026-12-01', $transaction->date);
        $this->assertSame('2026-12-01', $transaction->toArray()['date']);
        $this->assertTrue($transaction->currency_is_official);
    }

    #[Test]
    public function a_security_casts_its_flag_and_time_and_the_investment_models_cut_every_string_at_its_length(): void
    {
        $casts = (new PlaidSecurity())->getCasts();
        $this->assertSame('boolean', $casts['currency_is_official'] ?? null);
        $this->assertSame('datetime', $casts['described_at'] ?? null);

        $this->assertSame(['name' => 255, 'ticker_symbol' => 32, 'type' => 32, 'currency_code' => 16], $this->textBoundsOf(PlaidSecurity::class));
        $this->assertSame(['type' => 16, 'subtype' => 48, 'name' => 255, 'currency_code' => 16], $this->textBoundsOf(PlaidInvestmentTransaction::class));
        $this->assertSame([], $this->textBoundsOf(PlaidInvestmentAccount::class), 'the holdings string is bounded by the writer, not cut');

        foreach ([PlaidSecurity::class, PlaidInvestmentTransaction::class] as $class) {
            $model = new $class();
            foreach ($this->textBoundsOf($class) as $column => $length) {
                $model->{$column} = str_repeat('é', $length + 40);
                $this->assertSame($length, mb_strlen((string) $model->{$column}), "{$class} {$column} is cut to {$length}");
            }
        }
    }

    #[Test]
    public function the_investment_check_is_uuid_keyed_unbridged_never_soft_deleted_and_hides_its_fence(): void
    {
        $uses = class_uses_recursive(PlaidInvestmentCheck::class);

        $this->assertContains(HasUuids::class, $uses);
        $this->assertContains(CutsPlaidText::class, $uses);
        $this->assertNotContains(SoftDeletes::class, $uses, 'a soft-deleted row would keep its unique key and block every later claim');
        $this->assertNotContains(EloquentMultiChainBridge::class, $uses, 'per-node bookkeeping is never bridged');
        $this->assertSame('plaid_investment_checks', (new PlaidInvestmentCheck())->getTable());

        $this->assertEqualsCanonicalizing(['attempt_id', 'last_error_code'], array_values(array_intersect((new PlaidInvestmentCheck())->getHidden(), ['attempt_id', 'last_error_code'])));
        $check = (new PlaidInvestmentCheck())->forceFill(['attempt_id' => 'SENTINEL-ATTEMPT', 'last_error_code' => 'SENTINEL_CODE', 'outcome' => 'ok']);
        $this->assertStringNotContainsString('SENTINEL', json_encode($check->toArray()));
    }

    #[Test]
    public function saving_an_investment_check_publishes_nothing_on_the_bridge(): void
    {
        $user = $this->makeUser();
        $bridge = $this->enableRecordingBridge();

        (new PlaidInvestmentCheck())->forceFill([
            'plaid_item_id' => (string) Str::uuid(), 'user_id' => $user->id, 'state' => 'requesting',
            'attempt_id' => (string) Str::uuid(), 'requested_at' => now(), 'progress_at' => now(), 'recent_requests' => (string) now()->getTimestamp(),
        ])->save();

        $this->assertSame(1, PlaidInvestmentCheck::count(), 'premise: the check row was written');
        $this->assertSame([], $bridge->streams(), 'a per-node row publishes nothing');
    }

    #[Test]
    public function an_investment_check_cuts_its_text_and_casts_its_instants_dates_and_counters(): void
    {
        $this->assertSame(
            ['state' => 16, 'outcome' => 24, 'holdings_outcome' => 16, 'transactions_outcome' => 16, 'failed_part' => 16, 'message' => 255, 'last_error_code' => 64],
            $this->textBoundsOf(PlaidInvestmentCheck::class)
        );
        $check = new PlaidInvestmentCheck();
        foreach ($this->textBoundsOf(PlaidInvestmentCheck::class) as $column => $length) {
            $check->{$column} = str_repeat('x', $length + 40);
            $this->assertSame($length, mb_strlen((string) $check->{$column}), "{$column} is cut to {$length}");
        }

        $check = new PlaidInvestmentCheck();
        $check->setRawAttributes([
            'requested_at' => '2026-12-10 10:00:00', 'progress_at' => '2026-12-10 10:00:05', 'completed_at' => '2026-12-10 10:00:09',
            'gap_noted_at' => '2026-12-10 10:00:10', 'first_complete_at' => '2026-12-10 10:00:11', 'last_full_read_at' => '2026-12-10 10:00:12',
            'history_settled_at' => '2026-12-10 10:00:13', 'window_full' => 1, 'next_offset' => '500', 'window_total' => '1234', 'seen_count' => '500', 'incomplete_reads' => '2',
        ], true);
        foreach (['requested_at', 'progress_at', 'completed_at', 'gap_noted_at', 'first_complete_at', 'last_full_read_at', 'history_settled_at'] as $column) {
            $this->assertInstanceOf(\Carbon\CarbonInterface::class, $check->{$column}, $column);
        }
        $this->assertTrue($check->window_full);
        $this->assertSame(500, $check->next_offset);
        $this->assertSame(1234, $check->window_total);
        $this->assertSame(500, $check->seen_count);
        $this->assertSame(2, $check->incomplete_reads);
        $this->assertSame('2026-12-10', $check->forceFill(['complete_through' => '2026-12-10'])->getAttributes()['complete_through']);
    }

    #[Test]
    public function a_new_investment_check_starts_idle_with_nothing_read(): void
    {
        $check = new PlaidInvestmentCheck();

        $this->assertSame('idle', $check->state);
        $this->assertFalse($check->window_full);
        $this->assertSame(0, $check->next_offset);
        $this->assertSame(0, $check->seen_count);
        $this->assertSame(0, $check->incomplete_reads);
        $this->assertSame('', $check->recent_requests);
    }

    #[Test]
    public function an_item_relates_to_its_investment_check_account_rows_and_receipts(): void
    {
        $item = new PlaidItem();

        $check = $item->investmentCheck();
        $this->assertInstanceOf(\Illuminate\Database\Eloquent\Relations\HasOne::class, $check);
        $this->assertInstanceOf(PlaidInvestmentCheck::class, $check->getRelated());
        $this->assertSame('plaid_item_id', $check->getForeignKeyName());

        $rows = $item->investmentAccountRows();
        $this->assertInstanceOf(\Illuminate\Database\Eloquent\Relations\HasMany::class, $rows);
        $this->assertInstanceOf(PlaidInvestmentAccount::class, $rows->getRelated());
        $this->assertSame('plaid_item_id', $rows->getForeignKeyName());

        $receipts = $item->investmentReceipts();
        $this->assertInstanceOf(\Illuminate\Database\Eloquent\Relations\HasMany::class, $receipts);
        $this->assertInstanceOf(PlaidInvestmentReceipt::class, $receipts->getRelated());
        $this->assertSame('plaid_item_id', $receipts->getForeignKeyName());

        $this->assertContains(EloquentMultiChainBridge::class, class_uses_recursive(PlaidItem::class), 'the item stays bridged');
        $this->assertFalse(method_exists(PlaidItem::class, 'investments'), 'the resource key investments is a status, never a relation');
    }

    #[Test]
    public function an_institution_carries_a_nullable_boolean_supports_investments_and_stays_bridged(): void
    {
        $institution = new PlaidInstitution();

        $this->assertContains('supports_investments', $institution->getFillable());
        $this->assertSame('boolean', $institution->getCasts()['supports_investments'] ?? null);
        $this->assertArrayNotHasKey('supports_investments', $this->textBoundsOf(PlaidInstitution::class), 'never text');

        $institution->setRawAttributes(['supports_investments' => 1], true);
        $this->assertTrue($institution->supports_investments);
        $institution->setRawAttributes(['supports_investments' => 0], true);
        $this->assertFalse($institution->supports_investments);
        $institution->setRawAttributes(['supports_investments' => null], true);
        $this->assertNull($institution->supports_investments, 'null stays null (not known)');

        $this->assertContains(EloquentMultiChainBridge::class, class_uses_recursive(PlaidInstitution::class));
        $this->assertContains('supports_liabilities', $institution->getFillable(), 'the earlier flag is untouched');
    }

    #[Test]
    public function an_institution_publishes_supports_investments_as_a_boolean_or_null_never_a_string(): void
    {
        $bridge = $this->enableRecordingBridge();
        $userId = $this->makeUser()->id;

        foreach ([true, false, null] as $i => $flag) {
            (new PlaidInstitution())->forceFill([
                'id'                   => (string) Str::uuid(),
                'user_id'              => $userId,
                'institution_id'       => 'ins_inv_flag_'.$i,
                'name'                 => 'Flag Bank '.$i,
                'supports_investments' => $flag,
            ])->save();
        }

        $payloads = $bridge->payloadsFor('plaid_institutions');
        $this->assertCount(3, $payloads);
        $published = [];
        foreach ($payloads as $payload) {
            $data = $payload['tableData'];
            $this->assertArrayHasKey('supports_investments', $data);
            $published[$data['institution_id']] = $data['supports_investments'];
        }
        $this->assertSame(['ins_inv_flag_0' => true, 'ins_inv_flag_1' => false, 'ins_inv_flag_2' => null], $published);
    }

    // ---- Statements ----

    #[Test]
    public function a_statement_is_bridged_uuid_keyed_and_soft_deleted_with_its_own_stream(): void
    {
        $uses = class_uses_recursive(PlaidStatement::class);

        $this->assertContains(EloquentMultiChainBridge::class, $uses);
        $this->assertContains(SoftDeletes::class, $uses);
        $this->assertContains(HasUuids::class, $uses);
        $this->assertSame('plaid_statements', $this->streamOf(new PlaidStatement()));
        $this->assertTrue((new PlaidStatement())->usesTimestamps());
    }

    #[Test]
    public function a_statement_fills_exactly_the_data_model_columns_and_carries_no_relation_hidden_or_appended_value(): void
    {
        $statement = new PlaidStatement();

        $this->assertEqualsCanonicalizing([
            'user_id', 'plaid_item_id', 'plaid_account_id', 'plaid_statement_id', 'period_year', 'period_month', 'posted_on',
            'document_state', 'document_bytes', 'stored_at',
        ], array_values(array_diff($statement->getFillable(), ['id'])));
        $this->assertSame([], $statement->getHidden(), 'every column replicates');
        $this->assertSame([], (new \ReflectionProperty($statement, 'with'))->getValue($statement), 'no relation is loaded on a saved instance');
        $this->assertSame([], (new \ReflectionProperty($statement, 'appends'))->getValue($statement), 'no appended value');
        $this->assertSame(['waiting', 'stored', 'refused_too_large', 'refused_not_pdf'], PlaidStatement::DOCUMENT_STATES);
    }

    #[Test]
    public function a_statement_casts_its_numbers_as_integers_its_posted_date_as_a_plain_string_and_its_store_time_as_a_date(): void
    {
        $statement = new PlaidStatement();
        $statement->setRawAttributes([
            'period_year' => '2026', 'period_month' => '3', 'document_bytes' => '123456', 'posted_on' => '2026-04-01', 'stored_at' => '2026-12-10 12:00:00',
        ], true);

        $this->assertSame(2026, $statement->period_year);
        $this->assertSame(3, $statement->period_month);
        $this->assertSame(123456, $statement->document_bytes);
        $this->assertSame('2026-04-01', $statement->posted_on, 'a plain Y-m-d string');
        $this->assertInstanceOf(\DateTimeInterface::class, $statement->stored_at);

        $this->assertArrayNotHasKey('period_year', array_filter($statement->getCasts(), fn ($cast) => in_array($cast, ['array', 'json', 'collection', 'object'], true)), 'no array cast');
        foreach ($statement->getCasts() as $column => $cast) {
            $this->assertNotContains($cast, ['array', 'json', 'collection', 'object', 'encrypted:array'], "{$column}: no array cast");
        }
    }

    #[Test]
    public function the_check_and_download_models_are_unbridged_and_never_soft_deleted_and_hide_their_fences(): void
    {
        foreach ([PlaidStatementCheck::class, PlaidStatementDownload::class] as $model) {
            $uses = class_uses_recursive($model);

            $this->assertNotContains(EloquentMultiChainBridge::class, $uses, "{$model} is per-node bookkeeping and never bridged");
            $this->assertNotContains(SoftDeletes::class, $uses, "{$model}: a soft-deleted row would keep its unique key and block every later claim");
        }

        $this->assertContains(HasUuids::class, class_uses_recursive(PlaidStatementCheck::class), 'the check row has a random UUID key');
        $this->assertSame(['attempt_id', 'download_attempt_id'], (new PlaidStatementCheck())->getHidden());
        $this->assertSame(['attempt_id', 'file_name'], (new PlaidStatementDownload())->getHidden());
    }

    #[Test]
    public function a_download_row_is_keyed_by_its_statement_id_as_a_string_that_does_not_increment(): void
    {
        $download = new PlaidStatementDownload();

        $this->assertSame('statement_id', $download->getKeyName());
        $this->assertFalse($download->getIncrementing());
        $this->assertSame('string', $download->getKeyType());
    }

    #[Test]
    public function the_check_and_download_models_cut_their_text_columns_at_the_data_model_length(): void
    {
        foreach ([[PlaidStatementCheck::class, 'message', 255], [PlaidStatementCheck::class, 'outcome', 16], [PlaidStatementDownload::class, 'message', 255], [PlaidStatementDownload::class, 'outcome', 16]] as [$class, $column, $length]) {
            $model = new $class();
            $model->{$column} = str_repeat('é', $length + 40);

            $this->assertSame($length, mb_strlen((string) $model->{$column}), "{$class}::{$column} is cut to {$length}");
        }
    }

    #[Test]
    public function saving_a_check_or_a_download_row_publishes_nothing_and_saving_a_statement_publishes_on_its_stream(): void
    {
        $user = $this->makeUser();
        $bridge = $this->enableRecordingBridge();

        (new PlaidStatementCheck())->forceFill(['plaid_item_id' => (string) Str::uuid(), 'state' => 'idle'])->save();
        (new PlaidStatementDownload())->forceFill(['statement_id' => (string) Str::uuid(), 'plaid_item_id' => (string) Str::uuid(), 'attempts' => 0])->save();
        $this->assertSame([], $bridge->streams(), 'per-node rows publish nothing');

        (new PlaidStatement())->forceFill([
            'id' => (string) Str::uuid(), 'user_id' => $user->id, 'plaid_item_id' => (string) Str::uuid(), 'plaid_account_id' => (string) Str::uuid(),
            'plaid_statement_id' => 'stmt-1', 'period_year' => 2026, 'period_month' => 3, 'posted_on' => '2026-04-01', 'document_state' => 'waiting',
        ])->save();
        $this->assertSame(['plaid_statements'], $bridge->streams());
        $data = $bridge->payloadsFor('plaid_statements')[0]['tableData'];
        $this->assertSame('stmt-1', $data['plaid_statement_id']);
        $this->assertArrayNotHasKey('statementCheck', $data, 'no relation is published');
    }

    #[Test]
    public function an_item_reads_its_check_and_statements_as_relations_and_stays_bridged(): void
    {
        $item = new PlaidItem();

        $this->assertInstanceOf(HasOne::class, $item->statementCheck());
        $this->assertInstanceOf(HasMany::class, $item->statements());
        $this->assertSame(PlaidStatementCheck::class, get_class($item->statementCheck()->getRelated()));
        $this->assertSame(PlaidStatement::class, get_class($item->statements()->getRelated()));
        $this->assertContains(EloquentMultiChainBridge::class, class_uses_recursive(PlaidItem::class), 'the item stays bridged');
        $this->assertFalse(method_exists(PlaidItem::class, 'statementStatus'), 'the status is a resource key, never a relation');
    }

    #[Test]
    public function an_institution_carries_a_nullable_boolean_supports_statements_and_stays_bridged(): void
    {
        $institution = new PlaidInstitution();

        $this->assertContains('supports_statements', $institution->getFillable());
        $this->assertSame('boolean', $institution->getCasts()['supports_statements'] ?? null);
        $this->assertArrayNotHasKey('supports_statements', $this->textBoundsOf(PlaidInstitution::class), 'never text');

        $institution->setRawAttributes(['supports_statements' => 1], true);
        $this->assertTrue($institution->supports_statements);
        $institution->setRawAttributes(['supports_statements' => 0], true);
        $this->assertFalse($institution->supports_statements);
        $institution->setRawAttributes(['supports_statements' => null], true);
        $this->assertNull($institution->supports_statements, 'null stays null (not known)');

        $this->assertContains(EloquentMultiChainBridge::class, class_uses_recursive(PlaidInstitution::class));
        $this->assertContains('supports_investments', $institution->getFillable(), 'the earlier flag is untouched');
    }

    #[Test]
    public function an_institution_publishes_supports_statements_as_a_boolean_or_null_never_a_string(): void
    {
        $bridge = $this->enableRecordingBridge();
        $userId = $this->makeUser()->id;

        foreach ([true, false, null] as $i => $flag) {
            (new PlaidInstitution())->forceFill([
                'id'                  => (string) Str::uuid(),
                'user_id'             => $userId,
                'institution_id'      => 'ins_stmt_flag_'.$i,
                'name'                => 'Flag Bank '.$i,
                'supports_statements' => $flag,
            ])->save();
        }

        $payloads = $bridge->payloadsFor('plaid_institutions');
        $this->assertCount(3, $payloads);
        $published = [];
        foreach ($payloads as $payload) {
            $data = $payload['tableData'];
            $this->assertArrayHasKey('supports_statements', $data);
            $published[$data['institution_id']] = $data['supports_statements'];
        }
        $this->assertSame(['ins_stmt_flag_0' => true, 'ins_stmt_flag_1' => false, 'ins_stmt_flag_2' => null], $published);
    }

    #[Test]
    public function an_item_carries_the_link_countries_as_a_plain_bounded_fillable_string_and_stays_bridged(): void
    {
        $item = new PlaidItem();

        $this->assertContains('country_codes', $item->getFillable(), 'the column is mass assignable');
        $this->assertArrayNotHasKey('country_codes', $item->getCasts(), 'a plain string: no cast');
        $this->assertNotContains('country_codes', $item->getHidden(), 'it is not hidden from the bridge payload');

        $bounds = (new \ReflectionMethod(PlaidItem::class, 'textBounds'))->invoke($item);
        $this->assertArrayHasKey('country_codes', $bounds);
        $this->assertSame(64, $bounds['country_codes']);

        $this->assertContains(EloquentMultiChainBridge::class, class_uses_recursive(PlaidItem::class), 'the link is still bridged');
        $this->assertSame('plaid_items', $this->streamOf($item), 'with the same stream');
    }

    #[Test]
    public function an_item_cuts_a_longer_country_list_to_64_characters_and_keeps_a_short_one(): void
    {
        $item = new PlaidItem();
        $item->country_codes = 'US,GB,ES,NL,FR,IE,CA,DE,IT,PL,DK,NO,SE,EE,LT,LV,PT,BE,AT,FI,ZZ,YY';
        $this->assertSame(64, mb_strlen((string) $item->country_codes, 'UTF-8'));

        $item->country_codes = 'US,GB';
        $this->assertSame('US,GB', $item->country_codes);
    }

    private function streamOf(object $model): ?string
    {
        if (!property_exists($model, 'stream')) {
            return null;
        }

        return (new \ReflectionProperty($model, 'stream'))->getValue($model);
    }
}
