<?php

namespace Tests\Feature\Concerns;

use ClarionApp\Backend\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\Fixtures\PlaidResponses;

/**
 * Helpers for the tests of a new link's token with three optional products:
 * the answers the local stand-in gives to `/link/token/create` (every failure
 * through the real Guzzle client), the calls it saw, and the refusals the
 * ladder remembered.
 *
 * The using class has `$owner`, `$server` (a PlaidStandInServer) and a
 * `T0` constant, the frozen time the test starts at.
 */
trait AsksForNewLinkTokens
{
    protected const TOKEN_PATH = '/link/token/create';

    /** Each product's own setting for how long a refusal is remembered, told apart on purpose. */
    protected const HOURS = ['liabilities' => 24, 'investments' => 30, 'statements' => 36];

    protected function useHours(): void
    {
        config([
            'plaid-integration.liabilities_plan_unavailable_hours' => 24,
            'plaid-integration.investments_plan_unavailable_hours' => 30,
            'plaid-integration.statements_plan_unavailable_hours'  => 36,
        ]);
    }

    protected function switches(bool $liabilities, bool $investments, bool $statements): void
    {
        config([
            'plaid-integration.liabilities_on_new_links' => $liabilities,
            'plaid-integration.investments_on_new_links' => $investments,
            'plaid-integration.statements_on_new_links'  => $statements,
        ]);
    }

    /** The answers to the next token requests, followed by spare accepted ones so an extra call is counted, not starved. */
    protected function tokenAnswers(array ...$behaviours): void
    {
        $this->server->scriptFor(self::TOKEN_PATH, ...$behaviours, ...[$this->okToken('link-sandbox-spare-1'), $this->okToken('link-sandbox-spare-2')]);
    }

    protected function okToken(string $token = 'link-sandbox-ok-1'): array
    {
        return ['mode' => 'ok_json', 'body' => PlaidResponses::linkTokenCreate($token)['body']];
    }

    protected function refusal(string $type, string $code, int $status = 400): array
    {
        return ['mode' => 'plaid_error', 'status' => $status, 'error_type' => $type, 'error_code' => $code];
    }

    protected function planRefusal(): array
    {
        return $this->refusal('INVALID_INPUT', 'INVALID_PRODUCT');
    }

    protected function notSupported(): array
    {
        return $this->refusal('ITEM_ERROR', 'PRODUCTS_NOT_SUPPORTED');
    }

    protected function click(?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->owner, 'api')->postJson($this->api('/link-token'), []);
    }

    /** @return list<array> every /link/token/create the stand-in has seen, in order */
    protected function tokenCalls(): array
    {
        return array_values(array_filter($this->server->requests(), fn (array $r) => $r['path'] === self::TOKEN_PATH));
    }

    /** The statements range of a new link at $now: ends yesterday (UTC), starts 730 days earlier. */
    protected function statementsRangeAt(string $now): array
    {
        $end = Carbon::parse($now, 'UTC')->startOfDay()->subDay();

        return ['start_date' => $end->copy()->subDays(730)->format('Y-m-d'), 'end_date' => $end->format('Y-m-d')];
    }

    /**
     * What a call asked for: the optional products in order ([] for none),
     * the statements object exactly when statements is among them, and
     * transactions as the only required product.
     *
     * @param list<string> $optional
     */
    protected function assertAsked(array $call, array $optional, string $why = '', ?string $rangeAt = null): void
    {
        if ($optional === []) {
            $this->assertArrayNotHasKey('optional_products', $call['body'], $why);
        } else {
            $this->assertArrayHasKey('optional_products', $call['body'], $why.' optional products are sent');
            $this->assertSame($optional, $call['body']['optional_products'], $why);
        }
        if (in_array('statements', $optional, true)) {
            $this->assertArrayHasKey('statements', $call['body'], $why.' a call asking for statements carries its date object');
            $this->assertSame($this->statementsRangeAt($rangeAt ?? self::T0), $call['body']['statements'], $why.' the statements range');
        } else {
            $this->assertArrayNotHasKey('statements', $call['body'], $why.' a call without statements carries no date object');
        }
        $this->assertSame(['transactions'], $call['body']['products'], $why.' transactions stays the only required product');
        $this->assertArrayNotHasKey('required_if_supported_products', $call['body'], $why);
        $this->assertArrayNotHasKey('additional_consented_products', $call['body'], $why);
    }

    /** @return array<string, array<string, mixed>> the refusal rows of $user (every user's when null) by product token */
    protected function refusalsByProduct(?User $user = null): array
    {
        $query = DB::table('plaid_product_refusals')->orderBy('product');
        if ($user !== null) {
            $query->where('user_id', (string) $user->id);
        }
        $byProduct = [];
        foreach ($query->get() as $row) {
            $byProduct[$row->product] = (array) $row;
        }

        return $byProduct;
    }

    /** @return list<string> */
    protected function refusalKeys(?User $user = null): array
    {
        $keys = array_keys($this->refusalsByProduct($user));
        sort($keys);

        return $keys;
    }

    /** The timestamp a refusal of $product made at T0 is remembered until: now + the product's hours + 1 s. */
    protected function afterHoursOf(string $product): int
    {
        $base = explode(':', $product)[0];

        return Carbon::parse(self::T0)->addHours(self::HOURS[$base])->addSecond()->getTimestamp();
    }

    protected function retryAtOf(array $row): int
    {
        return Carbon::parse($row['retry_at'])->getTimestamp();
    }
}
