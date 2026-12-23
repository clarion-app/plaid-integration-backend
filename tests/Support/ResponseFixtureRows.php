<?php

namespace Tests\Support;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The fixed rows behind responses.json (a credential, two links with their
 * accounts, transactions with every detail column set, a recurring stream,
 * investment holdings and transactions, a liability, a stored statement and
 * a served logo), written through the models under the frozen capture
 * instant. The fixture generator wrote them before it asked every GET route;
 * the response test writes them again the same way.
 *
 * For a Tests\TestCase signed-in user with UpgradeFixtures::APP_KEY set and
 * the fixture owner (RESPONSE_OWNER_ID) already stored.
 */
trait ResponseFixtureRows
{
    /** The owner of every row. */
    protected const RESPONSE_OWNER_ID = '6a0c3f52-8d1e-4b7a-9c25-11a2b3c4d5e6';

    /** Text with unicode, quotes, a slash and a backslash. */
    protected const RESPONSE_AWKWARD_TEXT = 'Café "Zoë" / Ünïcødé — 日本 \\ back';

    /** Fixed ids of the rows behind responses.json. */
    protected const RESPONSE_IDS = [
        'item_a'        => 'a11ce000-0159-4a00-8a00-00000000000a',
        'item_b'        => 'b0b00000-0159-4b00-8b00-00000000000b',
        'logo_image'    => 'd0d00000-0159-4d00-8d00-000000000001',
        'merchant_logo' => 'd0d00000-0159-4d00-8d00-000000000002',
        'served_logo'   => 'e0e00000-0159-4e00-8e00-000000000001',
        'attempt'       => 'f0f00000-0159-4f00-8f00-000000000001',
    ];

    /** The statement document served by GET statements/{id}/document, a small PDF-shaped text. */
    protected const RESPONSE_DOCUMENT = "%PDF-1.4\n% upgrade fixture statement\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";

