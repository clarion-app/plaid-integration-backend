<?php

namespace Tests\Support;

/**
 * What each Plaid failure answer must show for each on-demand action (spec 142
 * research R8): the cases the failure-path, secrets and length tests drive
 * through the real client against the stand-in, and the exact fixed sentence of
 * each. The sentences are written out here, not read from OnDemandCatalog, so a
 * changed sentence turns a test red.
 */
final class OnDemandCases
{
    public const WORDS = ['fetch' => 'fetch from the bank', 'reading' => 'real-time balance reading'];

    public const PLAN = [
        'fetch'   => 'Your Plaid account does not include fetching from the bank on demand. Ask Plaid to enable Transactions Refresh, or wait for the automatic download.',
        'reading' => 'Your Plaid account does not include real-time balance. Ask Plaid to enable it, or use the cached balance.',
    ];

    public const INSTITUTION = [
        'fetch'   => 'This institution does not support fetching from the bank on demand. Clarion will keep downloading it automatically.',
        'reading' => 'This institution does not support real-time balance. The cached balance is shown.',
    ];

    public const ACCOUNT_MISSING = 'This account is no longer shared by the link, so its balance could not be read.';


    /**
     * kind: unavailable | link | keys | temporary | account_missing
     * sentence: plan | institution | keys | rate | institution_down | unreachable | plain | account_missing | link
     * code: the error code the real client reduces the answer to (the stored last_error_code)
     *
     * @return array<string, array>
     */
    public static function table(): array
    {
        $plaid = fn (string $type, string $code, int $status = 400) => ['mode' => 'plaid_error', 'status' => $status, 'error_type' => $type, 'error_code' => $code];

        return [
            'plan INVALID_PRODUCT'          => ['behaviour' => $plaid('INVALID_INPUT', 'INVALID_PRODUCT'), 'kind' => 'unavailable', 'sentence' => 'plan', 'code' => 'INVALID_PRODUCT', 'memo' => 'plan'],
            'plan PRODUCT_NOT_ENABLED'      => ['behaviour' => $plaid('ITEM_ERROR', 'PRODUCT_NOT_ENABLED'), 'kind' => 'unavailable', 'sentence' => 'plan', 'code' => 'PRODUCT_NOT_ENABLED', 'memo' => 'plan'],
            'institution PRODUCTS_NOT_SUPPORTED' => ['behaviour' => $plaid('ITEM_ERROR', 'PRODUCTS_NOT_SUPPORTED'), 'kind' => 'unavailable', 'sentence' => 'institution', 'code' => 'PRODUCTS_NOT_SUPPORTED', 'memo' => 'institution'],
            'link ITEM_LOGIN_REQUIRED'      => ['behaviour' => $plaid('ITEM_ERROR', 'ITEM_LOGIN_REQUIRED'), 'kind' => 'link', 'sentence' => 'link', 'code' => 'ITEM_LOGIN_REQUIRED'],
            'link INVALID_ACCESS_TOKEN'     => ['behaviour' => $plaid('INVALID_INPUT', 'INVALID_ACCESS_TOKEN'), 'kind' => 'link', 'sentence' => 'link', 'code' => 'INVALID_ACCESS_TOKEN'],
            'keys INVALID_API_KEYS'         => ['behaviour' => $plaid('INVALID_INPUT', 'INVALID_API_KEYS', 401), 'kind' => 'keys', 'sentence' => 'keys', 'code' => 'INVALID_API_KEYS'],
            'keys UNAUTHORIZED_ENVIRONMENT' => ['behaviour' => $plaid('INVALID_INPUT', 'UNAUTHORIZED_ENVIRONMENT', 400), 'kind' => 'keys', 'sentence' => 'keys', 'code' => 'UNAUTHORIZED_ENVIRONMENT'],
            'INSTITUTION_NOT_RESPONDING'    => ['behaviour' => $plaid('INSTITUTION_ERROR', 'INSTITUTION_NOT_RESPONDING'), 'kind' => 'temporary', 'sentence' => 'institution_down', 'code' => 'INSTITUTION_NOT_RESPONDING'],
            'rate limited BALANCE_LIMIT'    => ['behaviour' => ['mode' => 'rate_limited', 'error_code' => 'BALANCE_LIMIT'], 'kind' => 'temporary', 'sentence' => 'rate', 'code' => 'BALANCE_LIMIT'],
            'HTML 502'                      => ['behaviour' => ['mode' => 'html_502'], 'kind' => 'temporary', 'sentence' => 'unreachable', 'code' => 'server'],
            'a stalled connection'          => ['behaviour' => ['mode' => 'sleep_past_timeout', 'seconds' => 3], 'timeout' => 0.5, 'kind' => 'temporary', 'sentence' => 'unreachable', 'code' => 'network'],
            'a refused port'                => ['behaviour' => null, 'kind' => 'temporary', 'sentence' => 'unreachable', 'code' => 'network'],
            'INVALID_FIELD'                 => ['behaviour' => $plaid('INVALID_REQUEST', 'INVALID_FIELD'), 'kind' => 'temporary', 'sentence' => 'plain', 'code' => 'INVALID_FIELD'],
            'INVALID_ACCOUNT_ID'            => ['behaviour' => $plaid('INVALID_INPUT', 'INVALID_ACCOUNT_ID'), 'kind' => 'account_missing', 'sentence' => 'account_missing', 'code' => 'INVALID_ACCOUNT_ID'],
        ];
    }

    /**
     * @return array{outcome: string, message: ?string} the stored outcome and the exact sentence
     *         (null for a link error: the link's own sentence, compared with a download's)
     */
    public static function expected(string $action, array $case): array
    {
        $word = self::WORDS[$action];
        // The fetch has no account to miss: INVALID_ACCOUNT_ID is "anything else" (R8 row 8).
        $kind = ($case['kind'] === 'account_missing' && $action === 'fetch') ? 'temporary' : $case['kind'];
        $sentence = ($case['sentence'] === 'account_missing' && $action === 'fetch') ? 'plain' : $case['sentence'];

        $message = match ($sentence) {
            'plan'             => self::PLAN[$action],
            'institution'      => self::INSTITUTION[$action],
            'account_missing'  => self::ACCOUNT_MISSING,
            'keys'             => "Plaid did not accept your Plaid keys, so the {$word} did not complete. Check your keys in Plaid settings.",
            'rate'             => "Plaid asked Clarion to slow down, so the {$word} did not complete. You can try again later.",
            'institution_down' => "Your institution did not respond, so the {$word} did not complete. You can try again later.",
            'unreachable'      => "Clarion could not reach Plaid, so the {$word} did not complete. You can try again later.",
            'plain'            => "The {$word} did not complete. You can try again later.",
            'link'             => null,
        };

        $outcome = match ($kind) {
            'unavailable'     => 'unavailable',
            'link'            => 'link_error',
            'account_missing' => 'account_missing',
            default           => 'failed',
        };

        return ['outcome' => $outcome, 'message' => $message];
    }

}
