<?php

namespace ClarionApp\PlaidIntegration\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Query validation for GET /investments/transactions: `account_id` is
 * required and a uuid, `from` and `to` are strict `Y-m-d` with `from` not
 * after `to`, `page` is at least 1 and `per_page` is 1 to 100.
 */
class InvestmentTransactionsRequest extends FormRequest
{
    public const DEFAULT_PER_PAGE = 50;
    public const MAX_PER_PAGE = 100;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'account_id' => ['required', 'string', 'uuid'],
            'from'       => ['nullable', 'string', 'date_format:Y-m-d'],
            'to'         => ['nullable', 'string', 'date_format:Y-m-d'],
            'page'       => ['nullable', 'integer', 'min:1'],
            'per_page'   => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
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
                if ($from !== null && $to !== null && strcmp($from, $to) > 0) {
                    $errors->add('from', 'The from date must be on or before the to date.');
                }
            },
        ];
    }

    public function accountId(): string
    {
        return (string) $this->validated()['account_id'];
    }

    public function page(): int
    {
        return (int) ($this->validated()['page'] ?? 1);
    }

    public function perPage(): int
    {
        return (int) ($this->validated()['per_page'] ?? self::DEFAULT_PER_PAGE);
    }
}