    /** The fixed rows behind responses.json, written through the models. */
    protected function writeResponseRows(): void
    {
        $owner = self::RESPONSE_OWNER_ID;
        $ids = self::RESPONSE_IDS;
        $save = function (string $class, array $values): \Illuminate\Database\Eloquent\Model {
            $model = new $class();
            $model->forceFill($values)->save();

            return $model;
        };
        $credential = $this->sentinelCredentials(User::findOrFail($owner));
        $fingerprint = \ClarionApp\PlaidIntegration\Sync\LinkAvailability::fingerprintOf($credential);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        $merchantUrl = 'https://plaid-merchant-logos.plaid.com/upgrade_responses.png';
        $now = Carbon::now();
        $acc = fn (string $suffix) => DeterministicId::account($owner, 'acc-upgrade-responses-'.$suffix);
        $models = 'ClarionApp\\PlaidIntegration\\Models\\';

        foreach (['a' => $ids['item_a'], 'b' => $ids['item_b']] as $key => $itemId) {
            $save($models.'PlaidItem', [
                'id' => $itemId, 'user_id' => $owner, 'plaid_item_id' => 'item-upgrade-responses-'.$key,
                'institution_id' => 'ins_upgrade_responses_'.$key, 'institution_name' => 'Upgrade Responses Bank '.strtoupper($key),
                'key_fingerprint' => $fingerprint, 'consent_expires_at' => '2027-06-01 00:00:00',
                'bank_last_success_at' => '2026-12-23 11:00:00', 'health_checked_at' => '2026-12-23 12:00:00',
                'consented_products' => $key === 'a' ? 'investments,liabilities,statements,transactions' : 'transactions',
                'consented_products_at' => $key === 'a' ? '2026-12-22 08:00:00' : null, 'country_codes' => 'US',
            ]);
            $save($models.'PlaidItemSecret', ['plaid_item_id' => $itemId, 'user_id' => $owner, 'access_token' => self::SENTINEL_ACCESS_TOKEN.'-responses-'.$key]);
            $save($models.'PlaidItemSyncState', [
                'plaid_item_id' => $itemId, 'user_id' => $owner, 'status' => PlaidItemSyncState::STATUS_ACTIVE,
                'cursor' => 'cursor-upgrade-responses-'.$key, 'update_status' => 'HISTORICAL_UPDATE_COMPLETE',
                'last_success_at' => '2026-12-23 12:00:00', 'last_attempt_at' => '2026-12-23 12:00:00',
                'sync_requested_at' => '2026-12-23 11:59:30', 'sync_started_at' => '2026-12-23 11:59:31', 'sync_finished_at' => '2026-12-23 12:00:00',
                'detail_backfill' => 'done',
            ]);
        }

        $save($models.'PlaidInstitution', [
            'id' => DeterministicId::institution($owner, 'ins_upgrade_responses_a'), 'user_id' => $owner,
            'institution_id' => 'ins_upgrade_responses_a', 'name' => self::RESPONSE_AWKWARD_TEXT, 'website' => 'https://bank-a.example',
            'oauth' => true, 'health' => 'HEALTHY', 'health_checked_at' => '2026-12-23 12:00:00',
            'supports_liabilities' => true, 'supports_investments' => true, 'supports_statements' => true,
        ]);
        $save($models.'PlaidInstitutionLogo', [
            'id' => DeterministicId::institutionLogo($owner, 'ins_upgrade_responses_a'), 'user_id' => $owner,
            'institution_id' => 'ins_upgrade_responses_a', 'served_id' => $ids['served_logo'],
            'content_sha256' => hash('sha256', $png), 'format' => 'png', 'width' => 1, 'height' => 1,
            'byte_size' => strlen($png), 'data' => base64_encode($png),
        ]);
        DB::table('plaid_logo_images')->insert([
            'id' => $ids['logo_image'], 'content_sha256' => hash('sha256', $png), 'format' => 'png', 'width' => 1, 'height' => 1,
            'byte_size' => strlen($png), 'data' => $png, 'created_at' => $now->toDateTimeString(), 'updated_at' => $now->toDateTimeString(),
        ]);
        DB::table('plaid_merchant_logos')->insert([
            'id' => $ids['merchant_logo'], 'url' => $merchantUrl, 'status' => 'stored', 'attempts' => 1,
            'last_attempt_at' => '2026-12-23 11:00:00', 'image_id' => $ids['logo_image'], 'stored_at' => '2026-12-23 11:00:01',
            'created_at' => '2026-12-23 10:59:00', 'updated_at' => '2026-12-23 11:00:01',
        ]);

        $accounts = [
            ['checking', $ids['item_a'], 'depository', 'checking', '1201.5500', '1100.0000', null],
            ['card', $ids['item_a'], 'credit', 'credit card', '410.2500', '4589.7500', '5000.0000'],
            ['brokerage', $ids['item_a'], 'investment', 'brokerage', '25000.1234', null, null],
            ['savings', $ids['item_b'], 'depository', 'savings', '-0.0100', '0.0000', null],
        ];
        foreach ($accounts as $i => [$suffix, $itemId, $type, $subtype, $current, $available, $limit]) {
            $save($models.'PlaidAccount', [
                'id' => $acc($suffix), 'user_id' => $owner, 'plaid_item_id' => $itemId,
                'plaid_account_id' => 'acc-upgrade-responses-'.$suffix, 'name' => 'Upgrade '.$suffix.' "account"',
                'official_name' => $suffix === 'checking' ? self::RESPONSE_AWKWARD_TEXT : null, 'mask' => sprintf('%04d', 3100 + $i),
                'type' => $type, 'subtype' => $subtype, 'currency_code' => 'USD', 'currency_is_official' => true,
                'current_balance' => $current, 'available_balance' => $available, 'credit_limit' => $limit,
                'balance_updated_at' => '2026-12-23 12:00:00',
            ]);
        }

        $transaction = function (string $plaidId, string $account, string $date, string $amount, array $detail = []) use ($save, $models, $owner): string {
            $id = DeterministicId::transaction($owner, $plaidId);
            $save($models.'PlaidTransaction', array_replace([
                'id' => $id, 'user_id' => $owner, 'plaid_account_id' => $account, 'plaid_transaction_id' => $plaidId,
                'date' => $date, 'name' => 'Upgrade '.$plaidId, 'merchant_name' => 'Upgrade Merchant', 'amount' => $amount,
                'currency_code' => 'USD', 'currency_is_official' => true, 'category_primary' => 'FOOD_AND_DRINK',
                'category_detailed' => 'FOOD_AND_DRINK_COFFEE', 'pending' => false, 'payment_channel' => 'in store',
            ], $detail));

            return $id;
        };
        $full = $transaction('tx-upgrade-responses-1', $acc('checking'), '2026-12-21', '42.1500', [
            'authorized_date' => '2026-12-20', 'name' => self::RESPONSE_AWKWARD_TEXT, 'payment_channel' => 'online',
            'merchant_website' => 'fixturecoffee.example', 'merchant_entity_id' => 'eyg8o776k0QmNgVpAmaQj4WgzW9Qzo6O51gdd',
            'category_confidence' => 'HIGH', 'transaction_datetime' => '2026-12-21 10:15:30', 'authorized_datetime' => '2026-12-20 09:00:00',
            'check_number' => '1042', 'account_owner' => 'Pat Example', 'original_description' => 'FIXTURE COFFEE #12 SEATTLE WA 4521',
            'logo_url' => $merchantUrl, 'category_icon_url' => 'https://plaid-category-icons.plaid.com/PFC_FOOD_AND_DRINK.png',
            'location_address' => '12 Pike Street', 'location_city' => 'Seattle', 'location_region' => 'WA',
            'location_postal_code' => '98101', 'location_country' => 'US', 'location_store_number' => '12',
            'location_lat' => '47.608013', 'location_lon' => '-122.335167',
            'payment_reference_number' => 'REF-0001', 'payment_ppd_id' => 'PPD-0001', 'payment_payee' => 'Fixture Coffee Ltd',
            'payment_payer' => 'Pat Example', 'payment_by_order_of' => 'Pat Example Trust', 'payment_method' => 'ACH',
            'payment_processor' => 'Fixture Processor', 'payment_reason' => 'Morning coffee',
            'counterparties' => json_encode([
                ['name' => 'Fixture Coffee', 'type' => 'merchant', 'website' => 'fixturecoffee.example', 'logo_url' => $merchantUrl, 'entity_id' => 'eyg8o776k0QmNgVpAmaQj4WgzW9Qzo6O51gdd', 'confidence_level' => 'VERY_HIGH'],
            ]),
        ]);
        $transaction('tx-upgrade-responses-2', $acc('checking'), '2026-12-20', '-1500.0000');
        $transaction('tx-upgrade-responses-3', $acc('card'), '2026-12-20', '9.9900');
        $transaction('tx-upgrade-responses-4', $acc('savings'), '2026-12-19', '0.0100');

        $save($models.'PlaidRecurringStream', [
            'id' => DeterministicId::recurringStream($owner, 'stream-upgrade-responses'), 'user_id' => $owner,
            'plaid_item_id' => $ids['item_a'], 'plaid_account_id' => $acc('checking'), 'plaid_stream_id' => 'stream-upgrade-responses',
            'direction' => 'outflow', 'description' => self::RESPONSE_AWKWARD_TEXT, 'merchant_name' => 'Upgrade Merchant', 'frequency' => 'MONTHLY',
            'category_primary' => 'FOOD_AND_DRINK', 'category_detailed' => 'FOOD_AND_DRINK_COFFEE',
            'average_amount' => '42.1500', 'average_currency_code' => 'USD', 'average_currency_is_official' => true,
            'last_amount' => '42.1500', 'last_currency_code' => 'USD', 'last_currency_is_official' => true,
            'first_date' => '2026-10-21', 'last_date' => '2026-12-21', 'predicted_next_date' => '2027-01-21',
            'plaid_is_active' => true, 'plaid_status' => 'MATURE', 'transaction_ids' => json_encode([$full]),
        ]);
        DB::table('plaid_items')->where('id', $ids['item_a'])->update(['recurring_received_at' => '2026-12-23 12:05:00']);

        $save($models.'PlaidLiability', [
            'id' => DeterministicId::liability($owner, 'acc-upgrade-responses-card'), 'user_id' => $owner,
            'plaid_item_id' => $ids['item_a'], 'plaid_account_id' => $acc('card'), 'kind' => 'credit',
            'aprs' => json_encode([['type' => 'purchase_apr', 'percentage' => '24.99', 'balance_subject_to_apr' => '410.25', 'interest_charge_amount' => '8.12']]),
            'is_overdue' => false, 'last_payment_amount' => '120.0000', 'last_payment_date' => '2026-12-01',
            'last_statement_balance' => '410.2500', 'last_statement_issue_date' => '2026-11-28', 'minimum_payment_amount' => '25.0000',
            'next_payment_due_date' => '2027-01-15', 'received_at' => '2026-12-23 12:06:00',
        ]);

        $security = DeterministicId::security($owner, 'sec-upgrade-responses');
        $save($models.'PlaidSecurity', [
            'id' => $security, 'user_id' => $owner, 'plaid_security_id' => 'sec-upgrade-responses', 'name' => 'Upgrade Index Fund',
            'ticker_symbol' => 'UPGR', 'type' => 'etf', 'currency_code' => 'USD', 'currency_is_official' => true,
            'described_at' => '2026-12-23 12:07:00',
        ]);
        $save($models.'PlaidInvestmentAccount', [
            'id' => DeterministicId::investmentAccount($owner, 'acc-upgrade-responses-brokerage'), 'user_id' => $owner,
            'plaid_item_id' => $ids['item_a'], 'plaid_account_id' => $acc('brokerage'),
            'holdings' => json_encode([['security_id' => $security, 'quantity' => '10.5000000000', 'price' => '101.25', 'price_as_of' => '2026-12-22', 'value' => '1063.1250', 'cost_basis' => '1000.00', 'currency_code' => 'USD', 'currency_is_official' => true]]),
            'holdings_count' => 1, 'holdings_truncated' => false,
        ]);
        $save($models.'PlaidInvestmentReceipt', [
            'id' => DeterministicId::investmentReceipt($owner, 'acc-upgrade-responses-brokerage'), 'user_id' => $owner,
            'plaid_item_id' => $ids['item_a'], 'plaid_account_id' => $acc('brokerage'),
            'holdings_received_at' => '2026-12-23 12:07:00', 'transactions_received_at' => '2026-12-23 12:07:01',
        ]);
        foreach ([['1', '2026-12-18', 'buy', '10.5000000000', '-1063.125000'], ['2', '2026-12-17', 'dividend', null, '4.200000'], ['3', '2026-12-17', 'fee', null, '-1.000000']] as [$n, $date, $type, $quantity, $amount]) {
            $save($models.'PlaidInvestmentTransaction', [
                'id' => DeterministicId::investmentTransaction($owner, 'invtx-upgrade-responses-'.$n), 'user_id' => $owner,
                'plaid_item_id' => $ids['item_a'], 'plaid_account_id' => $acc('brokerage'),
                'plaid_investment_transaction_id' => 'invtx-upgrade-responses-'.$n, 'security_id' => $type === 'fee' ? null : $security,
                'date' => $date, 'type' => $type, 'subtype' => $type, 'name' => 'Upgrade '.$type, 'quantity' => $quantity,
                'price' => $quantity === null ? null : '101.2500000000', 'amount' => $amount, 'fees' => '0.000000',
                'currency_code' => 'USD', 'currency_is_official' => true,
            ]);
        }

        $statementId = DeterministicId::statement($owner, 'stmt-upgrade-responses');
        $save($models.'PlaidStatement', [
            'id' => $statementId, 'user_id' => $owner, 'plaid_item_id' => $ids['item_a'], 'plaid_account_id' => $acc('checking'),
            'plaid_statement_id' => 'stmt-upgrade-responses', 'period_year' => 2026, 'period_month' => 11, 'posted_on' => '2026-11-30',
            'document_state' => 'stored', 'document_bytes' => strlen(self::RESPONSE_DOCUMENT), 'stored_at' => '2026-12-23 12:08:00',
        ]);
        $store = $this->app->make(\ClarionApp\PlaidIntegration\Statements\StatementStore::class);
        $cipher = $this->app->make(\ClarionApp\PlaidIntegration\Statements\DocumentCipher::class);
        $fileName = $ids['attempt'].'.cps';
        file_put_contents($store->path($fileName), $cipher->encrypt(self::RESPONSE_DOCUMENT, $statementId));
        $save($models.'PlaidStatementDownload', [
            'statement_id' => $statementId, 'plaid_item_id' => $ids['item_a'], 'attempt_id' => $ids['attempt'], 'attempts' => 1,
            'first_attempt_at' => '2026-12-23 12:08:00', 'last_attempt_at' => '2026-12-23 12:08:00', 'outcome' => 'stored',
            'file_name' => $fileName, 'file_bytes' => filesize($store->path($fileName)), 'stored_at' => '2026-12-23 12:08:00',
        ]);
    }
}
