<?php

namespace ClarionApp\PlaidIntegration\Logos;

/**
 * Keeps an institution's logo from the daily institution check
 * (contracts/logo-pipeline.md §Institution logo). Shape only for now.
 */
class InstitutionLogoWriter
{
    /** Never throws. @param array<string, mixed> $response the /institutions/get_by_id answer */
    public function keep(string $userId, string $institutionId, array $response): void
    {
    }
}
