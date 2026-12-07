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

    /** The sentences by product; the liabilities entries are the constants above. */
    public const GRANTED_MESSAGES = [
        'liabilities' => self::GRANTED,
        'investments' => 'Investment details added. They will appear within a few minutes.',
        'statements'  => 'Statements added. They will appear within a few minutes.',
    ];

    public const NOT_GRANTED_MESSAGES = [
        'liabilities' => self::NOT_GRANTED,
        'investments' => 'Plaid did not report investment details as granted for this link. You can try again.',
        'statements'  => 'Plaid did not report statements as granted for this link. You can try again.',
    ];

    public const START_FAILED_MESSAGES = [
        'liabilities' => self::START_FAILED,
        'investments' => 'Plaid could not start adding investment details. Please try again in a few minutes.',
        'statements'  => 'Plaid could not start adding statements. Please try again in a few minutes.',
    ];

    public const NEEDS_REPAIR_MESSAGES = [
        'liabilities' => self::NEEDS_REPAIR,
        'investments' => 'Repair this link first, then add investment details.',
        'statements'  => 'Repair this link first, then add statements.',
    ];
}
