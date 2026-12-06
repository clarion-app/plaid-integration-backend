<?php

namespace ClarionApp\PlaidIntegration\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Query validation for GET /recurring (spec 143 contracts/api.md).
 * SHAPE-ONLY STUB until Phase 3's implementation: no rules.
 */
class RecurringIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [];
    }
}
