<?php

namespace Tests\RealDatabase;

use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidItemSyncState;
use ClarionApp\PlaidIntegration\Plaid\ConsentCatalog;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use ClarionApp\PlaidIntegration\Support\DeterministicId;
use ClarionApp\PlaidIntegration\Support\KeyFingerprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Tests\RealDatabase\Concerns\ConsentsOnMariaDb;
use Tests\RealDatabase\Concerns\MakesHealthLinks;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\LiabilityCases;
use Tests\Support\PlaidStandInServer;

/**
 * The text, id, number and date bounds of liability detail, and of every
 * other column this feature writes from a value Plaid or another feature
 * supplies, on strict MariaDB (G19, G20, G29, FR-024, FR-032, SC-010; the
 * pattern of RecurringLengthTest). SQLite never enforces a length; the
 * production engine refuses an over-long string and an out-of-range decimal,
 * so only a real write through the real command proves the writer stays
 * inside every column.
 *
 * Plaid's answers, failures included, come from the package's real Guzzle
 * client against the local stand-in: Plaid-shaped bodies carrying 600
 * character multibyte text, over-long ids, odd numbers and errors with a 300
 * character display_message.
 */
#[Group('real-db')]
class LiabilityLengthTest extends RealDatabaseTestCase
{
    use MakesHealthLinks, ConsentsOnMariaDb;

    private const LIABILITIES_PATH = '/liabilities/get';

    protected array $seedTables = [
        'plaid_consent_steps', 'plaid_liabilities', 'plaid_liability_checks', 'plaid_product_refusals',
        'plaid_action_memos', 'plaid_item_health_polls', 'plaid_institution_polls', 'plaid_institutions', 'jobs', 'failed_jobs',
    ];

    private ?PlaidStandInServer $server = null;
    private string $itemId = '';
    private Carbon $now;

    protected function tearDown(): void
    {
        $this->server?->stop();
        $this->server = null;

        parent::tearDown();
    }

    /** An owner with keys and a consented link with a card, a student loan and a mortgage, history complete, never asked. */
    private function setUpLink(): void
    {
        $this->assertReady();
        $this->now = Carbon::parse('2026-12-06 10:00:00');
        $this->travelTo($this->now);
        $this->ownerWithKeys();
        $this->itemId = $this->makeLink('len', 'ins_len');
        PlaidItemSyncState::where('plaid_item_id', $this->itemId)->update(['update_status' => 'HISTORICAL_UPDATE_COMPLETE']);
        DB::table('plaid_items')->where('id', $this->itemId)->update(['consented_products' => 'liabilities,transactions', 'consented_products_at' => $this->now]);
        foreach ([['acc-card', 'credit', 'credit card'], ['acc-student', 'loan', 'student'], ['acc-mortgage', 'loan', 'mortgage'], [str_repeat('a', 64), 'credit', 'credit card']] as [$plaidId, $type, $subtype]) {
            $this->account($plaidId, $type, $subtype);
        }
        $this->server = PlaidStandInServer::start();
        $this->server->bind($this->app);
    }

    private function account(string $plaidId, string $type, string $subtype): void
    {
        $account = new PlaidAccount();
        $account->forceFill([
            'id'                   => DeterministicId::account($this->userId, $plaidId),
            'user_id'              => $this->userId,
            'plaid_item_id'        => $this->itemId,
            'plaid_account_id'     => $plaidId,
            'name'                 => 'Fixture '.substr($plaidId, 0, 12),
            'mask'                 => '0001',
            'type'                 => $type,
            'subtype'              => $subtype,
            'currency_code'        => 'USD',
            'currency_is_official' => true,
        ])->save();
    }

    private function standIn(array $behaviour, string $path = self::LIABILITIES_PATH): void
    {
        $this->server->scriptFor($path, $behaviour);
        $this->server->bind($this->app);
    }

