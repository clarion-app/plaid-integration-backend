<?php

namespace ClarionApp\PlaidIntegration\Plaid;

/**
 * The fixed sentences of the consent step. No Plaid text is ever returned and
 * none is longer than 255 characters.
 */
final class ConsentCatalog
{
    public const GRANTED = 'Liability details added. They will appear within a few minutes.';

    public const NOT_GRANTED = 'Plaid did not report liability details as granted for this link. You can try again.';

    public const UNCONFIRMED = 'Clarion could not confirm the new permission with Plaid yet. It will check again automatically.';

    public const START_FAILED = 'Plaid could not start adding liability details. Please try again in a few minutes.';

    public const NEEDS_REPAIR = 'Repair this link first, then add liability details.';
}
