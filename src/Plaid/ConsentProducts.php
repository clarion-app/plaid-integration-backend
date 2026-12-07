<?php

namespace ClarionApp\PlaidIntegration\Plaid;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * The products a link can be asked to add after it was made, and the
 * request shapes Plaid wants for them.
 */
final class ConsentProducts
{
    /** Products the consent step can add to an existing link. */
    public const CONSENTABLE = ['liabilities', 'investments', 'statements'];

    /** The longest statements range Plaid accepts, in days. */
    private const STATEMENTS_MAX_DAYS = 730;

    /** Products a new link asks for as optional ones (never required, so linking cannot be blocked). */
    public const NEW_LINK_OPTIONAL = ['liabilities', 'investments', 'statements'];

    /**
     * The extra fields of an update-mode link token that add $product.
     * Statements also carry the date range Plaid should make available:
     * at most 730 days, ending yesterday in UTC.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException for a product the step does not offer
     */
    public static function updateShape(string $product, ?CarbonImmutable $today = null): array
    {
        if (!in_array($product, self::CONSENTABLE, true)) {
            throw new InvalidArgumentException('Not a consentable product.');
        }

        if ($product === 'statements') {
            return [
                'products'   => ['statements'],
                'statements' => self::statementsRange($today ?? CarbonImmutable::now('UTC')->startOfDay()),
            ];
        }

        return ['additional_consented_products' => [$product]];
    }

    /**
     * The statements range: ends the day before $today, starts the
     * configured number of months earlier but never more than 730 days.
     *
     * @return array{start_date: string, end_date: string}
     */
    private static function statementsRange(CarbonImmutable $today): array
    {
        $end = $today->setTimezone('UTC')->startOfDay()->subDay();
        $months = min(24, max(1, (int) config('plaid-integration.statements_history_months', 24)));
        $start = $end->subMonthsNoOverflow($months);
        $floor = $end->subDays(self::STATEMENTS_MAX_DAYS);
        if ($start->lessThan($floor)) {
            $start = $floor;
        }

        return ['start_date' => $start->format('Y-m-d'), 'end_date' => $end->format('Y-m-d')];
    }

    /**
     * The extra body fields a new link's token needs for $products: the
     * statements date range (the same range the consent step sends) exactly
     * when statements is among them, otherwise nothing.
     *
     * @param  list<string>  $products
     * @return array<string, mixed>
     */
    public static function newLinkOptions(array $products, CarbonImmutable $today): array
    {
        return in_array('statements', $products, true) ? ['statements' => self::statementsRange($today)] : [];
    }

    /**
     * Whether a new link asks for $product as an optional product: the
     * product's own `{product}_on_new_links` switch, true unless set otherwise.
     *
     * @throws InvalidArgumentException for a product the step does not offer
     */
    public static function onNewLinks(string $product): bool
    {
        if (!in_array($product, self::CONSENTABLE, true)) {
            throw new InvalidArgumentException('Not a consentable product.');
        }

        return config("plaid-integration.{$product}_on_new_links", true) === true;
    }
}