    /** Plaid's body as sent by the stand-in: these entries only. */
    private function answerWith(?array $credit = null, ?array $student = null, ?array $mortgage = null): void
    {
        $this->standIn(['mode' => 'ok_json', 'body' => PlaidResponses::liabilitiesGet($credit, $student, $mortgage)['body']]);
    }

    /** Forget the previous request's rows, so the next one is a first request (no interval, no memo, no detail). */
    private function forgetRows(): void
    {
        foreach (['plaid_liabilities', 'plaid_liability_checks', 'plaid_action_memos', 'plaid_consent_steps', 'plaid_product_refusals'] as $table) {
            DB::table($table)->delete();
        }
    }

    private function ask(): void
    {
        $this->assertSame(0, Artisan::call('plaid:check-liabilities'), 'the command exits 0');
    }

    private function check(): object
    {
        return DB::table('plaid_liability_checks')->where('plaid_item_id', $this->itemId)->sole();
    }

    private function liabilityOf(string $plaidAccountId): object
    {
        return DB::table('plaid_liabilities')->where('id', DeterministicId::liability($this->userId, $plaidAccountId))->sole();
    }

    private function assertWithin(string $table, array $columns): void
    {
        foreach (DB::table($table)->get() as $row) {
            foreach ($columns as $column => $max) {
                $value = $row->{$column};
                if ($value !== null) {
                    $this->assertLessThanOrEqual($max, mb_strlen((string) $value, 'UTF-8'), "{$table}.{$column} within {$max} characters");
                    $this->assertTrue(mb_check_encoding((string) $value, 'UTF-8'), "{$table}.{$column} is valid UTF-8");
                }
            }
        }
    }

    private function assertEveryBound(): void
    {
        $this->assertWithin('plaid_liabilities', [
            'kind' => 16, 'interest_rate_type' => 16, 'loan_name' => 255, 'loan_status_type' => 32, 'repayment_plan_type' => 48,
            'repayment_plan_description' => 255, 'loan_type_description' => 255, 'loan_term' => 64,
        ]);
        $this->assertWithin('plaid_liability_checks', ['state' => 16, 'outcome' => 24, 'message' => 255, 'last_error_code' => 64, 'recent_requests' => 64]);
        $this->assertWithin('plaid_action_memos', ['action' => 24, 'kind' => 16, 'message' => 255, 'last_error_code' => 64]);
        $this->assertWithin('plaid_consent_steps', ['product' => 32, 'state' => 16, 'outcome' => 24, 'last_error_code' => 64]);
        $this->assertWithin('plaid_product_refusals', ['key_fingerprint' => 64, 'product' => 32, 'last_error_code' => 64]);
        $this->assertWithin('plaid_items', ['consented_products' => 255]);
        $this->assertWithin('plaid_item_sync_states', ['attention_reason' => 48, 'last_error_code' => 64, 'last_error_message' => 255]);
    }

    private function everyStoredText(): string
    {
        $text = '';
        foreach (['plaid_liabilities', 'plaid_liability_checks', 'plaid_action_memos', 'plaid_consent_steps', 'plaid_product_refusals', 'plaid_item_sync_states', 'plaid_items'] as $table) {
            $text .= (string) json_encode(DB::table($table)->get(), JSON_UNESCAPED_UNICODE);
        }

        return $text;
    }

