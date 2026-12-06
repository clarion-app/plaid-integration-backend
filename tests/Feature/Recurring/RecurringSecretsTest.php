<?php

namespace Tests\Feature\Recurring;

use ClarionApp\Backend\ApiManager;
use ClarionApp\PlaidIntegration\Events\PlaidItemStatusChanged;
use ClarionApp\PlaidIntegration\Events\PlaidRecurringStreamsChanged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\GeneratesApiDescription;
use Tests\Feature\Concerns\FailsRecurring;
use Tests\Support\RecurringCases;
use Tests\TestCase;

/**
 * Spec 143 T069 (G11, FR-019, SC-006): after a success and after each
 * failure kind, no sentinel secret, access token or client id, no echoed
 * `error_message` and none of the 300-character `display_message` is in
 * GET /recurring, GET /recurring/{id}, the assistant's recurring.list answer,
 * any broadcast payload, any bridge payload, any stored row or the log.
 *
 * The stand-in echoes the request's own secret and access token inside its
 * error text, so anything that kept Plaid's text would leak them.
 */
class RecurringSecretsTest extends TestCase
{
    use FailsRecurring, GeneratesApiDescription;

    private const DISPLAY = 'DISPLAY-MESSAGE-OF-PLAID-143 ';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpRecurringLink();
    }

    public static function everyCase(): array
    {
        return RecurringCases::names();
    }

    /** What the assistant reads: the operation's own path, as the real call validator allows it. */
    private function assistantAnswer(): string
    {
        $details = ApiManager::getOperationDetails('plaidIntegration.recurring.list');
        $this->assertNotEmpty((array) $details, 'the assistant has the operation');

        return (string) $this->actingAs($this->owner, 'api')->getJson('/api'.$details['path'])->assertOk()->getContent();
    }

    private function everySurface(): array
    {
        $surfaces = $this->recurringSurfaces(['assistant recurring.list' => $this->assistantAnswer()]);
        // The 300-character display message is Plaid's own text: none of it may appear.
        $this->assertNothingForbidden($surfaces);
        foreach ($surfaces as $where => $text) {
            $this->assertStringNotContainsString(trim(self::DISPLAY), $text, "{$where} carries Plaid's display_message");
        }

        return $surfaces;
    }

    #[Test]
    public function no_secret_reaches_an_answer_an_assistant_read_a_broadcast_a_row_the_bridge_or_the_log_after_a_success(): void
    {
        $this->observe();
        $this->standInSuccess();

        $this->runRecurringCheck();

        $surfaces = $this->everySurface();
        $this->assertNotSame('[]', $surfaces['table plaid_recurring_streams'], 'premise: streams are stored');
        $this->assertNotSame('[]', $surfaces['table plaid_recurring_checks'], 'premise: the check row exists');
        $this->assertStringContainsString('ACME PAYROLL', $surfaces['assistant recurring.list'], 'premise: the assistant read the streams');
        $this->assertNotSame([], $this->broadcastsOf(PlaidRecurringStreamsChanged::class), 'premise: an announcement was sent');
        $this->assertNotSame('', $surfaces['bridge'], 'premise: the streams were bridged to peers');
        $this->assertStringContainsString('plaid_recurring_streams', $surfaces['bridge']);
        $this->assertRecurringColumnsWithinBounds();
    }

    #[DataProvider('everyCase')]
    #[Test]
    public function no_secret_reaches_any_surface_after_each_failure_kind(string $name): void
    {
        $case = RecurringCases::table()[$name];
        $this->observe();
        $this->standInSuccess();
        $this->runRecurringCheck();
        $this->everySurface();
        $this->travelTo(Carbon::now()->addDay());

        // The same answer, with Plaid's own 300-character display message and the echoing error_message.
        if (($case['behaviour']['mode'] ?? '') === 'plaid_error') {
            $case['behaviour']['display_message'] = str_repeat(self::DISPLAY, 10);
        }
        $this->bindFailure($case);
        $this->runRecurringCheck();
        $this->assertStandInAnswerCarriedTheText($case);

        $surfaces = $this->everySurface();
        $this->assertSame($case['outcome'], $this->checkRow()->outcome, 'premise: the answer was recorded');
        $this->assertNotSame('', $surfaces['bridge'], 'premise: something was bridged');
        $this->assertNotSame([], $this->broadcastsOf(PlaidRecurringStreamsChanged::class), 'premise: the answer was announced');
        if ($case['kind'] === 'link') {
            $this->assertNotSame([], $this->broadcastsOf(PlaidItemStatusChanged::class, $this->itemId), 'premise: the link change was announced');
        }
        if ($case['memo'] !== null) {
            $this->assertNotSame('[]', $surfaces['table plaid_action_memos'], 'premise: the memo is a row to search');
        }
        $this->assertRecurringColumnsWithinBounds();
    }

    #[Test]
    public function an_exception_after_the_claim_logs_only_the_item_id_and_its_class_never_the_claim_the_token_or_the_secret(): void
    {
        $this->observe();
        // A failure that is not Plaid's: the transport throws, with the secrets in its own message.
        $this->plaid->route(self::STREAMS_PATH, new \RuntimeException('boom '.self::SENTINEL_ACCESS_TOKEN.' '.self::SENTINEL_SECRET.' '.self::SENTINEL_CLIENT_ID));

        $this->runRecurringCheck();

        $check = $this->checkRow();
        $this->assertSame(['idle', 'failed'], [$check->state, $check->outcome], 'premise: the claim was made and the failure recorded');
        $this->assertCount(1, $this->plaid->bodiesFor(self::STREAMS_PATH), 'premise: the request was made');
        $mine = array_values(array_filter($this->logged, fn (string $line) => str_contains($line, $this->itemId)));
        $this->assertNotSame([], $mine, 'the failure is logged with the item id');
        foreach ($mine as $line) {
            $this->assertMatchesRegularExpression('/recurring check of item '.preg_quote($this->itemId, '/').' failed: \w+/', $line);
        }
        $this->assertNothingForbidden($this->recurringSurfaces());
        $this->assertStringNotContainsString('RecurringClaim', implode("\n", $this->logged), 'the claim is never logged');
        $this->assertStringNotContainsString('boom', implode("\n", $this->logged), 'nor the exception\'s message');
        $this->assertStringNotContainsString('boom', (string) json_encode(DB::table('plaid_recurring_checks')->get()));
    }
}
