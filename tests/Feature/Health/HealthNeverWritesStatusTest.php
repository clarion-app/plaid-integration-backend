<?php

namespace Tests\Feature\Health;

use ClarionApp\PlaidIntegration\Plaid\HealthCheckCatalog;
use ClarionApp\PlaidIntegration\Plaid\PlaidError;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\ChecksHealth;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\TestCase;

/**
 * Whatever Plaid says about a link's health, the check never decides the
 * link's fate: the sync state, the secret and the identity columns of the
 * link stay byte for byte as the download left them, and the user can still
 * refresh and remove the link afterwards.
 */
class HealthNeverWritesStatusTest extends TestCase
{
    use ChecksHealth;

    private const T0 = '2026-12-05 09:00:00';

    /** @return array<string, array{0: string, 1: bool}> outcome => whether it is a failed call */
    public static function outcomes(): array
    {
        return [
            'item.error ITEM_LOGIN_REQUIRED in a 200 body' => ['item_error_in_body', false],
            'INVALID_ACCESS_TOKEN'                          => ['invalid_access_token', true],
            'ITEM_NOT_FOUND'                                => ['item_not_found', true],
            'a transport timeout'                           => ['timeout', true],
        ];
    }

    private function outcome(string $name): array|\Throwable
    {
        return match ($name) {
            'item_error_in_body'    => PlaidResponses::itemGet('2027-03-01T00:00:00Z', '2026-12-05T08:00:00Z', null, 'ins_gone', ['item' => ['error' => [
                'error_type' => 'ITEM_ERROR', 'error_code' => 'ITEM_LOGIN_REQUIRED', 'error_message' => 'the login details of this item have changed',
            ]]]),
            'invalid_access_token'  => PlaidResponses::error('INVALID_INPUT', 'INVALID_ACCESS_TOKEN', null, 400),
            'item_not_found'        => PlaidResponses::error('ITEM_ERROR', 'ITEM_NOT_FOUND', null, 400),
            'timeout'               => new ConnectException('cURL error 28: timed out', new Request('POST', 'https://sandbox.plaid.com/item/get')),
        };
    }

    #[DataProvider('outcomes')]
    #[Test]
    public function no_outcome_changes_status_secret_or_identity_and_failures_keep_the_earlier_values(string $outcome, bool $fails): void
    {
        $this->travelTo(Carbon::parse(self::T0));
        $owner = $this->makeUser();
        $this->sentinelCredentials($owner);
        $plaid = $this->scriptPlaidRoutes();
        $this->scriptHealth($plaid, fn () => PlaidResponses::itemGet('2027-03-01T00:00:00Z', '2026-12-05T08:00:00Z', '2026-12-04T08:00:00Z', 'ins_gone'));
        $id = $this->linkPollable($owner, $plaid, 'gone', 'ins_gone');

        // One healthy check first, so there are earlier values to keep.
        $this->assertSame(0, $this->runHealthCheck());
        $checked = $this->rowOf('plaid_items', 'id', $id);
        $this->assertSame('2026-12-05T08:00:00Z', Carbon::parse($checked['bank_last_success_at'], 'UTC')->toIso8601ZuluString(), 'premise: values were stored');

        $stateBefore = $this->rowOf('plaid_item_sync_states', 'plaid_item_id', $id);
        $secretBefore = $this->rowOf('plaid_item_secrets', 'plaid_item_id', $id);
        $identity = fn () => array_intersect_key($this->rowOf('plaid_items', 'id', $id), array_flip(['disconnected_at', 'key_fingerprint', 'institution_name']));
        $identityBefore = $identity();

        $this->scriptHealth($plaid, fn () => $this->outcome($outcome));
        $this->travelTo(Carbon::parse(self::T0)->addHours(12)->addMinute());
        $this->assertSame(0, $this->runHealthCheck());
        $this->assertSame(2, $this->itemCallCount('gone'), 'premise: the second check made its call');

        $this->assertSame($stateBefore, $this->rowOf('plaid_item_sync_states', 'plaid_item_id', $id), 'the sync state is byte-identical');
        $this->assertSame($secretBefore, $this->rowOf('plaid_item_secrets', 'plaid_item_id', $id), 'the secret is byte-identical');
        $this->assertSame($identityBefore, $identity(), 'disconnected_at, key_fingerprint and institution_name are unchanged');

        $after = $this->rowOf('plaid_items', 'id', $id);
        if ($fails) {
            $expectedSentence = HealthCheckCatalog::message($outcome === 'timeout' ? new PlaidError(errorCode: 'network') : new PlaidError(httpStatus: 400, errorCode: strtoupper($outcome)));
            $this->assertSame($expectedSentence, $after['health_problem'], 'the failure is one catalogue sentence');
            $this->assertNotSame('', $after['health_problem']);
            $unchanged = fn (array $row) => array_diff_key($row, array_flip(['health_problem', 'updated_at']));
            $this->assertSame($unchanged($checked), $unchanged($after), 'the earlier health values are kept; only health_problem changes');
        } else {
            $this->assertNull($after['health_problem'], 'an item error in a 200 answer is not a failed check');
            $this->assertSame('2026-12-05 09:00:00', Carbon::parse($checked['health_checked_at'])->toDateTimeString());
            $this->assertNotSame($checked['health_checked_at'], $after['health_checked_at'], 'a successful check is stamped');
        }

        // The link still works for the user.
        $this->actingAs($owner, 'api')->postJson($this->api('/items/'.$id.'/refresh'))->assertStatus(202);
        $plaid->route('/item/remove', PlaidResponses::itemRemove());
        $this->actingAs($owner, 'api')->deleteJson($this->api('/items/'.$id.'?keep_data=false'))->assertStatus(202);
        $this->assertSame('removing', DB::table('plaid_item_sync_states')->where('plaid_item_id', $id)->value('status'));
    }
}
