<?php

namespace Tests\Unit\Plaid;

use ClarionApp\PlaidIntegration\Plaid\ConsentCatalog;
use ClarionApp\PlaidIntegration\Plaid\ConsentProducts;
use ClarionApp\PlaidIntegration\Plaid\OnDemandCatalog;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The fixed sentences of the consent step, the product map of the update-mode request,
 * and the memo periods OnDemandCatalog reads from config (never a literal).
 */
class ConsentCatalogTest extends TestCase
{
    private const GRANTED = 'Liability details added. They will appear within a few minutes.';
    private const NOT_GRANTED = 'Plaid did not report liability details as granted for this link. You can try again.';
    private const UNCONFIRMED = 'Clarion could not confirm the new permission with Plaid yet. It will check again automatically.';
    private const START_FAILED = 'Plaid could not start adding liability details. Please try again in a few minutes.';
    private const NEEDS_REPAIR = 'Repair this link first, then add liability details.';

    #[Test]
    public function the_five_consent_sentences_are_exactly_the_agreed_text(): void
    {
        $this->assertSame(self::GRANTED, ConsentCatalog::GRANTED);
        $this->assertSame(self::NOT_GRANTED, ConsentCatalog::NOT_GRANTED);
        $this->assertSame(self::UNCONFIRMED, ConsentCatalog::UNCONFIRMED);
        $this->assertSame(self::START_FAILED, ConsentCatalog::START_FAILED);
        $this->assertSame(self::NEEDS_REPAIR, ConsentCatalog::NEEDS_REPAIR);
    }

    #[Test]
    public function every_consent_sentence_is_short_fixed_and_carries_no_plaid_text_or_placeholder(): void
    {
        foreach ([ConsentCatalog::GRANTED, ConsentCatalog::NOT_GRANTED, ConsentCatalog::UNCONFIRMED, ConsentCatalog::START_FAILED, ConsentCatalog::NEEDS_REPAIR] as $sentence) {
            $this->assertIsString($sentence);
            $this->assertNotSame('', $sentence);
            $this->assertLessThanOrEqual(255, mb_strlen($sentence), $sentence);
            $this->assertStringNotContainsString('Plaid said', $sentence);
            $this->assertStringNotContainsString('{', $sentence, 'no placeholder of any kind');
        }
    }

    #[Test]
    public function the_consentable_products_and_their_update_mode_shape(): void
    {
        $this->assertSame(['liabilities', 'investments', 'statements'], ConsentProducts::CONSENTABLE);
        $this->assertSame(['liabilities', 'investments', 'statements'], ConsentProducts::NEW_LINK_OPTIONAL);
        $this->assertSame(['additional_consented_products' => ['liabilities']], ConsentProducts::updateShape('liabilities'));
    }

    #[Test]
    public function investments_has_its_own_update_mode_shape_and_each_product_reads_its_own_new_link_switch(): void
    {
        $this->assertSame(['additional_consented_products' => ['investments']], ConsentProducts::updateShape('investments'));

        foreach ([[true, false], [false, true], [true, true], [false, false]] as [$liabilities, $investments]) {
            config(['plaid-integration.liabilities_on_new_links' => $liabilities, 'plaid-integration.investments_on_new_links' => $investments]);

            $this->assertSame($liabilities, ConsentProducts::onNewLinks('liabilities'), 'liabilities reads liabilities_on_new_links');
            $this->assertSame($investments, ConsentProducts::onNewLinks('investments'), 'investments reads investments_on_new_links');
        }
    }

    #[Test]
    public function statements_has_its_own_update_mode_shape_with_a_date_range_and_no_additional_consented_products(): void
    {
        $shape = ConsentProducts::updateShape('statements', CarbonImmutable::parse('2026-12-06', 'UTC'));

        $this->assertSame(['products' => ['statements'], 'statements' => ['start_date' => '2024-12-05', 'end_date' => '2026-12-05']], $shape);
        $this->assertArrayNotHasKey('additional_consented_products', $shape, 'Plaid refuses statements as an additional consented product');

        $leap = ConsentProducts::updateShape('statements', CarbonImmutable::parse('2028-03-02', 'UTC'));
        $this->assertSame(['products' => ['statements'], 'statements' => ['start_date' => '2026-03-02', 'end_date' => '2028-03-01']], $leap, 'seven hundred and thirty days across a leap day');
        $days = CarbonImmutable::parse($leap['statements']['start_date'], 'UTC')->diffInDays(CarbonImmutable::parse($leap['statements']['end_date'], 'UTC'));
        $this->assertSame(730, (int) $days);
    }

