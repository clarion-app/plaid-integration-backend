<?php

namespace Tests\Unit\Statements;

use ClarionApp\PlaidIntegration\Models\PlaidAccount;
use ClarionApp\PlaidIntegration\Models\PlaidInstitution;
use ClarionApp\PlaidIntegration\Models\PlaidStatement;
use ClarionApp\PlaidIntegration\Statements\StatementFileName;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The name a statement is offered under. Pure: every model is built in memory
 * and never saved.
 *
 * StatementFileName::for($statement, ?$account, ?$institution) gives the
 * name with its `.pdf`; StatementFileName::contentDisposition($name,
 * $attachment) gives the header value, with an ASCII `filename=` fallback and
 * the RFC 6266 `filename*=UTF-8''...` form.
 */
class StatementFileNameTest extends TestCase
{
    private const STATEMENT_UUID = '5d1f7c8e-2b3a-4c6d-8e9f-146000000077';
    private const ACCOUNT_UUID = '6e2a8d9f-3c4b-4d7e-9fa0-146000000078';

    private function statement(array $attributes = []): PlaidStatement
    {
        return (new PlaidStatement())->forceFill($attributes + [
            'id'                 => self::STATEMENT_UUID,
            'plaid_account_id'   => self::ACCOUNT_UUID,
            'plaid_statement_id' => 'SENTINEL-PLAID-STATEMENT-ID-9',
            'period_year'        => 2026,
            'period_month'       => 3,
            'posted_on'          => '2026-04-01',
        ]);
    }

    private function account(array $attributes = []): PlaidAccount
    {
        return (new PlaidAccount())->forceFill($attributes + [
            'id'            => self::ACCOUNT_UUID,
            'name'          => 'Plaid Checking',
            'official_name' => 'Plaid Gold Standard Checking SENTINEL-FULL-NUMBER-123456789012',
            'mask'          => '0000',
        ]);
    }

    private function institution(string $name = 'First Platypus Bank'): PlaidInstitution
    {
        return (new PlaidInstitution())->forceFill(['institution_id' => 'ins_fixture_1', 'name' => $name]);
    }

    private function fileName(?PlaidStatement $statement = null, ?PlaidAccount $account = null, ?PlaidInstitution $institution = null, bool $noAccount = false, bool $noInstitution = false): string
    {
        return StatementFileName::for(
            $statement ?? $this->statement(),
            $noAccount ? null : ($account ?? $this->account()),
            $noInstitution ? null : ($institution ?? $this->institution()),
        );
    }

    #[Test]
    public function the_example_of_the_design_is_built_from_institution_account_mask_and_period(): void
    {
        $this->assertSame('First Platypus Bank Plaid Checking 0000 2026-03.pdf', $this->fileName());
    }

    #[Test]
    public function an_unknown_institution_is_called_statement_and_a_missing_account_leaves_out_its_name_and_mask(): void
    {
        $this->assertSame('Statement Plaid Checking 0000 2026-03.pdf', $this->fileName(noInstitution: true));
        $this->assertSame('First Platypus Bank 2026-03.pdf', $this->fileName(noAccount: true));
        $this->assertSame('Statement 2026-03.pdf', $this->fileName(noAccount: true, noInstitution: true));
    }

    #[Test]
    public function the_period_comes_from_the_period_then_the_posted_date_then_unknown_period(): void
    {
        $this->assertStringEndsWith(' 2026-03.pdf', $this->fileName());
        $this->assertStringEndsWith(' 2025-12.pdf', $this->fileName($this->statement(['period_year' => 2025, 'period_month' => 12])));
        $this->assertStringEndsWith(' 2026-04.pdf', $this->fileName($this->statement(['period_year' => null, 'period_month' => null])), 'the posted date');
        $this->assertStringEndsWith(' unknown-period.pdf', $this->fileName($this->statement(['period_year' => null, 'period_month' => null, 'posted_on' => null])));
    }