    #[Test]
    public function six_hundred_multibyte_characters_are_cut_at_each_bound_inside_four_byte_runs_and_stored(): void
    {
        $this->setUpLink();
        // Two-, three- and four-byte characters, so every cut point falls inside a run of four-byte ones.
        $text = 'é€'.str_repeat('😀', 598);
        $this->assertSame(600, mb_strlen($text));
        $this->answerWith(
            credit: [PlaidResponses::creditLiability('acc-card', ['aprs' => [
                ['apr_percentage' => 1.5, 'apr_type' => $text, 'balance_subject_to_apr' => 10.0, 'interest_charge_amount' => 1.0],
            ]])],
            student: [PlaidResponses::studentLiability('acc-student', [
                'loan_name' => $text, 'loan_status' => ['type' => $text, 'end_date' => '2034-06-30'],
                'repayment_plan' => ['description' => $text, 'type' => $text],
            ])],
            mortgage: [PlaidResponses::mortgageLiability('acc-mortgage', [
                'loan_type_description' => $text, 'loan_term' => $text, 'interest_rate' => ['percentage' => 3.875, 'type' => $text],
            ])],
        );

        $this->ask();

        $this->assertCount(1, $this->server->requests(), 'premise: the real client met the long answer');
        $this->assertSame('ok', $this->check()->outcome, 'the write succeeded on strict MariaDB');
        $student = $this->liabilityOf('acc-student');
        $this->assertSame(mb_substr($text, 0, 255), $student->loan_name, 'the loan name is cut at 255 characters');
        $this->assertSame(mb_substr($text, 0, 32), $student->loan_status_type, 'the loan status type at 32');
        $this->assertSame(mb_substr($text, 0, 48), $student->repayment_plan_type, 'the repayment plan type at 48');
        $this->assertSame(mb_substr($text, 0, 255), $student->repayment_plan_description, 'the repayment description at 255');
        $mortgage = $this->liabilityOf('acc-mortgage');
        $this->assertSame(mb_substr($text, 0, 255), $mortgage->loan_type_description, 'the loan type description at 255');
        $this->assertSame(mb_substr($text, 0, 64), $mortgage->loan_term, 'the loan term at 64');
        $this->assertSame(mb_substr($text, 0, 16), $mortgage->interest_rate_type, 'the interest rate type at 16');
        $aprs = json_decode((string) $this->liabilityOf('acc-card')->aprs, true);
        $this->assertSame(mb_substr($text, 0, 32), $aprs[0]['type'] ?? null, 'the APR type at 32');
        $this->assertEveryBound();
    }

    #[Test]
    public function a_65_character_account_id_skips_that_entry_the_64_character_one_is_kept_and_the_run_stores_the_others(): void
    {
        $this->setUpLink();
        $this->answerWith(
            credit: [
                PlaidResponses::creditLiability(str_repeat('b', 65)),
                PlaidResponses::creditLiability(str_repeat('a', 64)),
                PlaidResponses::creditLiability('acc-card'),
            ],
            student: [PlaidResponses::studentLiability('acc-student')],
        );

        $this->ask();

        $this->assertSame('ok', $this->check()->outcome, 'the run continued');
        $stored = DB::table('plaid_liabilities')->pluck('plaid_account_id')->all();
        $this->assertEqualsCanonicalizing(
            [DeterministicId::account($this->userId, 'acc-card'), DeterministicId::account($this->userId, str_repeat('a', 64)), DeterministicId::account($this->userId, 'acc-student')],
            $stored,
            'the 65-character id is skipped, the 64-character one kept, and the others stored'
        );
        $this->assertEveryBound();
    }

