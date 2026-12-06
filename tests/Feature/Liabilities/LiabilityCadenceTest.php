<?php

namespace Tests\Feature\Liabilities;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Sync\LiabilityStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksLiabilities;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * How liability detail stays current without the owner asking (G11, G15 retry
 * part, FR-015, FR-017, US4 scenarios 1, 3 and 4, QS section 7): the routine
 * request a day after the last success, the retry an hour after a temporary
 * failure, what a later answer replaces and what it leaves alone. Links are
 * made through POST /items and the queued first download; the command under
 * test is the real `plaid:check-liabilities`; Plaid is scripted at the HTTP
 * transport, and every failure goes through the production client.
 */
class LiabilityCadenceTest extends TestCase
{
    use ChecksLiabilities;

    private const T0 = '2026-12-06 09:00:00';
    private const FAILED_SENTENCE = 'Clarion could not reach Plaid, so liability details could not be updated. Clarion will try again later.';

    private User $owner;
    private ScriptedPlaidTransport $plaid;
    private Carbon $t0;

    /** @var array|callable what /liabilities/get answers now */
    private $answer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::T0));
        $this->owner = $this->makeUser();
        $this->sentinelCredentials($this->owner);
        $this->plaid = $this->scriptPlaidRoutes();
    }

    private function fullAnswer(): array
    {
        return PlaidResponses::liabilitiesGet(
            credit: [PlaidResponses::creditLiability('acc-card')],
            student: [PlaidResponses::studentLiability('acc-student')],
            mortgage: [PlaidResponses::mortgageLiability('acc-mortgage')],
        );
    }

    private function temporaryFailure(): array
    {
        return PlaidResponses::error('API_ERROR', 'INTERNAL_SERVER_ERROR', null, 500);
    }

    /** The link with its history complete and consent recorded, and its first check done at T0. */
    private function checkedLink(?array $first = null): string
    {
        $itemId = $this->linkWithLiabilityAccounts($this->owner, $this->plaid);
        $this->grantByHealthCheck($this->plaid);
        $this->answer = $first ?? $this->fullAnswer();
        $this->answerLiabilitiesWith($this->plaid, fn () => $this->answer);

        $this->t0 = Carbon::now()->startOfSecond();
        $this->travelTo($this->t0);
        $this->runLiabilityCheck();
        $this->assertCount(1, $this->liabilityRequests($this->plaid), 'premise: the first check asked once');

        return $itemId;
    }

    private function at(int $secondsAfterFirstCheck): void
    {
        $this->travelTo($this->t0->copy()->addSeconds($secondsAfterFirstCheck));
    }

    private function asked(): int
    {
        return count($this->liabilityRequests($this->plaid));
    }

    /** @return array<string, ?array> every liability the link serves, by Plaid account id */
    private function liabilitiesOf(string $itemId): array
    {
        $item = $this->listedItem($this->owner, $itemId);
        $out = [];
        foreach (['acc-card', 'acc-student', 'acc-mortgage', 'acc-checking'] as $plaidId) {
            $out[$plaidId] = $this->accountOf($item, $this->owner, $plaidId)['liability'];
        }

        return $out;
    }

    #[Test]
    public function the_routine_request_is_made_at_exactly_twenty_four_hours_after_the_last_success_and_not_a_second_before(): void
    {
        $itemId = $this->checkedLink();

        $this->at(86400 - 1);
        $this->runLiabilityCheck();
        $this->assertSame(1, $this->asked(), 'one second before the day is over: nothing is asked');

        $this->at(86400);
        $this->runLiabilityCheck();
        $this->assertSame(2, $this->asked(), 'at +24 h: asked exactly once');
        $this->assertSame($this->t0->copy()->addDay()->toIso8601ZuluString(), $this->listedItem($this->owner, $itemId)['liabilities']['received_at']);

        $this->at(86400 + 300);
        $this->runLiabilityCheck();
        $this->assertSame(2, $this->asked(), 'five minutes later nothing is owed again');
    }

    #[Test]
    public function the_scheduler_grid_lands_the_routine_request_within_twenty_four_hours_and_ten_minutes_never_before_the_day_is_over(): void
    {
        $this->checkedLink();

        $landed = null;
        for ($second = 300; $second <= 86400 + 600; $second += 300) {
            $this->at($second);
            $this->runLiabilityCheck();
            if ($this->asked() === 2) {
                $landed = $second;
                break;
            }
        }

        $this->assertNotNull($landed, 'the routine request was made');
        $this->assertGreaterThanOrEqual(86400, $landed, 'never before the day is over');
        $this->assertLessThanOrEqual(86400 + 600, $landed, 'SC-003: within 24 h and 10 minutes');
        $this->assertSame(2, $this->asked(), 'exactly one routine request');
    }

    #[Test]
    public function the_second_answers_changed_statement_balance_minimum_payment_due_date_and_last_payment_replace_the_stored_ones(): void
    {
        $itemId = $this->checkedLink();
        $before = $this->liabilitiesOf($itemId)['acc-card'];
        $this->assertSame('1542.3300', $before['last_statement_balance'], 'premise: the first answer is stored');

        $this->answer = PlaidResponses::liabilitiesGet(
            credit: [PlaidResponses::creditLiability('acc-card', [
                'last_statement_balance' => 1600.5,
                'minimum_payment_amount' => 40.0,
                'next_payment_due_date'  => '2027-01-23',
                'last_payment_amount'    => 150.0,
                'last_payment_date'      => '2026-12-20',
            ])],
            student: [PlaidResponses::studentLiability('acc-student')],
            mortgage: [PlaidResponses::mortgageLiability('acc-mortgage')],
        );
        $this->at(86400);
        $this->runLiabilityCheck();

        $this->assertSame(2, $this->asked(), 'premise: the routine request was made');
        $card = $this->liabilitiesOf($itemId)['acc-card'];
        $this->assertSame('1600.5000', $card['last_statement_balance']);
        $this->assertSame('40.0000', $card['minimum_payment_amount']);
        $this->assertSame('2027-01-23', $card['next_payment_due_date']);
        $this->assertSame('150.0000', $card['last_payment_amount']);
        $this->assertSame('2026-12-20', $card['last_payment_date']);
        $this->assertSame($this->t0->copy()->addDay()->toIso8601ZuluString(), $card['received_at']);
        $this->assertSame($before['aprs'], $card['aprs'], 'a value the answer repeats is unchanged');
        $this->assertSame(3, DB::table('plaid_liabilities')->count(), 'replaced in place, not added to');
    }

    #[Test]
    public function an_answer_that_omits_the_mortgage_leaves_its_values_and_received_time_unchanged_and_deletes_nothing(): void
    {
        $itemId = $this->checkedLink();
        $before = $this->liabilitiesOf($itemId);
        $this->assertNotNull($before['acc-mortgage'], 'premise: the mortgage has detail');

        $this->answer = PlaidResponses::liabilitiesGet(
            credit: [PlaidResponses::creditLiability('acc-card', ['last_statement_balance' => 1700.0])],
            student: [PlaidResponses::studentLiability('acc-student')],
            mortgage: [],
        );
        $this->at(86400);
        $this->runLiabilityCheck();

        $this->assertSame(2, $this->asked(), 'premise: the routine request was made');
        $after = $this->liabilitiesOf($itemId);
        $this->assertSame($before['acc-mortgage'], $after['acc-mortgage'], 'the mortgage is exactly what it was, received_at included');
        $this->assertSame($this->t0->toIso8601ZuluString(), $after['acc-mortgage']['received_at']);
        $this->assertSame('1700.0000', $after['acc-card']['last_statement_balance'], 'premise: the others took the answer');
        $this->assertSame($this->t0->copy()->addDay()->toIso8601ZuluString(), $after['acc-card']['received_at']);
        $this->assertSame(3, DB::table('plaid_liabilities')->whereNull('deleted_at')->count(), 'nothing is deleted');
        $this->assertSame(3, DB::table('plaid_liabilities')->count());
    }

    #[Test]
    public function an_answer_that_omits_a_value_previously_given_stores_null_for_it(): void
    {
        $itemId = $this->checkedLink();
        $this->assertSame('35.0000', $this->liabilitiesOf($itemId)['acc-card']['minimum_payment_amount'], 'premise: the first answer gave it');

        $card = PlaidResponses::creditLiability('acc-card');
        unset($card['minimum_payment_amount']);
        $this->answer = PlaidResponses::liabilitiesGet(credit: [$card], student: [PlaidResponses::studentLiability('acc-student')], mortgage: [PlaidResponses::mortgageLiability('acc-mortgage')]);
        $this->at(86400);
        $this->runLiabilityCheck();

        $this->assertSame(2, $this->asked(), 'premise: the routine request was made');
        $stored = $this->liabilitiesOf($itemId)['acc-card'];
        $this->assertArrayHasKey('minimum_payment_amount', $stored);
        $this->assertNull($stored['minimum_payment_amount'], 'the omitted value is null, not the old one');
        $this->assertSame('1542.3300', $stored['last_statement_balance'], 'the values it did send are served');
        $this->assertSame($this->t0->copy()->addDay()->toIso8601ZuluString(), $stored['received_at']);
    }

    #[Test]
    public function an_account_reported_later_under_a_student_loan_changes_its_kind_and_nulls_every_credit_value(): void
    {
        $itemId = $this->checkedLink();
        $before = $this->liabilitiesOf($itemId)['acc-card'];
        $this->assertSame('credit', $before['kind']);
        $this->assertCount(3, $before['aprs'], 'premise: the card had three interest rates');

        $this->answer = PlaidResponses::liabilitiesGet(
            student: [[
                'account_id'               => 'acc-card',
                'loan_name'                => 'Moved Loan',
                'interest_rate_percentage' => 4.5,
            ]],
        );
        $this->at(86400);
        $this->runLiabilityCheck();

        $this->assertSame(2, $this->asked(), 'premise: the routine request was made');
        $after = $this->liabilitiesOf($itemId)['acc-card'];
        $this->assertSame('student', $after['kind']);
        $this->assertSame('Moved Loan', $after['loan_name']);
        $this->assertSame('4.500000', $after['interest_rate_percentage']);
        $this->assertSame([], $after['aprs'], 'the card\'s interest rates are gone');
        foreach (['last_statement_balance', 'last_statement_issue_date', 'minimum_payment_amount', 'next_payment_due_date', 'last_payment_amount', 'last_payment_date'] as $key) {
            $this->assertArrayHasKey($key, $after);
            $this->assertNull($after[$key], "{$key} was the card's and the student answer did not send it");
        }
        $this->assertSame($this->t0->copy()->addDay()->toIso8601ZuluString(), $after['received_at']);
        $this->assertSame(3, DB::table('plaid_liabilities')->count(), 'the same row, changed in place');
    }

    #[Test]
    public function a_temporary_failure_is_not_retried_at_3600_seconds_and_is_retried_once_at_3601_with_the_stored_detail_untouched(): void
    {
        $itemId = $this->checkedLink();
        $stored = $this->liabilitiesOf($itemId);

        $this->answer = $this->temporaryFailure();
        $this->at(86400);
        $this->runLiabilityCheck();
        $this->assertSame(2, $this->asked(), 'premise: the routine request was made and failed');
        $item = $this->listedItem($this->owner, $itemId);
        $this->assertSame('failed', $item['liabilities']['state']);
        $this->assertSame(self::FAILED_SENTENCE, $item['liabilities']['message']);
        $this->assertSame($this->t0->toIso8601ZuluString(), $item['liabilities']['received_at'], 'the last success is still the first check');
        $this->assertSame($stored, $this->liabilitiesOf($itemId), 'stored detail is byte-identical after the failure');

        $this->at(86400 + 3600);
        $this->runLiabilityCheck();
        $this->assertSame(2, $this->asked(), 'not retried at +3600 s');

        $this->at(86400 + 3601);
        $this->runLiabilityCheck();
        $this->assertSame(3, $this->asked(), 'retried once at +3601 s');
        $this->assertSame($stored, $this->liabilitiesOf($itemId), 'stored detail is still byte-identical');
        $this->assertSame('failed', $this->listedItem($this->owner, $itemId)['liabilities']['state']);

        $this->at(86400 + 3602);
        $this->runLiabilityCheck();
        $this->assertSame(3, $this->asked(), 'and once only');
    }

    #[Test]
    public function a_failure_of_a_request_made_for_a_new_consent_is_retried_an_hour_later_although_the_last_success_is_under_a_day_old(): void
    {
        $itemId = $this->checkedLink();
        $stored = $this->liabilitiesOf($itemId);

        // The bank connection later reports transactions only, and the owner adds liability details again.
        $this->at(7200);
        $this->recordConsent([$itemId], 'transactions');
        $this->plaid->routeAlways('/link/token/create', fn () => PlaidResponses::linkTokenCreate());
        $this->plaid->routeAlways('/item/get', fn () => PlaidResponses::itemGet(
            lastSuccess: Carbon::now()->subHour()->toIso8601ZuluString(),
            consentedProducts: ['liabilities', 'transactions'],
        ));
        $this->assertSame('not_consented', $this->listedItem($this->owner, $itemId)['liabilities']['state'], 'premise: the consent is offered again');
        $response = $this->completeConsent($this->owner, $itemId);
        $response->assertOk();
        $this->assertSame('granted', $response->json('consent.outcome'), 'premise: the consent was granted');

        $this->answer = $this->temporaryFailure();
        $this->runLiabilityCheck();
        $this->assertSame(2, $this->asked(), 'premise: the new consent was asked for at once and failed');
        $item = $this->listedItem($this->owner, $itemId);
        $this->assertSame('failed', $item['liabilities']['state']);
        $this->assertSame($this->t0->toIso8601ZuluString(), $item['liabilities']['received_at'], 'premise: the last success is two hours old, not a day');

        $this->at(7200 + 3600);
        $this->runLiabilityCheck();
        $this->assertSame(2, $this->asked(), 'not retried at +3600 s');

        $this->at(7200 + 3601);
        $this->runLiabilityCheck();
        $this->assertSame(3, $this->asked(), 'retried once at +3601 s: the failure, not the routine day, makes it owed');
        $this->assertSame($stored, $this->liabilitiesOf($itemId), 'stored detail is untouched');
    }

    #[Test]
    public function a_first_request_that_fails_shows_failed_with_the_sentence_and_never_and_not_the_waiting_sentence_while_an_unasked_link_waits(): void
    {
        $user = $this->owner;
        $good = $this->linkCardLink($user, $this->plaid, 'good');
        $bad = $this->linkCardLink($user, $this->plaid, 'bad');
        $this->recordConsent([$good, $bad]);
        $badToken = $this->accessTokenFor('bad');
        $this->answerLiabilitiesWith($this->plaid, fn (array $body) => ($body['access_token'] ?? '') === $badToken
            ? $this->temporaryFailure()
            : PlaidResponses::liabilitiesGet(credit: [PlaidResponses::creditLiability('acc-'.$this->linkKeyOfToken((string) $body['access_token']).'-card')]));

        foreach ([$good, $bad] as $id) {
            $item = $this->listedItem($user, $id);
            $this->assertSame('waiting', $item['liabilities']['state'], 'a consented link not yet asked waits');
            $this->assertSame(LiabilityStatus::WAITING_FIRST_MESSAGE, $item['liabilities']['message']);
        }

        $this->runLiabilityCheck();

        $this->assertCount(2, $this->liabilityRequests($this->plaid), 'premise: both links were asked once');
        $failed = $this->listedItem($user, $bad)['liabilities'];
        $this->assertSame('failed', $failed['state'], 'a consented link whose first request failed');
        $this->assertSame(self::FAILED_SENTENCE, $failed['message']);
        $this->assertArrayHasKey('received_at', $failed);
        $this->assertNull($failed['received_at'], 'never');
        $this->assertNotSame(LiabilityStatus::WAITING_FIRST_MESSAGE, $failed['message']);

        $this->assertSame('current', $this->listedItem($user, $good)['liabilities']['state'], 'the other link\'s request succeeded');
    }
}
