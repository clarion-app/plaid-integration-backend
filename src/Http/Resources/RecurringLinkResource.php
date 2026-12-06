<?php

namespace ClarionApp\PlaidIntegration\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One RecurringLink of contracts/api.md: it wraps the array that
 * RecurringStatus::view() builds, so the states and sentences have one
 * source.
 */
class RecurringLinkResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return (array) $this->resource;
    }
}
