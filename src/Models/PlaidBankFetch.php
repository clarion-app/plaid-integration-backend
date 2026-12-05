<?php

namespace ClarionApp\PlaidIntegration\Models;

use Illuminate\Database\Eloquent\Model;

/** STUB (spec 142 T006-T013): shape only; the model comes in T016. */
class PlaidBankFetch extends Model
{
    protected $table = 'plaid_bank_fetches';

    protected function textBounds(): array
    {
        return [];
    }
}
