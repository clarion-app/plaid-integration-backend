<?php

namespace Tests\Feature\Recurring;

use ClarionApp\Backend\Models\User;
use ClarionApp\PlaidIntegration\Events\PlaidRecurringStreamsChanged;
use ClarionApp\PlaidIntegration\Models\PlaidRecurringStream;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksRecurring;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\ScriptedPlaidTransport;
use Tests\TestCase;

/**
 * Another user's streams are invisible (spec 143 G15, FR-022, SC-007; QS §9):
 * a 404 that says the same thing for another user's stream, a removed one and
 * an unknown id; empty answers for another user's filters; announcements on
 * the owner's private channel only. The streams are written by the real
 * `plaid:check-recurring`; every read is a route.
 */
class RecurringPrivacyTest extends TestCase
{
    use ChecksRecurring;

    private User $owner;
    private User $other;
    private ScriptedPlaidTransport $plaid;

    /** @var array<string, string> */
    private array $items = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-05 09:00:00'));
        $this->owner = $this->makeUser();
        $this->other = $this->makeUser();
        $this->sentinelCredentials($this->owner);
        $this->sentinelCredentials($this->other);
        $this->plaid = $this->scriptPlaidRoutes();
        $this->items['owner'] = $this->linkForRecurring($this->owner, $this->plaid, 'owner');
        $this->items['other'] = $this->linkForRecurring($this->other, $this->plaid, 'other');

        $answers = [
            $this->accessTokenFor('owner') => [[PlaidResponses::stream(['stream_id' => 'PV-OWNER-IN', 'account_id' => 'acc-owner', 'description' => 'OWNER SALARY'])],
                [PlaidResponses::stream(['stream_id' => 'PV-OWNER-OUT', 'account_id' => 'acc-owner', 'description' => 'OWNER PRIVATE BILL'])]],
            $this->accessTokenFor('other') => [[], [PlaidResponses::stream(['stream_id' => 'PV-OTHER-OUT', 'account_id' => 'acc-other', 'description' => 'OTHER BILL'])]],
        ];
        $this->answerStreamsWith($this->plaid, function (array $body) use ($answers) {
            [$inflow, $outflow] = $answers[(string) ($body['access_token'] ?? '')];

            return PlaidResponses::recurringGet($inflow, $outflow);
        });
    }

    private function check(): void
    {
        $this->runRecurringCheck();
        $this->assertSame(3, DB::table('plaid_recurring_streams')->count(), 'premise: the streams are stored');
    }

    private function accountUuid(string $plaidAccountId): string
    {
        return (string) DB::table('plaid_accounts')->where('plaid_account_id', $plaidAccountId)->value('id');
    }

    #[Test]
    public function another_users_stream_a_removed_stream_and_an_unknown_id_all_answer_404_with_the_same_body(): void
    {
        $this->check();
        $foreign = $this->streamUuid($this->other, 'PV-OTHER-OUT');
        $removed = $this->streamUuid($this->owner, 'PV-OWNER-OUT');
        $this->recurringDetail($this->owner, $removed)->assertOk();
        PlaidRecurringStream::findOrFail($removed)->delete(); // link removed with its data: each stream soft-deleted through the model

        $responses = [
            'another user\'s'   => $this->recurringDetail($this->owner, $foreign),
            'a removed stream'  => $this->recurringDetail($this->owner, $removed),
            'an unknown uuid'   => $this->recurringDetail($this->owner, (string) Str::uuid()),
        ];

        foreach ($responses as $what => $response) {
            $this->assertSame(404, $response->getStatusCode(), "$what: 404, never 403");
            $this->assertSame(['message' => 'Not found.'], $response->json(), "$what: one body for all");
        }
        $this->assertSame(1, count(array_unique(array_map(fn ($r) => $r->getContent(), $responses))), 'byte-identical bodies');
        $this->recurringDetail($this->other, $foreign)->assertOk();
    }

    #[Test]
    public function a_stream_id_that_is_not_a_uuid_is_a_404_from_the_route(): void
    {
        $this->check();

        foreach (['not-a-uuid', 'PV-OWNER-OUT', '123', 'null'] as $id) {
            $statements = $this->statementsDuring(fn () => $this->recurringDetail($this->owner, $id)->assertStatus(404));
            $this->assertSame(0, $this->readsOf($statements, 'plaid_recurring_streams'), "'{$id}' never reaches the streams table: the route refuses it");
        }
    }

    #[Test]
    public function another_users_item_or_account_filter_answers_empty_data_and_empty_links(): void
    {
        $this->check();

        $byItem = $this->recurringList($this->owner, ['item_id' => $this->items['other']])->assertOk();
        $this->assertSame([[], []], [$byItem->json('data'), $byItem->json('links')], 'a link that is not the owner\'s');

        $byAccount = $this->recurringList($this->owner, ['account_id' => $this->accountUuid('acc-other')])->assertOk();
        $this->assertSame([[], []], [$byAccount->json('data'), $byAccount->json('links')], 'an account that is not the owner\'s');

        $own = $this->recurringList($this->owner, ['item_id' => $this->items['owner']])->assertOk();
        $this->assertCount(2, $own->json('data'), 'premise: the same filter with their own link finds streams');
        $this->assertSame([$this->items['owner']], array_column($own->json('links'), 'item_id'));
    }

    #[Test]
    public function another_users_list_never_carries_the_owners_links_or_streams(): void
    {
        $this->check();

        $response = $this->recurringList($this->other)->assertOk();

        $this->assertSame([$this->streamUuid($this->other, 'PV-OTHER-OUT')], array_column($response->json('data'), 'id'));
        $this->assertSame([$this->items['other']], array_column($response->json('links'), 'item_id'));
        foreach ([$this->items['owner'], $this->streamUuid($this->owner, 'PV-OWNER-OUT'), $this->streamUuid($this->owner, 'PV-OWNER-IN'), 'OWNER PRIVATE BILL', 'OWNER SALARY', 'Fixture Bank owner'] as $word) {
            $this->assertStringNotContainsString($word, $response->getContent(), "the other user's answer never carries {$word}");
        }

        $this->actingAs($this->makeUser(), 'api')->getJson($this->api('/recurring'))->assertOk()->assertExactJson(['data' => [], 'links' => []]);
    }

    #[Test]
    public function the_announcement_of_a_check_goes_only_to_the_private_channel_of_the_links_owner(): void
    {
        $recorder = $this->recordBroadcasts();

        $this->check();

        $events = array_values(array_filter($recorder->broadcasts, fn (array $b) => $b['event'] === PlaidRecurringStreamsChanged::class));
        $this->assertCount(2, $events, 'one announcement per link');
        $byItem = [];
        foreach ($events as $event) {
            $byItem[$event['payload']['item_id']] = $event['channels'];
        }
        $this->assertSame(['private-User.'.$this->owner->id], $byItem[$this->items['owner']]);
        $this->assertSame(['private-User.'.$this->other->id], $byItem[$this->items['other']]);
    }
}
