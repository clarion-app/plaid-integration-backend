<?php

namespace Tests\Feature\Concerns;

use ClarionApp\Backend\Models\User;
use Illuminate\Support\Carbon;
use Tests\Support\Fixtures\PlaidResponses;
use Tests\Support\PlaidStandInServer;

/**
 * Drives every request this package sends to Plaid that carries a country or a
 * language (the six token calls of a new link, the repair, accounts and consent
 * tokens, and the institution lookup) with the default settings, and returns
 * the bodies Plaid received, scenario by scenario, in call order and with the
 * keys in the order they were sent.
 *
 * Links are made the way a user makes them (POST /items and the queued first
 * download, Plaid scripted at the HTTP transport); every token and institution
 * call goes to the local stand-in through the real Guzzle client, and what is
 * recorded is what the stand-in logged. Values that differ per run (the user,
 * the keys, the access token) are replaced by fixed placeholders and nothing
 * else is changed.
 *
 * For a Tests\TestCase. It brings LinksInstitutions along.
 */
trait RecordsCountryBodies
{
    use LinksInstitutions;

    private const COUNTRY_TOKEN_PATH = '/link/token/create';
    private const COUNTRY_INSTITUTION_PATH = '/institutions/get_by_id';
    private const COUNTRY_NOW = '2026-12-07 12:00:00';

    private ?PlaidStandInServer $countryServer = null;
    private ?\Tests\Support\ScriptedPlaidTransport $countryPlaid = null;

    /**
     * @return array<string, list<array<string, mixed>>> scenario name => the bodies Plaid received, in call order
     */
    protected function recordDefaultBodies(): array
    {
        $this->countryServer = $this->startPlaidStandIn();
        $recorded = [];

        try {
            foreach ($this->countryScenarios() as $name => [$path, $run]) {
                $this->travelTo(Carbon::parse(self::COUNTRY_NOW, 'UTC'));
                $before = count($this->countryServer->requests());

                $run();

                $calls = array_values(array_filter(
                    array_slice($this->countryServer->requests(), $before),
                    fn (array $request) => $request['path'] === $path
                ));
                $this->assertNotEmpty($calls, "scenario {$name}: the stand-in saw no {$path} call");
                $recorded[$name] = array_map(fn (array $call) => $this->placeholdersIn($call['body']), $calls);
            }
        } finally {
            Carbon::setTestNow();
            \Carbon\CarbonImmutable::setTestNow();
        }

        return $recorded;
    }

    /** @return array<string, array{0: string, 1: callable}> */
    private function countryScenarios(): array
    {
        $tokenAnswers = fn (string $letters, array $switches = [true, true, true]) => function () use ($letters, $switches) {
            $this->countrySwitches(...$switches);
            $this->countryTokenScript($letters);
            $this->countryClick($this->countryUser());
        };

        // The institution check runs first: it looks at every user's links, so it must meet only its own.
        return [
            'institution_check' => [self::COUNTRY_INSTITUTION_PATH, function () {
                $user = $this->countryUser();
                $this->countryLink($user, 'institution');
                $this->countryServer->scriptFor(self::COUNTRY_INSTITUTION_PATH, ['mode' => 'ok_json', 'body' => PlaidResponses::institution()['body']]);
                $this->countryServer->bind($this->app);
                $this->assertSame(0, $this->runHealthCheck());
            }],
            'new_link_switches_off' => [self::COUNTRY_TOKEN_PATH, $tokenAnswers('O', [false, false, false])],
            'new_link_liabilities' => [self::COUNTRY_TOKEN_PATH, $tokenAnswers('O', [true, false, false])],
            'new_link_three_accepted' => [self::COUNTRY_TOKEN_PATH, $tokenAnswers('O')],
            // The ladder's paths, as NewLinkStatementsTest drives them (P: refused for the plan, O: accepted).
            'new_link_three_ladder_plan_head' => [self::COUNTRY_TOKEN_PATH, $tokenAnswers('PO')],
            'new_link_three_ladder_plan_head_pair_split' => [self::COUNTRY_TOKEN_PATH, $tokenAnswers('PPOO')],
            'new_link_three_ladder_plan_tail_alone' => [self::COUNTRY_TOKEN_PATH, $tokenAnswers('PPPPO')],
            'new_link_three_ladder_plan_none_accepted' => [self::COUNTRY_TOKEN_PATH, $tokenAnswers('PPPPP')],
            'new_link_institution_refusal' => [self::COUNTRY_TOKEN_PATH, $tokenAnswers('N')],
            'new_link_dropped' => [self::COUNTRY_TOKEN_PATH, $tokenAnswers('VO')],
            'repair' => [self::COUNTRY_TOKEN_PATH, function () {
                $user = $this->countryUser();
                $itemId = $this->countryLink($user, 'repair');
                $this->countryBreakTheLogin($itemId);
                $this->countryTokenScript('O');
                $this->countryClick($user, ['item_id' => $itemId, 'mode' => 'repair']);
            }],
            'accounts' => [self::COUNTRY_TOKEN_PATH, function () {
                $user = $this->countryUser();
                $itemId = $this->countryLink($user, 'accounts');
                $this->countryTokenScript('O');
                $this->countryClick($user, ['item_id' => $itemId, 'mode' => 'accounts']);
            }],
            'consent_liabilities' => [self::COUNTRY_TOKEN_PATH, $this->consentScenario('liabilities')],
            'consent_investments' => [self::COUNTRY_TOKEN_PATH, $this->consentScenario('investments')],
            'consent_statements' => [self::COUNTRY_TOKEN_PATH, $this->consentScenario('statements')],
        ];
    }