    #[Test]
    public function numbers_and_dates_are_exact_or_null_never_an_error(): void
    {
        $this->setUpLink();
        // The stand-in's odd numbers are sent as the exact JSON tokens a real answer could carry.
        $this->standIn(['mode' => 'liabilities', 'odd_numbers' => true, 'bad_dates' => true, 'aprs' => 17]);

        $this->ask();

        $this->assertSame('ok', $this->check()->outcome, 'every write was accepted by strict MariaDB');
        $card = $this->liabilityOf('acc-card');
        $this->assertSame('0.0000', (string) $card->last_payment_amount, 'zero is kept');
        $this->assertSame('-12.5000', (string) $card->last_statement_balance, 'a negative is kept');
        $this->assertSame('123456789012345.6789', (string) $card->minimum_payment_amount, '15 digits before the point and 4 after fit exactly');
        $aprs = json_decode((string) $card->aprs, true);
        $this->assertCount(16, $aprs, '17 APRs: 16 are stored');
        $this->assertSame('15.241235', (string) $aprs[0]['percentage'], 'a rate is rounded at 6 decimals');
        $this->assertLessThan(65535, strlen((string) $card->aprs), 'the JSON string fits text');
        foreach (['last_payment_date', 'last_statement_issue_date', 'next_payment_due_date'] as $column) {
            $this->assertNull($card->{$column}, "an invalid {$column} is null");
        }
        $student = $this->liabilityOf('acc-student');
        $this->assertSame('0.000010', (string) $student->interest_rate_percentage, '1e-5 as a rate');
        $this->assertSame('-150.0000', (string) $student->last_payment_amount, '-1.5E+2');
        $this->assertNull($student->origination_principal_amount, 'a 20-digit amount does not fit: null');
        $this->assertNull($student->outstanding_interest_amount, 'the carry 999999999999999.99995 does not fit: null');
        $this->assertSame('18250.4000', (string) $student->last_statement_balance, 'the account\'s other values are stored');
        $this->assertNull($student->expected_payoff_date, 'an invalid date is null');
        $this->assertNull($this->liabilityOf('acc-mortgage')->interest_rate_percentage, 'the rate carry 9999.9999995 does not fit: null');
        $this->assertSame('1850.0000', (string) $this->liabilityOf('acc-mortgage')->next_monthly_payment, 'and the mortgage\'s other values are stored');

        // 1e-5 in a money field, as JSON's own float token.
        $this->forgetRows();
        $this->answerWith(credit: [PlaidResponses::creditLiability('acc-card', ['last_payment_amount' => 0.00001, 'minimum_payment_amount' => -0.00001])]);
        $this->travel(25)->hours();
        $this->ask();
        $this->assertSame('ok', $this->check()->outcome);
        $this->assertSame('0.0000', (string) $this->liabilityOf('acc-card')->last_payment_amount, '1e-5 as money rounds to 0.0000');
        $this->assertEveryBound();
    }

    #[Test]
    public function a_300_character_multibyte_display_message_and_an_over_long_error_code_never_reach_a_column(): void
    {
        $this->setUpLink();
        $this->standIn(['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'API_ERROR', 'error_code' => str_repeat('E', 70),
            'display_message' => str_repeat('é', 300), 'error_message' => str_repeat('😀', 300)]);

        $this->ask();

        $this->assertCount(1, $this->server->requests(), 'premise: the real client met the long answer');
        $check = $this->check();
        $this->assertSame(['idle', 'failed'], [$check->state, $check->outcome], 'the write succeeded on strict MariaDB');
        $this->assertSame(LiabilityCases::PLAIN, $check->message, 'the sentence, never Plaid\'s text');
        $this->assertLessThanOrEqual(64, mb_strlen((string) $check->last_error_code), 'the over-long code is dropped or cut, never stored whole');
        $this->assertStringNotContainsString(str_repeat('E', 65), (string) $check->last_error_code);
        $this->assertStringNotContainsString('é', $this->everyStoredText(), 'none of Plaid\'s display_message is stored');
        $this->assertStringNotContainsString('😀', $this->everyStoredText(), 'nor its error_message');
        $this->assertEveryBound();
    }

