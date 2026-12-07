<?php

namespace Tests\Feature\Statements;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\FailsStatements;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\StatementCases;
use Tests\TestCase;

/**
 * After a success and after each failure kind of the list, the refresh and the
 * download, and of both consent calls, nothing a key, a token or Plaid's own
 * text could be is anywhere an owner, a peer, a log or the bridge could read
 * it: not in `GET /items`, `GET /statements`, any broadcast payload, any
 * bridge payload (all streams, recorded), the log, the check row, the
 * download rows, memos, steps, refusals, the jobs and failed jobs, or a file
 * name on disk, and every stored text is a catalogue sentence or a short code
 * within its column (G13, FR-030, SC-007). Plaid's failures come from the real
 * Guzzle client against the stand-in; every error answer echoes the request's
 * secret and access token and carries 300 characters of display_message.
 */
class StatementSecretsTest extends TestCase
{
    use FailsStatements;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpFailLink();
    }

    /** One case of each distinct classification, on each of the three requests. */
    public static function kindsAndParts(): array
    {
        $names = [
            'plan INVALID_PRODUCT', 'consent ADDITIONAL_CONSENT_REQUIRED', 'institution PRODUCTS_NOT_SUPPORTED',
            'link ITEM_LOGIN_REQUIRED', 'link INVALID_ACCESS_TOKEN', 'keys INVALID_API_KEYS', 'not ready PRODUCT_NOT_READY',
            'INSTITUTION_NOT_RESPONDING', 'API 500 INTERNAL_SERVER_ERROR', 'rate limited', 'HTML 502', 'a stalled connection',
            'a refused port', 'a 200 answer of {}', 'an unknown code SOMETHING_NEW',
        ];
        $out = [];
        foreach ($names as $name) {
            foreach (['list', 'refresh', 'download'] as $part) {
                $out["{$name} ({$part})"] = [$name, $part];
            }
        }

        return $out;
    }

    /** Every sentence a check row, a download row or a memo may hold (the link's own sentence aside). */
    private function catalogue(): array
    {
        return array_merge(
            [StatementCases::PLAN, StatementCases::INSTITUTION, StatementCases::CONSENT, StatementCases::NOT_READY, StatementCases::TOO_LARGE, StatementCases::NOT_PDF],
            array_values(StatementCases::KEYS), array_values(StatementCases::RATE), array_values(StatementCases::INSTITUTION_DOWN),
            array_values(StatementCases::UNREACHABLE), array_values(StatementCases::PLAIN),
        );
    }

    private function assertStoredTextIsOurs(): void
    {
        $catalogue = $this->catalogue();
        $own = DB::table('plaid_item_sync_states')->pluck('last_error_message')->filter()->all();
        $ours = fn (?string $message) => $message === null || in_array($message, $catalogue, true) || in_array($message, $own, true);
        foreach (DB::table('plaid_statement_checks')->get() as $check) {
            $this->assertTrue($ours($check->message), 'the check row holds a catalogue sentence or the link\'s own, not '.$check->message);
        }
        foreach (DB::table('plaid_statement_downloads')->get() as $download) {
            $this->assertTrue($ours($download->message), 'a download row holds a catalogue sentence or the link\'s own, not '.$download->message);
        }
        foreach (DB::table('plaid_action_memos')->get() as $memo) {
            $this->assertContains($memo->message, $catalogue, 'a memo holds a catalogue sentence');
            $this->assertMatchesRegularExpression('/^[A-Za-z_]{1,64}$/', (string) $memo->last_error_code, 'the stored code is a short token');
        }
        foreach (DB::table('plaid_item_sync_states')->get() as $state) {
            if ($state->last_error_code !== null) {
                $this->assertMatchesRegularExpression('/^[A-Za-z_]{1,64}$/', $state->last_error_code, 'the stored code is a short token');
            }
        }
        foreach (DB::table('plaid_statement_downloads')->whereNotNull('file_name')->pluck('file_name') as $name) {
            $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}\.cps$/', $name, 'a stored file is named for an attempt, never for a statement, an account or a link');
        }
    }

    #[Test]
    public function after_a_success_no_key_token_or_plaid_text_is_anywhere(): void
    {
        $this->observe();

        $this->firstSuccessfulCheck();

        $this->assertNotEmpty($this->statementsScreenLink(), 'premise: the screen lists the link');
        $this->assertStringContainsString('SENTINEL-STATEMENT-INSTITUTION-NAME', (string) json_encode($this->server->requests()), 'premise: the answers carried the sentinel values');
        $this->assertNothingForbidden($this->statementSurfaces());
        $this->assertColumnsWithinBounds();
        $this->assertStoredTextIsOurs();
    }

    #[DataProvider('kindsAndParts')]
    #[Test]
    public function after_each_failure_kind_of_each_request_no_secret_or_plaid_text_is_anywhere(string $name, string $part): void
    {
        $case = StatementCases::table()[$name];
        $this->observe();
        if ($part === 'download') {
            $this->at(0);
            $this->runStatementCheck();
            $this->assertSame(1, $this->queuedDownloadJobs(), 'premise: a download is queued');
            $this->bindDownloadFailure($case);
            $this->workStatementQueueOnce();
            $path = self::STATEMENTS_DOWNLOAD_PATH;
        } else {
            $this->firstSuccessfulCheck();
            $this->travelTo($this->t0->copy()->addSeconds(self::DAY_SECONDS));
            $part === 'list' ? $this->bindListFailure($case) : $this->bindRefreshFailure($case);
            $this->runStatementCheck();
            $path = $part === 'list' ? self::STATEMENTS_LIST_PATH : self::STATEMENTS_REFRESH_PATH;
            $this->assertSame($part === 'refresh' && $case['behaviour'] !== null ? 1 : 0, $part === 'refresh' ? $this->refreshesAsked() : 0, 'premise: the refresh was asked only where it was asked');
        }

        $this->assertStandInAnswerCarriedTheText($case, $path);
        $this->assertNotEmpty($this->checkRowOf($this->itemId)['requested_at'], 'premise: the failing request was claimed');
        $this->assertNothingForbidden($this->statementSurfaces());
        $this->assertColumnsWithinBounds();
        $this->assertStoredTextIsOurs();
        $this->assertNoFailedJobs();
    }

    public static function consentCalls(): array
    {
        return [
            'a plan refusal of the start'         => ['start', ['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'INVALID_INPUT', 'error_code' => 'INVALID_PRODUCT']],
            'an institution refusal of the start' => ['start', ['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'ITEM_ERROR', 'error_code' => 'PRODUCTS_NOT_SUPPORTED']],
            'a 500 on the start'                  => ['start', ['mode' => 'plaid_error', 'status' => 500, 'error_type' => 'API_ERROR', 'error_code' => 'INTERNAL_SERVER_ERROR']],
            'an html 502 on the start'            => ['start', ['mode' => 'html_502']],
            'a login error on the confirmation'   => ['confirm', ['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'ITEM_ERROR', 'error_code' => 'ITEM_LOGIN_REQUIRED']],
            'a 500 on the confirmation'           => ['confirm', ['mode' => 'plaid_error', 'status' => 500, 'error_type' => 'API_ERROR', 'error_code' => 'INTERNAL_SERVER_ERROR']],
            'an html 502 on the confirmation'     => ['confirm', ['mode' => 'html_502']],
        ];
    }

    #[DataProvider('consentCalls')]
    #[Test]
    public function after_each_failure_of_the_consent_start_and_confirmation_no_secret_or_plaid_text_is_anywhere(string $call, array $behaviour): void
    {
        $this->observe();
        $this->firstSuccessfulCheck();
        DB::table('plaid_items')->where('id', $this->itemId)->update(['consented_products' => 'transactions']);
        $behaviour['display_message'] = StatementCases::display();
        $token = ['mode' => 'ok_json', 'body' => PlaidResponses::linkTokenCreate('link-sandbox-secrets-1')['body']];
        $this->server->scriptFor('/link/token/create', $call === 'start' ? $behaviour : $token);
        $this->server->scriptFor('/item/get', $behaviour);
        $this->server->bind($this->app, 2.0);

        $start = $this->actingAs($this->owner, 'api')->postJson($this->api('/link-token'), ['item_id' => $this->itemId, 'mode' => 'consent', 'product' => 'statements']);
        $answers = [$start->getContent()];
        if ($call === 'confirm') {
            $start->assertOk();
            $this->travel((int) config('plaid-integration.consent_confirm_busy_seconds', 30) + 1)->seconds();
            $finish = $this->actingAs($this->owner, 'api')->postJson($this->api('/items/'.$this->itemId.'/repaired'), ['mode' => 'consent', 'product' => 'statements']);
            $finish->assertOk();
            $this->assertSame('unconfirmed', $finish->json('consent.outcome'));
            $answers[] = $finish->getContent();
        } else {
            $this->assertContains($start->getStatusCode(), [409, 502], 'premise: the start failed');
        }

        $this->assertNotEmpty($this->standInRequestsFor($call === 'start' ? '/link/token/create' : '/item/get'), 'premise: the failing request reached the stand-in');
        $this->assertNothingForbidden($this->statementSurfaces(['the answers' => implode("\n", $answers)]));
        $this->assertColumnsWithinBounds();
        $this->assertStoredTextIsOurs();
    }
}
