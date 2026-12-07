<?php

namespace ClarionApp\PlaidIntegration\Sync;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use ClarionApp\PlaidIntegration\Support\BoundedText;
use Throwable;

/**
 * Total parsers for Plaid's /item/get and /institutions/get_by_id answers.
 * Each takes the decoded response body, never throws, and returns an array
 * keyed by the column each value is written to.
 *
 * The key's presence is the signal. A key that is absent means keep the
 * stored value (the value was missing, malformed or out of range). A key that
 * is present means write that value. Only `consent_expires_at` may be present
 * with null: Plaid reporting no consent expiry clears the stored date.
 *
 * Free text (item errors, incident titles, the item's institution name) is
 * never returned.
 */
final class HealthValues
{
    private const MIN_YEAR = 2000;
    private const MAX_YEAR = 2099;

    /** Worst last: a higher rank wins when the two product statuses are folded. */
    private const HEALTH_RANK = ['healthy' => 0, 'degraded' => 1, 'down' => 2];

    /** @return array<string, mixed> */
    public static function fromItemGet(array $response): array
    {
        try {
            return self::parseItemGet($response);
        } catch (Throwable) {
            return [];
        }
    }

    /** @return array<string, mixed> */
    public static function fromInstitution(array $response): array
    {
        try {
            return self::parseInstitution($response);
        } catch (Throwable) {
            return [];
        }
    }

    private static function parseItemGet(array $response): array
    {
        $out = [];
        $item = self::section($response, 'item');

        if (array_key_exists('consent_expiration_time', $item)) {
            if ($item['consent_expiration_time'] === null) {
                $out['consent_expires_at'] = null;
            } elseif (($instant = self::instant($item['consent_expiration_time'])) !== null) {
                $out['consent_expires_at'] = $instant;
            }
        }

        $transactions = self::section(self::section($response, 'status'), 'transactions');
        foreach (['last_successful_update' => 'bank_last_success_at', 'last_failed_update' => 'bank_last_failure_at'] as $key => $column) {
            if (($instant = self::instant($transactions[$key] ?? null)) !== null) {
                $out[$column] = $instant;
            }
        }

        $institutionId = $item['institution_id'] ?? null;
        if (is_string($institutionId) && preg_match('/\A[A-Za-z0-9_\-]{1,64}\z/', $institutionId) === 1) {
            $out['institution_id'] = $institutionId;
        }

        if (($consented = ConsentedProducts::parse($response)) !== null) {
            $out['consented_products'] = $consented;
        }

        return $out;
    }

    private static function parseInstitution(array $response): array
    {
        $out = [];
        $institution = self::section($response, 'institution');

        $name = $institution['name'] ?? null;
        if (is_string($name)) {
            $name = BoundedText::cut(trim($name), 255);
            if ($name !== null && trim($name) !== '') {
                $out['name'] = $name;
            }
        }

        $url = $institution['url'] ?? null;
        if (is_string($url) && self::isUsableUrl($url)) {
            $out['website'] = $url;
        }

        if (is_bool($institution['oauth'] ?? null)) {
            $out['oauth'] = $institution['oauth'];
        }

        $products = $institution['products'] ?? null;
        if (is_array($products) && array_is_list($products)) {
            $out['supports_liabilities'] = in_array('liabilities', $products, true);
            $out['supports_investments'] = in_array('investments', $products, true);
            $out['supports_statements'] = in_array('statements', $products, true);
        }

        $status = self::section($institution, 'status');
        $worst = null;
        foreach (['transactions_updates', 'item_logins'] as $product) {
            $value = self::section($status, $product)['status'] ?? null;
            if (!is_string($value)) {
                continue;
            }
            $value = strtolower($value);
            if (isset(self::HEALTH_RANK[$value]) && ($worst === null || self::HEALTH_RANK[$value] > self::HEALTH_RANK[$worst])) {
                $worst = $value;
            }
        }
        if ($worst !== null) {
            $out['health'] = $worst;
        }

        return $out;
    }

    /** The named child when it is an array, otherwise an empty one. */
    private static function section(array $parent, string $key): array
    {
        $value = $parent[$key] ?? null;

        return is_array($value) ? $value : [];
    }

    /** An ISO 8601 string within the accepted years, as a UTC instant; otherwise null. */
    private static function instant(mixed $value): ?CarbonInterface
    {
        if (!is_string($value) || $value === '' || !mb_check_encoding($value, 'UTF-8')) {
            return null;
        }

        if (preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,9})?(Z|[+-]\d{2}:\d{2})\z/', $value) !== 1) {
            return null;
        }

        try {
            $parsed = CarbonImmutable::parse($value);
            // A rolled-over date such as February 30 does not round-trip.
            if (substr($value, 0, 10) !== $parsed->format('Y-m-d')) {
                return null;
            }
            $utc = $parsed->utc();
        } catch (Throwable) {
            return null;
        }

        $year = (int) $utc->format('Y');

        return $year >= self::MIN_YEAR && $year <= self::MAX_YEAR ? $utc : null;
    }

    /** Absolute http or https with a host, at most 512 characters. */
    private static function isUsableUrl(string $url): bool
    {
        if ($url === '' || strlen($url) > 512 || !mb_check_encoding($url, 'UTF-8')) {
            return false;
        }

        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host']) || $parts['host'] === '') {
            return false;
        }

        return in_array(strtolower($parts['scheme']), ['http', 'https'], true);
    }
}