    #[Test]
    public function every_catalogue_sentence_is_stored_whole_in_the_check_row_and_the_memo_and_a_link_error_in_the_sync_state(): void
    {
        $this->setUpLink();
        $written = 0;
        $sentences = [];

        foreach (LiabilityCases::table() as $name => $case) {
            if ($case['kind'] === 'link' || $case['behaviour'] === null || isset($case['timeout']) || $case['kind'] === 'no_accounts') {
                continue;
            }
            $this->forgetRows();
            $this->standIn($case['behaviour']);
            $this->ask();

            $check = $this->check();
            $this->assertSame($case['outcome'], $check->outcome, "outcome for {$name}");
            $this->assertSame($case['message'], $check->message, "the sentence for {$name} is stored whole");
            $this->assertLessThanOrEqual(255, mb_strlen((string) $check->message));
            $memo = DB::table('plaid_action_memos')->where('plaid_item_id', $this->itemId)->where('action', 'liabilities')->first();
            if ($case['memo'] !== null) {
                $this->assertNotNull($memo, "the memo for {$name}");
                $this->assertSame($case['message'], $memo->message, 'the memo holds the same sentence whole');
                $this->assertSame($case['memo'], $memo->kind);
            } else {
                $this->assertNull($memo, "no memo for {$name}");
            }
            $sentences[(string) $case['message']] = true;
            $written++;
            $this->travel(8)->days();
        }

        $this->assertGreaterThanOrEqual(8, $written, 'premise: every non-link answer ran');
        $this->assertGreaterThanOrEqual(7, count($sentences), 'premise: every distinct sentence was written at least once');
        $this->assertSame(0, DB::table('plaid_liabilities')->count(), 'no failure stored detail');
        $this->assertStringNotContainsString(trim(LiabilityCases::DISPLAY), $this->everyStoredText());

        // A no-accounts answer is a success with no sentence.
        $this->forgetRows();
        $this->standIn(LiabilityCases::table()['no accounts NO_LIABILITY_ACCOUNTS']['behaviour']);
        $this->ask();
        $this->assertSame(['no_accounts', null], [$this->check()->outcome, $this->check()->message]);

        // A link error writes the link's own sentence into the sync state and the check row, and stops the link.
        $this->travel(8)->days();
        $this->forgetRows();
        $this->standIn(LiabilityCases::table()['link ITEM_LOGIN_REQUIRED']['behaviour']);
        $this->ask();
        $check = $this->check();
        $this->assertSame('link_error', $check->outcome, 'a link_error outcome fits its column');
        $state = PlaidItemSyncState::where('plaid_item_id', $this->itemId)->sole();
        $this->assertSame('needs_attention', $state->status);
        $this->assertLessThanOrEqual(255, mb_strlen((string) $state->last_error_message));
        $this->assertSame($state->last_error_message, $check->message, 'the link\'s own sentence');
        $this->assertEveryBound();

        // The catalogues themselves: every sentence this feature can store or serve fits a column of 255.
        $catalogue = [OnDemandCatalog::CONSENT_MESSAGES, OnDemandCatalog::PLAN_MESSAGES, OnDemandCatalog::INSTITUTION_UNSUPPORTED_MESSAGES, OnDemandCatalog::KEYS_MESSAGES,
            OnDemandCatalog::RATE_LIMIT_MESSAGES, OnDemandCatalog::INSTITUTION_MESSAGES, OnDemandCatalog::UNREACHABLE_MESSAGES, OnDemandCatalog::PLAIN_MESSAGES];
        foreach ($catalogue as $table) {
            $this->assertLessThanOrEqual(255, mb_strlen($table[OnDemandCatalog::ACTION_LIABILITIES]));
        }
        foreach ([ConsentCatalog::GRANTED, ConsentCatalog::NOT_GRANTED, ConsentCatalog::UNCONFIRMED, ConsentCatalog::START_FAILED, ConsentCatalog::NEEDS_REPAIR] as $sentence) {
            $this->assertLessThanOrEqual(255, mb_strlen($sentence));
        }
    }

