<?php

namespace ClarionApp\PlaidIntegration\Sync;

use ClarionApp\PlaidIntegration\Casts\PlainDecimalCast;
use ClarionApp\PlaidIntegration\Support\BoundedText;

/**
 * Maps the detail of one Plaid transaction entry to the detail columns of
 * plaid_transactions. Total: it never throws, and every value Plaid did not
 * supply (or supplied in an unusable shape) is null.
 */
final class TransactionDetail
{
    public const COLUMNS = [
        'payment_channel', 'merchant_website', 'merchant_entity_id', 'category_confidence',
        'transaction_datetime', 'authorized_datetime', 'check_number', 'account_owner',
        'original_description', 'logo_url', 'category_icon_url',
        'location_address', 'location_city', 'location_region', 'location_postal_code',
        'location_country', 'location_store_number', 'location_lat', 'location_lon',
        'payment_reference_number', 'payment_ppd_id', 'payment_payee', 'payment_payer',
        'payment_by_order_of', 'payment_method', 'payment_processor', 'payment_reason',
        'counterparties',
    ];

    private const CHANNELS = ['online' => 'online', 'in store' => 'in_store', 'other' => 'other'];

    private const CONFIDENCE = ['VERY_HIGH', 'HIGH', 'MEDIUM', 'LOW', 'UNKNOWN'];

    private const MAX_COUNTERPARTIES = 10;