    #[Test]
    public function the_statements_range_is_the_history_setting_in_months_but_never_over_730_days(): void
    {
        $today = CarbonImmutable::parse('2026-12-06', 'UTC');

        config(['plaid-integration.statements_history_months' => 3]);
        $this->assertSame(['start_date' => '2026-09-05', 'end_date' => '2026-12-05'], ConsentProducts::updateShape('statements', $today)['statements']);

        config(['plaid-integration.statements_history_months' => 60]);
        $this->assertSame(['start_date' => '2024-12-05', 'end_date' => '2026-12-05'], ConsentProducts::updateShape('statements', $today)['statements'], 'capped at 730 days');
    }

    #[Test]
    public function the_older_products_ignore_the_date_and_statements_reads_its_own_new_link_switch(): void
    {
        $today = CarbonImmutable::parse('2026-12-06', 'UTC');
        $this->assertSame(['additional_consented_products' => ['liabilities']], ConsentProducts::updateShape('liabilities', $today));
        $this->assertSame(['additional_consented_products' => ['investments']], ConsentProducts::updateShape('investments', $today));

        foreach ([[true, false], [false, true], [true, true], [false, false]] as [$statements, $investments]) {
            config(['plaid-integration.statements_on_new_links' => $statements, 'plaid-integration.investments_on_new_links' => $investments]);

            $this->assertSame($statements, ConsentProducts::onNewLinks('statements'), 'statements reads statements_on_new_links');
            $this->assertSame($investments, ConsentProducts::onNewLinks('investments'), 'investments is not changed by it');
        }
    }

    #[Test]
    public function a_new_links_extra_fields_are_the_statements_object_exactly_when_statements_is_asked_for(): void
    {
        $today = CarbonImmutable::parse('2026-12-06', 'UTC');
        $object = ['statements' => ['start_date' => '2024-12-05', 'end_date' => '2026-12-05']];

        $this->assertSame([], ConsentProducts::newLinkOptions(['liabilities'], $today));
        $this->assertSame([], ConsentProducts::newLinkOptions(['liabilities', 'investments'], $today));
        $this->assertSame([], ConsentProducts::newLinkOptions([], $today));
        $this->assertSame($object, ConsentProducts::newLinkOptions(['statements'], $today));
        $this->assertSame($object, ConsentProducts::newLinkOptions(['liabilities', 'statements'], $today));
        $this->assertSame($object, ConsentProducts::newLinkOptions(['liabilities', 'investments', 'statements'], $today));
        $this->assertSame(
            ConsentProducts::updateShape('statements', $today)['statements'],
            ConsentProducts::newLinkOptions(['statements'], $today)['statements'],
            'the same range as the consent start',
        );
    }

    #[Test]
    public function an_unknown_product_has_no_update_shape(): void
    {
        foreach (['transactions', 'assets', '', 'LIABILITIES'] as $product) {
            try {
                ConsentProducts::updateShape($product);
                $this->fail("updateShape('{$product}') must throw");
            } catch (InvalidArgumentException $e) {
                $this->assertInstanceOf(InvalidArgumentException::class, $e);
            }
        }
    }

    #[Test]
    public function the_memo_periods_come_from_config_never_from_a_literal(): void
    {
        $this->assertSame(24, OnDemandCatalog::liabilityMemoHours('plan'), 'default 24 hours');
        $this->assertSame(24, OnDemandCatalog::liabilityMemoHours('consent'), 'default 24 hours');
        $this->assertSame(168, OnDemandCatalog::liabilityMemoHours('institution'), 'default 7 days');

        config([
            'plaid-integration.liabilities_plan_unavailable_hours'     => 30,
            'plaid-integration.liabilities_institution_unavailable_days' => 9,
        ]);

        $this->assertSame(30, OnDemandCatalog::liabilityMemoHours('plan'));
        $this->assertSame(30, OnDemandCatalog::liabilityMemoHours('consent'));
        $this->assertSame(216, OnDemandCatalog::liabilityMemoHours('institution'));
    }

