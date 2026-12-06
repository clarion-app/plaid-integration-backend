<?php

namespace ClarionApp\PlaidIntegration\Plaid;

use InvalidArgumentException;

/**
 * The products a link can be asked to add after it was made, and the
 * request shapes Plaid wants for them.
 */
final class ConsentProducts
{
    /** Products the consent step can add to an existing link. */
    public const CONSENTABLE = ['liabilities', 'investments'];

    /** Products a new link asks for as optional ones (never required, so linking cannot be blocked). */
    public const NEW_LINK_OPTIONAL = ['liabilities', 'investments'];

    /**
     * The extra fields of an update-mode link token that add $product.
     *
     * @return array{additional_consented_products: list<string>}
     *
     * @throws InvalidArgumentException for a product the step does not offer
     */
    public static function updateShape(string $product): array
    {
        if (!in_array($product, self::CONSENTABLE, true)) {
            throw new InvalidArgumentException('Not a consentable product.');
        }

        return ['additional_consented_products' => [$product]];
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