    private const DATETIME_PATTERN = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})$/';

    /** @return array<string, string|null> every detail column, keyed by column name */
    public static function fromEntry(array $entry): array
    {
        try {
            return self::map($entry);
        } catch (\Throwable) {
            return array_fill_keys(self::COLUMNS, null);
        }
    }

    private static function map(array $entry): array
    {
        $location = self::object($entry['location'] ?? null);
        $meta = self::object($entry['payment_meta'] ?? null);
        $category = self::object($entry['personal_finance_category'] ?? null);
        [$lat, $lon] = self::coordinates($location['lat'] ?? null, $location['lon'] ?? null);

        return [
            'payment_channel'          => self::channel($entry['payment_channel'] ?? null),
            'merchant_website'         => self::text($entry['website'] ?? null, 255),
            'merchant_entity_id'       => self::identity($entry['merchant_entity_id'] ?? null),
            'category_confidence'      => self::enum($category['confidence_level'] ?? null, self::CONFIDENCE),
            'transaction_datetime'     => self::dateTime($entry['datetime'] ?? null),
            'authorized_datetime'      => self::dateTime($entry['authorized_datetime'] ?? null),
            'check_number'             => self::text($entry['check_number'] ?? null, 64),
            'account_owner'            => self::text($entry['account_owner'] ?? null, 255),
            'original_description'     => self::text($entry['original_description'] ?? null, 512),
            'logo_url'                 => self::url($entry['logo_url'] ?? null),
            'category_icon_url'        => self::url($entry['personal_finance_category_icon_url'] ?? null),
            'location_address'         => self::text($location['address'] ?? null, 255),
            'location_city'            => self::text($location['city'] ?? null, 128),
            'location_region'          => self::text($location['region'] ?? null, 128),
            'location_postal_code'     => self::text($location['postal_code'] ?? null, 32),
            'location_country'         => self::text($location['country'] ?? null, 32),
            'location_store_number'    => self::text($location['store_number'] ?? null, 64),
            'location_lat'             => $lat,
            'location_lon'             => $lon,
            'payment_reference_number' => self::text($meta['reference_number'] ?? null, 128),
            'payment_ppd_id'           => self::text($meta['ppd_id'] ?? null, 128),
            'payment_payee'            => self::text($meta['payee'] ?? null, 255),
            'payment_payer'            => self::text($meta['payer'] ?? null, 255),
            'payment_by_order_of'      => self::text($meta['by_order_of'] ?? null, 255),
            'payment_method'           => self::text($meta['payment_method'] ?? null, 64),
            'payment_processor'        => self::text($meta['payment_processor'] ?? null, 128),
            'payment_reason'           => self::text($meta['reason'] ?? null, 255),
            'counterparties'           => self::encodeCounterparties($entry['counterparties'] ?? null),
        ];
    }

    /** An associative array, or [] for anything else (a list, a scalar, null). */
    private static function object(mixed $value): array
    {
        return is_array($value) && !array_is_list($value) ? $value : [];
    }

    private static function text(mixed $value, int $max): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        return BoundedText::cut($value, $max);
    }

    /** A stable identity: over-long means null, because a cut identity is a different one. */
    private static function identity(mixed $value, int $max = 64): ?string
    {
        if (!is_string($value) || trim($value) === '' || mb_strlen($value, 'UTF-8') > $max) {
            return null;
        }

        return BoundedText::cut($value, $max);
    }

    private static function url(mixed $value): ?string
    {
        if (!is_string($value) || !str_starts_with($value, 'https://') || mb_strlen($value, 'UTF-8') > 512) {
            return null;
        }
        if (!mb_check_encoding($value, 'UTF-8') || trim($value) === 'https://') {
            return null;
        }

        return $value;
    }

    /** @param list<string> $allowed */
    private static function enum(mixed $value, array $allowed): ?string
    {
        return is_string($value) && in_array($value, $allowed, true) ? $value : null;
    }

    private static function channel(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        return self::CHANNELS[$value] ?? 'other';
    }

    private static function dateTime(mixed $value): ?string
    {
        if (!is_string($value) || !preg_match(self::DATETIME_PATTERN, $value)) {
            return null;
        }

        // An impossible date or time (Feb 31, hour 25) is refused, not rolled forward.
        [$year, $month, $day, $hour, $minute] = [
            (int) substr($value, 0, 4), (int) substr($value, 5, 2), (int) substr($value, 8, 2),
            (int) substr($value, 11, 2), (int) substr($value, 14, 2),
        ];
        $second = preg_match('/^.{16}:(\d{2})/', $value, $m) ? (int) $m[1] : 0;
        if (!checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
            return null;
        }

        try {
            $utc = (new \DateTimeImmutable($value))->setTimezone(new \DateTimeZone('UTC'));
        } catch (\Throwable) {
            return null;
        }
        if ((int) $utc->format('Y') < 1970 || (int) $utc->format('Y') > 9999) {
            return null;
        }

        return $utc->format('Y-m-d H:i:s');
    }

    /** @return array{0: ?string, 1: ?string} both valid and in range, or both null */
    private static function coordinates(mixed $lat, mixed $lon): array
    {
        $lat = self::coordinate($lat, 90.0);
        $lon = self::coordinate($lon, 180.0);

        return $lat === null || $lon === null ? [null, null] : [$lat, $lon];
    }

    private static function coordinate(mixed $value, float $limit): ?string
    {
        if (is_string($value)) {
            if (!preg_match('/^[+-]?\d+(\.\d+)?$/', $value)) {
                return null;
            }
        } elseif (!is_int($value) && !is_float($value)) {
            return null;
        }

        $number = (float) $value;
        if (!is_finite($number) || abs($number) > $limit) {
            return null;
        }

        return PlainDecimalCast::normalize($value, 6);
    }

    /** The stored JSON text for the counterparties, or null when none is usable. */
    public static function encodeCounterparties(mixed $given): ?string
    {
        if (!is_array($given)) {
            return null;
        }

        $kept = [];
        foreach ($given as $item) {
            if (count($kept) >= self::MAX_COUNTERPARTIES) {
                break;
            }
            if (!is_array($item)) {
                continue;
            }
            $name = self::text($item['name'] ?? null, 255);
            if ($name === null) {
                continue;
            }
            $kept[] = [
                'name'             => $name,
                'type'             => self::text($item['type'] ?? null, 32),
                'website'          => self::text($item['website'] ?? null, 255),
                'logo_url'         => self::url($item['logo_url'] ?? null),
                'entity_id'        => self::identity($item['entity_id'] ?? null),
                'confidence_level' => self::enum($item['confidence_level'] ?? null, self::CONFIDENCE),
            ];
        }
        if ($kept === []) {
            return null;
        }

        $json = json_encode($kept, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        return is_string($json) ? $json : null;
    }
}