    // ---- The sentences per product ----

    private const INVESTMENT_GRANTED = 'Investment details added. They will appear within a few minutes.';
    private const INVESTMENT_NOT_GRANTED = 'Plaid did not report investment details as granted for this link. You can try again.';
    private const INVESTMENT_START_FAILED = 'Plaid could not start adding investment details. Please try again in a few minutes.';
    private const INVESTMENT_NEEDS_REPAIR = 'Repair this link first, then add investment details.';

    /** @return array<string, array{0: string, 1: string, 2: string}> table, liabilities constant, investments sentence */
    public static function perProductTables(): array
    {
        return [
            'granted'      => ['GRANTED_MESSAGES', 'GRANTED', self::INVESTMENT_GRANTED],
            'not granted'  => ['NOT_GRANTED_MESSAGES', 'NOT_GRANTED', self::INVESTMENT_NOT_GRANTED],
            'start failed' => ['START_FAILED_MESSAGES', 'START_FAILED', self::INVESTMENT_START_FAILED],
            'needs repair' => ['NEEDS_REPAIR_MESSAGES', 'NEEDS_REPAIR', self::INVESTMENT_NEEDS_REPAIR],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('perProductTables')]
    #[Test]
    public function each_per_product_table_holds_exactly_liabilities_and_investments(string $table, string $liabilityConstant, string $investmentSentence): void
    {
        $class = new \ReflectionClass(ConsentCatalog::class);
        $entries = $class->getConstant($table);

        $this->assertIsArray($entries, $table);
        $this->assertSame(['liabilities', 'investments', 'statements'], array_keys($entries), "{$table}: exactly the three products");
        $this->assertSame($class->getConstant($liabilityConstant), $entries['liabilities'], "{$table}: the liabilities entry is the existing constant");
        $this->assertSame($investmentSentence, $entries['investments'], "{$table}: the investments entry is the agreed text");
    }

    #[Test]
    public function the_unconfirmed_sentence_is_unchanged_and_product_neutral(): void
    {
        $this->assertSame(self::UNCONFIRMED, ConsentCatalog::UNCONFIRMED);
        $this->assertStringNotContainsString('liabilit', strtolower(ConsentCatalog::UNCONFIRMED));
        $this->assertStringNotContainsString('investment', strtolower(ConsentCatalog::UNCONFIRMED));
        $this->assertFalse((new \ReflectionClass(ConsentCatalog::class))->hasConstant('UNCONFIRMED_MESSAGES'), 'one sentence for every product, not a table');
    }

    #[Test]
    public function every_per_product_sentence_is_short_and_carries_no_plaid_text_or_placeholder(): void
    {
        $class = new \ReflectionClass(ConsentCatalog::class);

        foreach (['GRANTED_MESSAGES', 'NOT_GRANTED_MESSAGES', 'START_FAILED_MESSAGES', 'NEEDS_REPAIR_MESSAGES'] as $table) {
            $entries = $class->getConstant($table);
            $this->assertIsArray($entries, $table);
            foreach ($entries as $product => $sentence) {
                $this->assertIsString($sentence, "{$table} {$product}");
                $this->assertNotSame('', $sentence);
                $this->assertLessThanOrEqual(255, mb_strlen($sentence), "{$table} {$product}");
                $this->assertStringNotContainsString('Plaid said', $sentence);
                $this->assertStringNotContainsString('{', $sentence, 'no placeholder of any kind');
            }
            $this->assertCount(3, array_unique($entries), "{$table}: the three products read differently");
        }
    }

    #[Test]
    public function the_memo_hours_of_a_product_are_read_from_its_own_config_keys(): void
    {
        $this->assertSame(24, OnDemandCatalog::productMemoHours('investments', 'plan'));
        $this->assertSame(24, OnDemandCatalog::productMemoHours('investments', 'consent'));
        $this->assertSame(168, OnDemandCatalog::productMemoHours('investments', 'institution'));

        config([
            'plaid-integration.investments_plan_unavailable_hours'       => 30,
            'plaid-integration.investments_institution_unavailable_days' => 9,
            'plaid-integration.liabilities_plan_unavailable_hours'       => 40,
            'plaid-integration.liabilities_institution_unavailable_days' => 11,
        ]);

        $this->assertSame(30, OnDemandCatalog::productMemoHours('investments', 'plan'));
        $this->assertSame(30, OnDemandCatalog::productMemoHours('investments', 'consent'));
        $this->assertSame(216, OnDemandCatalog::productMemoHours('investments', 'institution'));

        $this->assertSame(40, OnDemandCatalog::productMemoHours('liabilities', 'plan'));
        $this->assertSame(40, OnDemandCatalog::productMemoHours('liabilities', 'consent'));
        $this->assertSame(264, OnDemandCatalog::productMemoHours('liabilities', 'institution'));
        $this->assertSame(40, OnDemandCatalog::liabilityMemoHours('plan'));
        $this->assertSame(264, OnDemandCatalog::liabilityMemoHours('institution'));
    }

    // ---- The statements sentences ----

    private const STATEMENT_GRANTED = 'Statements added. They will appear within a few minutes.';
    private const STATEMENT_NOT_GRANTED = 'Plaid did not report statements as granted for this link. You can try again.';
    private const STATEMENT_START_FAILED = 'Plaid could not start adding statements. Please try again in a few minutes.';
    private const STATEMENT_NEEDS_REPAIR = 'Repair this link first, then add statements.';

    /** @return array<string, array{0: string, 1: string}> table, the statements sentence */
    public static function statementSentences(): array
    {
        return [
            'granted'      => ['GRANTED_MESSAGES', self::STATEMENT_GRANTED],
            'not granted'  => ['NOT_GRANTED_MESSAGES', self::STATEMENT_NOT_GRANTED],
            'start failed' => ['START_FAILED_MESSAGES', self::STATEMENT_START_FAILED],
            'needs repair' => ['NEEDS_REPAIR_MESSAGES', self::STATEMENT_NEEDS_REPAIR],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('statementSentences')]
    #[Test]
    public function each_per_product_table_has_a_statements_entry_with_the_agreed_text_and_the_earlier_entries_are_unchanged(string $table, string $sentence): void
    {
        $class = new \ReflectionClass(ConsentCatalog::class);
        $entries = $class->getConstant($table);

        $this->assertIsArray($entries, $table);
        $this->assertArrayHasKey('statements', $entries, "{$table} has a statements entry");
        $this->assertSame($sentence, $entries['statements'], "{$table}: the agreed text");
        $this->assertLessThanOrEqual(255, mb_strlen($entries['statements']), $table);
        $this->assertStringNotContainsString('Plaid said', $entries['statements']);
        $this->assertStringNotContainsString('{', $entries['statements'], 'no placeholder of any kind');

        $this->assertSame(self::GRANTED, $class->getConstant('GRANTED_MESSAGES')['liabilities'], 'liabilities granted unchanged');
        $this->assertSame(self::INVESTMENT_GRANTED, $class->getConstant('GRANTED_MESSAGES')['investments'], 'investments granted unchanged');
        $this->assertSame(self::INVESTMENT_NEEDS_REPAIR, $class->getConstant('NEEDS_REPAIR_MESSAGES')['investments'], 'investments repair unchanged');
        $this->assertSame(self::START_FAILED, $class->getConstant('START_FAILED_MESSAGES')['liabilities'], 'liabilities start-failed unchanged');
    }

    #[Test]
    public function the_unconfirmed_sentence_stays_one_neutral_sentence_for_statements_too(): void
    {
        $this->assertSame(self::UNCONFIRMED, ConsentCatalog::UNCONFIRMED);
        $this->assertStringNotContainsString('statement', strtolower(ConsentCatalog::UNCONFIRMED));
    }
}
