<?php

namespace ClarionApp\PlaidIntegration\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Query validation for GET /transactions (contracts/api.md §GET /transactions,
 * FR-014..FR-019).
 *
 * - Dates are strict `Y-m-d` (a day that does not exist is refused, not rolled over).
 * - `from` after `to` is refused, with the error on `from`.
 * - Amount bounds are plain non-negative decimals with at most four places
 *   (the column's scale). They stay strings: the controller binds them into SQL
 *   and the comparison happens there as decimals, never as a PHP float.
 * - `per_page` above 100 is capped, not refused.
 */
class TransactionIndexRequest extends FormRequest
{
    public const DEFAULT_PER_PAGE = 50;
    public const MAX_PER_PAGE = 100;

    /** A non-negative decimal at the column's scale (DECIMAL(19,4)). */
    public const AMOUNT_PATTERN = '/^\d{1,15}(\.\d{1,4})?$/';

    /** The channels Plaid reports, as stored. */
    public const PAYMENT_CHANNELS = ['online', 'in_store', 'other'];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'account_id' => ['nullable', 'string', 'max:64'],
            'from'       => ['nullable', 'string', 'date_format:Y-m-d'],
            'to'         => ['nullable', 'string', 'date_format:Y-m-d'],
            'min_amount' => ['nullable', 'string', 'regex:'.self::AMOUNT_PATTERN],
            'max_amount' => ['nullable', 'string', 'regex:'.self::AMOUNT_PATTERN],
            'q'          => ['nullable', 'string', 'max:255'],
            'payment_channel' => ['nullable', 'string', Rule::in(self::PAYMENT_CHANNELS)],
            'page'       => ['nullable', 'integer', 'min:1'],
            'per_page'   => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return [
            'payment_channel.in' => 'The selected payment channel is invalid.',
            'payment_channel.string' => 'The selected payment channel is invalid.',
            'min_amount.regex' => 'The min amount must be a number such as 20 or 19.99.',
            'max_amount.regex' => 'The max amount must be a number such as 50 or 49.99.',
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $errors = $validator->errors();
                if ($errors->has('from') || $errors->has('to')) {
                    return;
                }
                $from = $this->filled('from') ? (string) $this->query('from') : null;
                $to = $this->filled('to') ? (string) $this->query('to') : null;
                // Both are valid Y-m-d strings here, so string order is date order.
                if ($from !== null && $to !== null && strcmp($from, $to) > 0) {
                    $errors->add('from', 'The from date must be on or before the to date.');
                }
            },
        ];
    }

    /**
     * The validated filters, absent or blank ones left out.
     *
     * @return array{account_id?: string, from?: string, to?: string, min_amount?: string, max_amount?: string, q?: string, payment_channel?: string}
     */
    public function filters(): array
    {
        $validated = $this->validated();
        $out = [];
        foreach (['account_id', 'from', 'to', 'min_amount', 'max_amount', 'q', 'payment_channel'] as $key) {
            $value = $validated[$key] ?? null;
            if (is_string($value) && $value !== '') {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    public function page(): int
    {
        return (int) ($this->validated()['page'] ?? 1);
    }

    public function perPage(): int
    {
        return min(self::MAX_PER_PAGE, (int) ($this->validated()['per_page'] ?? self::DEFAULT_PER_PAGE));
    }
}
