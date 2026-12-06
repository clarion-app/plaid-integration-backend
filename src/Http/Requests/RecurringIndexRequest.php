<?php

namespace ClarionApp\PlaidIntegration\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Query validation for GET /recurring (spec 143 contracts/api.md): `item_id`
 * and `account_id` are uuids, `include_ended` a boolean (true, false, 1, 0)
 * that defaults to true. A malformed value is a 422 with field errors, as
 * for GET /transactions.
 */
class RecurringIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'item_id'       => ['nullable', 'string', 'uuid'],
            'account_id'    => ['nullable', 'string', 'uuid'],
            'include_ended' => ['nullable', 'in:true,false,1,0'],
        ];
    }

    /** The validated filters: item_id and account_id when given. */
    public function filters(): array
    {
        $validated = $this->validated();
        $out = [];
        foreach (['item_id', 'account_id'] as $key) {
            $value = $validated[$key] ?? null;
            if (is_string($value) && $value !== '') {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    public function includeEnded(): bool
    {
        $value = $this->validated()['include_ended'] ?? null;

        return !in_array((string) $value, ['false', '0'], true);
    }
}
