<?php

namespace ClarionApp\PlaidIntegration\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Query validation for GET /investments: `item_id` and `account_id` are
 * uuids. A malformed value is a 422 with field errors; a well-formed id that
 * is not the caller's is the controller's 404.
 */
class InvestmentIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'item_id'    => ['nullable', 'string', 'uuid'],
            'account_id' => ['nullable', 'string', 'uuid'],
        ];
    }

    /** @return array{item_id?: string, account_id?: string} the validated filters, blank ones left out */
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
}