    #[Test]
    public function control_characters_and_the_forbidden_punctuation_are_removed_and_whitespace_collapsed(): void
    {
        $name = $this->fileName(account: $this->account(['name' => "Pay\x00ro\tll \"A\\B/C:D*E?F<G>H|I;J\n  K", 'mask' => '12']));

        $this->assertSame('First Platypus Bank Payroll ABCDEFGHIJ K 12 2026-03.pdf', $name);
        foreach (str_split("\"\\/:*?<>|;") as $character) {
            $this->assertStringNotContainsString($character, $name, $character);
        }
        $this->assertSame(1, preg_match('/^[^\x00-\x1f\x7f]+$/u', $name), 'no control character');
    }

    #[Test]
    public function the_name_is_cut_to_120_characters_before_the_extension_without_splitting_a_multibyte_character(): void
    {
        $long = str_repeat('é€漢', 120);
        $name = $this->fileName(institution: $this->institution($long), account: $this->account(['name' => $long]));

        $this->assertStringEndsWith('.pdf', $name);
        $this->assertSame(1, preg_match('//u', $name), 'valid UTF-8');
        $this->assertSame(124, mb_strlen($name), '120 characters and .pdf');
        $this->assertLessThanOrEqual(124, mb_strlen($this->fileName(institution: $this->institution(str_repeat('a', 300)))));
    }

    #[Test]
    public function no_identifier_or_full_account_number_ever_appears(): void
    {
        $name = $this->fileName();

        foreach ([self::STATEMENT_UUID, self::ACCOUNT_UUID, 'SENTINEL-PLAID-STATEMENT-ID-9', 'SENTINEL-FULL-NUMBER', '123456789012', 'Gold Standard'] as $needle) {
            $this->assertStringNotContainsString($needle, $name, $needle);
        }
    }

    #[Test]
    public function a_run_of_more_than_four_digits_in_the_institution_or_account_name_is_removed_but_a_four_digit_run_and_the_mask_stay(): void
    {
        $name = $this->fileName(
            account: $this->account(['name' => 'Checking 123456789', 'mask' => '4321']),
            institution: $this->institution('Bank 00012345 Plan 2026'),
        );

        $this->assertStringNotContainsString('123456789', $name);
        $this->assertStringNotContainsString('00012345', $name);
        $this->assertStringNotContainsString('12345', $name);
        $this->assertStringContainsString('Plan 2026', $name, 'a four-digit run is kept');
        $this->assertStringContainsString(' 4321 ', $name, 'the mask is kept');
        $this->assertSame('Bank Plan 2026 Checking 4321 2026-03.pdf', $name);
    }

    #[Test]
    public function the_content_disposition_has_an_ascii_fallback_and_an_rfc_6266_utf8_form(): void
    {
        $name = 'Café Münster Checking 0000 2026-03.pdf';

        $inline = StatementFileName::contentDisposition($name, false);
        $this->assertStringStartsWith('inline;', $inline);
        $this->assertStringContainsString('filename="Caf_ M_nster Checking 0000 2026-03.pdf"', $inline, 'non-ASCII characters become _ in the fallback');
        $this->assertStringContainsString("filename*=UTF-8''Caf%C3%A9%20M%C3%BCnster%20Checking%200000%202026-03.pdf", $inline);

        $attachment = StatementFileName::contentDisposition($name, true);
        $this->assertStringStartsWith('attachment;', $attachment);

        $plain = StatementFileName::contentDisposition('First Platypus Bank Plaid Checking 0000 2026-03.pdf', false);
        $this->assertStringContainsString('filename="First Platypus Bank Plaid Checking 0000 2026-03.pdf"', $plain);
        $this->assertStringContainsString("filename*=UTF-8''First%20Platypus%20Bank%20Plaid%20Checking%200000%202026-03.pdf", $plain);
    }
}