    private function consentScenario(string $product): callable
    {
        return function () use ($product) {
            $user = $this->countryUser();
            $itemId = $this->countryLink($user, 'consent-'.$product);
            $this->countryTokenScript('O');
            $this->countryClick($user, ['item_id' => $itemId, 'mode' => 'consent', 'product' => $product]);
        };
    }

    /** A user of its own with the sentinel keys, so no scenario sees another's remembered refusals or links. */
    private function countryUser(): User
    {
        $user = $this->makeUser();
        $this->sentinelCredentials($user);

        return $user;
    }

    private function countrySwitches(bool $liabilities, bool $investments, bool $statements): void
    {
        config([
            'plaid-integration.liabilities_on_new_links' => $liabilities,
            'plaid-integration.investments_on_new_links' => $investments,
            'plaid-integration.statements_on_new_links'  => $statements,
        ]);
    }

    /**
     * The stand-in's answers to the next token requests, one letter per call:
     * O accepted, P refused for the plan, N the institution lacks the product,
     * V refused with INVALID_REQUEST / INVALID_FIELD. A spare accepted answer
     * follows so an extra call is recorded, not starved.
     */
    private function countryTokenScript(string $letters): void
    {
        $ok = fn (string $token) => ['mode' => 'ok_json', 'body' => PlaidResponses::linkTokenCreate($token)['body']];
        $answers = [];
        foreach (str_split($letters) as $position => $letter) {
            $answers[] = match ($letter) {
                'O' => $ok('link-sandbox-country-'.($position + 1)),
                'P' => ['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'INVALID_INPUT', 'error_code' => 'INVALID_PRODUCT'],
                'N' => ['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'ITEM_ERROR', 'error_code' => 'PRODUCTS_NOT_SUPPORTED'],
                'V' => ['mode' => 'plaid_error', 'status' => 400, 'error_type' => 'INVALID_REQUEST', 'error_code' => 'INVALID_FIELD'],
            };
        }

        $this->countryServer->scriptFor(self::COUNTRY_TOKEN_PATH, ...$answers, ...[$ok('link-sandbox-country-spare-1'), $ok('link-sandbox-country-spare-2')]);
        $this->countryServer->bind($this->app);
    }

    private function countryClick(User $user, array $body = []): void
    {
        $response = $this->actingAs($user, 'api')->postJson($this->api('/link-token'), $body);
        $this->assertContains($response->getStatusCode(), [200, 409, 502], 'the token request was answered');
    }

    /** A link with a card, a brokerage account and a checking account: every product has accounts to offer. */
    private function countryLink(User $user, string $key): string
    {
        $plaid = $this->countryPlaid = $this->scriptPlaidRoutes();
        $kinds = [['card', 'credit', 'credit card'], ['brokerage', 'investment', 'brokerage'], ['checking', 'depository', 'checking']];
        $specs = [];
        $list = [];
        foreach ($kinds as $n => [$suffix, $type, $subtype]) {
            $id = 'acc-'.$key.'-'.$suffix;
            $mask = sprintf('%04d', 1000 + $n);
            $specs[] = ['id' => $id, 'mask' => $mask, 'type' => $type, 'subtype' => $subtype];
            $list[] = PlaidResponses::account($id, name: 'Fixture '.$suffix, mask: $mask, type: $type, subtype: $subtype);
        }

        $response = $this->postItem(
            $user,
            $plaid,
            $this->linkRequestBody('ins_fixture_1', 'First Platypus Bank', $specs, 'public-sandbox-'.$key),
            'item-'.$key,
            self::SENTINEL_ACCESS_TOKEN.'-'.$key,
        );
        $response->assertStatus(201);
        $itemId = (string) $response->json('data.id');

        $this->runQueuedSync($plaid, [
            PlaidResponses::syncPage(
                added: [PlaidResponses::transaction('tx-'.$key, $specs[0]['id'])],
                nextCursor: 'cursor-'.$key,
                updateStatus: 'HISTORICAL_UPDATE_COMPLETE',
            ),
        ], $list);

        $this->countryServer->bind($this->app);

        return $itemId;
    }

    /** The institution signs the user out: the next download gets ITEM_LOGIN_REQUIRED, so the link needs a repair. */
    private function countryBreakTheLogin(string $itemId): void
    {
        $this->countryPlaid->bind($this->app);
        $this->requestSync($itemId);
        $this->countryPlaid->route('/transactions/sync', PlaidResponses::error('ITEM_ERROR', 'ITEM_LOGIN_REQUIRED', 'Please sign in again.'));
        $this->workQueueOnce();
        $this->assertNoFailedJobs();
        $this->countryServer->bind($this->app);
    }

    /**
     * Replace the values that differ from run to run by fixed placeholders, at
     * their keys. Nothing else changes, and key order is kept.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function placeholdersIn(array $body): array
    {
        $replace = ['client_id' => '<client_id>', 'secret' => '<secret>', 'access_token' => '<access_token>'];
        foreach ($replace as $key => $placeholder) {
            if (array_key_exists($key, $body)) {
                $body[$key] = $placeholder;
            }
        }
        if (isset($body['user']) && is_array($body['user']) && array_key_exists('client_user_id', $body['user'])) {
            $body['user']['client_user_id'] = '<user>';
        }

        return $body;
    }
}