    #[Test]
    public function a_consent_start_refusal_writes_a_keys_refusal_with_a_64_character_fingerprint_and_the_step_rows_fit(): void
    {
        $this->setUpLink();
        DB::table('plaid_items')->where('id', $this->itemId)->update(['consented_products' => 'transactions', 'consented_products_at' => null]);
        $this->server->scriptFor('/link/token/create', ['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'INVALID_INPUT', 'error_code' => 'INVALID_PRODUCT', 'display_message' => str_repeat('é', 300)]);
        $this->server->bind($this->app);

        $response = $this->startConsentOf($this->itemId);

        $response->assertStatus(409);
        $refusal = DB::table('plaid_product_refusals')->sole();
        $this->assertSame(64, mb_strlen((string) $refusal->key_fingerprint), 'premise: the fingerprint fills its column');
        $this->assertSame(KeyFingerprint::of('sandbox', 'SENTINEL-CLIENT-ID-137'), $refusal->key_fingerprint);
        $this->assertSame('INVALID_PRODUCT', $refusal->last_error_code);
        $step = DB::table('plaid_consent_steps')->sole();
        $this->assertSame(['idle', 'product_unavailable'], [$step->state, $step->outcome]);

        // An institution refusal writes the link's memo.
        $this->server->scriptFor('/link/token/create', ['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'ITEM_ERROR', 'error_code' => 'PRODUCTS_NOT_SUPPORTED', 'display_message' => str_repeat('é', 300)]);
        DB::table('plaid_product_refusals')->delete();
        $this->startConsentOf($this->itemId)->assertStatus(409);
        $memo = DB::table('plaid_action_memos')->where('plaid_item_id', $this->itemId)->sole();
        $this->assertSame(['institution', LiabilityCases::INSTITUTION], [$memo->kind, $memo->message]);
        $this->assertStringNotContainsString('é', $this->everyStoredText());
        $this->assertEveryBound();
    }

    #[Test]
    public function four_failed_confirmations_store_a_confirm_attempts_of_four_and_a_link_error_never_reaches_the_link(): void
    {
        $this->setUpLink();
        DB::table('plaid_items')->where('id', $this->itemId)->update(['consented_products' => 'transactions', 'consented_products_at' => null]);
        $this->server->scriptFor('/link/token/create', ['mode' => 'ok_json', 'body' => PlaidResponses::linkTokenCreate('link-sandbox-consent-1')['body']]);
        $this->server->scriptFor('/item/get', ['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'ITEM_ERROR', 'error_code' => 'ITEM_LOGIN_REQUIRED', 'display_message' => str_repeat('é', 300)]);
        $this->server->bind($this->app);
        $this->startConsentOf($this->itemId)->assertOk();
        $linkBefore = (array) DB::table('plaid_item_sync_states')->where('plaid_item_id', $this->itemId)->first();

        for ($n = 1; $n <= 4; $n++) {
            $this->travel(31)->seconds();
            $response = $this->finishConsentOf($this->itemId);
            $response->assertOk();
            $this->assertSame('unconfirmed', $response->json('consent.outcome'), "completion {$n}");
        }

        $step = DB::table('plaid_consent_steps')->sole();
        $this->assertSame(4, (int) $step->confirm_attempts);
        $this->assertSame(['idle', 'unconfirmed', 'ITEM_LOGIN_REQUIRED'], [$step->state, $step->outcome, $step->last_error_code]);
        $this->assertSame($linkBefore, (array) DB::table('plaid_item_sync_states')->where('plaid_item_id', $this->itemId)->first(), 'the link\'s sync state is untouched');
        $this->assertStringNotContainsString('é', $this->everyStoredText());
        $this->assertEveryBound();
    }

    /** @return list<string> the first tokens of the stand-in's long list that fit 255 characters joined */
    private function expectedCut(): array
    {
        $tokens = [];
        for ($i = 0; $i < 40; $i++) {
            $tokens[] = 'product_'.chr(97 + intdiv($i, 26)).chr(97 + $i % 26).'_name_long';
        }
        sort($tokens, SORT_STRING);
        $kept = [];
        foreach ($tokens as $token) {
            $next = implode(',', [...$kept, $token]);
            if (strlen($next) > 255) {
                break;
            }
            $kept[] = $token;
        }

        return $kept;
    }

    #[Test]
    public function a_consented_products_list_is_cut_to_255_at_a_whole_token_by_a_health_check_and_by_a_consent_completion(): void
    {
        $this->setUpLink();
        $expected = $this->expectedCut();
        $this->assertGreaterThan(255, strlen(implode(',', array_map(fn (int $i) => 'product_'.chr(97 + intdiv($i, 26)).chr(97 + $i % 26).'_name_long', range(0, 39)))), 'premise: the list Plaid sends is too long');
        $this->assertLessThanOrEqual(255, strlen(implode(',', $expected)));
        $this->assertGreaterThan(5, count($expected));

        // Through plaid:check-health.
        $this->server->scriptFor('/item/get', ['mode' => 'item_get', 'long_list' => true]);
        $this->server->scriptFor('/institutions/get_by_id', ['mode' => 'ok_json', 'body' => PlaidResponses::institution('ins_len', products: ['transactions'])['body']]);
        $this->server->bind($this->app);
        $this->assertSame(0, Artisan::call('plaid:check-health'), 'every write succeeded on strict MariaDB');
        $stored = (string) DB::table('plaid_items')->where('id', $this->itemId)->value('consented_products');
        $this->assertSame(implode(',', $expected), $stored, 'cut at a whole token, never inside one');
        $this->assertLessThanOrEqual(255, strlen($stored));
        $this->assertNotNull(DB::table('plaid_items')->where('id', $this->itemId)->value('health_checked_at'), 'premise: the health check wrote the link');

        // Through a consent completion (the institution check above said the institution lacks the product: forget it).
        DB::table('plaid_institutions')->delete();
        DB::table('plaid_items')->where('id', $this->itemId)->update(['consented_products' => 'transactions', 'consented_products_at' => null]);
        $this->server->scriptFor('/link/token/create', ['mode' => 'ok_json', 'body' => PlaidResponses::linkTokenCreate('link-sandbox-consent-1')['body']]);
        $this->server->scriptFor('/item/get', ['mode' => 'item_get', 'long_list' => true]);
        $this->server->bind($this->app);
        $this->startConsentOf($this->itemId)->assertOk();
        $this->finishConsentOf($this->itemId)->assertOk();
        $stored = (string) DB::table('plaid_items')->where('id', $this->itemId)->value('consented_products');
        $this->assertSame(implode(',', $expected), $stored, 'the completion cuts it the same way');
        $this->assertEveryBound();
    }

    #[Test]
    public function an_institutions_supports_liabilities_is_written_true_false_and_left_null_by_a_health_check(): void
    {
        $this->setUpLink();
        $cases = [
            'ins_yes'     => [PlaidResponses::institution('ins_yes', products: ['liabilities', 'transactions'])['body'], 1],
            'ins_no'      => [PlaidResponses::institution('ins_no', products: ['transactions'])['body'], 0],
            'ins_unknown' => [PlaidResponses::institution('ins_unknown', omit: ['institution.products'])['body'], null],
        ];

        foreach ($cases as $institutionId => [$body, $expected]) {
            DB::table('plaid_item_health_polls')->delete();
            DB::table('plaid_institution_polls')->delete();
            DB::table('plaid_items')->where('id', $this->itemId)->update(['institution_id' => $institutionId]);
            $this->server->scriptFor('/item/get', ['mode' => 'item_get', 'consented_products' => ['transactions']]);
            $this->server->scriptFor('/institutions/get_by_id', ['mode' => 'ok_json', 'body' => $body]);
            $this->server->bind($this->app);

            $this->assertSame(0, Artisan::call('plaid:check-health'), "{$institutionId}: every write succeeded");

            $row = DB::table('plaid_institutions')->where('user_id', $this->userId)->where('institution_id', $institutionId)->first();
            $this->assertNotNull($row, "{$institutionId}: the institution was written");
            $this->assertSame($expected, $row->supports_liabilities === null ? null : (int) $row->supports_liabilities, "{$institutionId}: supports_liabilities");
            $this->travel(2)->days();
        }
    }
}
