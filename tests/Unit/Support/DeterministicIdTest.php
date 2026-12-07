<?php

namespace Tests\Unit\Support;

use ClarionApp\PlaidIntegration\Support\DeterministicId;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Rfc4122\FieldsInterface;
use Ramsey\Uuid\Uuid;

/**
 * T011 — deterministic UUIDv5 ids for accounts and transactions (research R3),
 * so a republish after a rollback updates the same rows on peers.
 */
class DeterministicIdTest extends TestCase
{
    private const USER_A = '0b6f1c1e-2a4b-4d5e-8f90-1a2b3c4d5e6f';
    private const USER_B = '9c8d7e6f-5a4b-4c3d-9e1f-0a1b2c3d4e5f';

    #[Test]
    public function the_same_user_and_plaid_id_always_give_the_same_v5_uuid(): void
    {
        $first = DeterministicId::transaction(self::USER_A, 'txn-fixture-1');
        $second = DeterministicId::transaction(self::USER_A, 'txn-fixture-1');

        $this->assertSame($first, $second);
        $this->assertTrue(Uuid::isValid($first), "'{$first}' is not a UUID");

        $fields = Uuid::fromString($first)->getFields();
        $this->assertInstanceOf(FieldsInterface::class, $fields);
        $this->assertSame(5, $fields->getVersion());
        $this->assertSame(Uuid::RFC_4122, $fields->getVariant());
    }

    #[Test]
    public function account_ids_are_v5_uuids_too(): void
    {
        $id = DeterministicId::account(self::USER_A, 'acc-fixture-1');

        $this->assertTrue(Uuid::isValid($id), "'{$id}' is not a UUID");
        $this->assertSame(5, Uuid::fromString($id)->getFields()->getVersion());
        $this->assertSame($id, DeterministicId::account(self::USER_A, 'acc-fixture-1'));
    }

    #[Test]
    public function a_different_user_or_plaid_id_gives_a_different_uuid(): void
    {
        $base = DeterministicId::transaction(self::USER_A, 'txn-fixture-1');

        $this->assertNotSame($base, DeterministicId::transaction(self::USER_B, 'txn-fixture-1'));
        $this->assertNotSame($base, DeterministicId::transaction(self::USER_A, 'txn-fixture-2'));
    }

    #[Test]
    public function transaction_and_account_namespaces_differ(): void
    {
        $this->assertNotSame(
            DeterministicId::transaction(self::USER_A, 'same-plaid-id'),
            DeterministicId::account(self::USER_A, 'same-plaid-id'),
        );
        $this->assertNotSame(DeterministicId::TRANSACTION_NAMESPACE, DeterministicId::ACCOUNT_NAMESPACE);
        $this->assertTrue(Uuid::isValid(DeterministicId::TRANSACTION_NAMESPACE));
        $this->assertTrue(Uuid::isValid(DeterministicId::ACCOUNT_NAMESPACE));
    }

    #[Test]
    public function the_name_hashed_is_user_id_colon_plaid_id_per_data_model(): void
    {
        $this->assertTrue(Uuid::isValid(DeterministicId::TRANSACTION_NAMESPACE), 'TRANSACTION_NAMESPACE is not a UUID');
        $this->assertTrue(Uuid::isValid(DeterministicId::ACCOUNT_NAMESPACE), 'ACCOUNT_NAMESPACE is not a UUID');

        $this->assertSame(
            Uuid::uuid5(DeterministicId::TRANSACTION_NAMESPACE, self::USER_A.':txn-fixture-1')->toString(),
            DeterministicId::transaction(self::USER_A, 'txn-fixture-1'),
        );
        $this->assertSame(
            Uuid::uuid5(DeterministicId::ACCOUNT_NAMESPACE, self::USER_A.':acc-fixture-1')->toString(),
            DeterministicId::account(self::USER_A, 'acc-fixture-1'),
        );
    }

    #[Test]
    public function an_institution_id_is_a_v5_uuid_in_its_own_namespace(): void
    {
        $id = DeterministicId::institution(self::USER_A, 'ins_fixture_1');

        $this->assertTrue(Uuid::isValid($id), "'{$id}' is not a UUID");
        $fields = Uuid::fromString($id)->getFields();
        $this->assertSame(5, $fields->getVersion());
        $this->assertSame(Uuid::RFC_4122, $fields->getVariant());

        $this->assertSame(
            Uuid::uuid5('5f1b7a8e-3c2d-4e6f-9a1b-140000000001', self::USER_A.':ins_fixture_1')->toString(),
            $id,
            'the name hashed is "{userId}:{institutionId}" in the fixed institution namespace'
        );
        $this->assertSame($id, DeterministicId::institution(self::USER_A, 'ins_fixture_1'), 'the same inputs give the same id');
    }

    #[Test]
    public function an_institution_id_differs_by_user_and_by_institution(): void
    {
        $base = DeterministicId::institution(self::USER_A, 'ins_fixture_1');

        $this->assertNotSame($base, DeterministicId::institution(self::USER_B, 'ins_fixture_1'));
        $this->assertNotSame($base, DeterministicId::institution(self::USER_A, 'ins_fixture_2'));
    }

    #[Test]
    public function an_institution_id_differs_from_an_account_or_transaction_id_for_the_same_inputs(): void
    {
        $institution = DeterministicId::institution(self::USER_A, 'same-plaid-id');

        $this->assertNotSame($institution, DeterministicId::account(self::USER_A, 'same-plaid-id'));
        $this->assertNotSame($institution, DeterministicId::transaction(self::USER_A, 'same-plaid-id'));
    }
    #[Test]
    public function an_institution_logo_id_is_a_stable_v5_uuid_under_the_logo_namespace(): void
    {
        $id = DeterministicId::institutionLogo(self::USER_A, 'ins_logo_1');

        $this->assertTrue(Uuid::isValid($id), "'{$id}' is not a UUID");
        $this->assertSame(5, Uuid::fromString($id)->getFields()->getVersion());
        $this->assertSame($id, DeterministicId::institutionLogo(self::USER_A, 'ins_logo_1'));
        $this->assertSame(
            Uuid::uuid5('5f1b7a8e-3c2d-4e6f-9a1b-141000000001', self::USER_A.':ins_logo_1')->toString(),
            $id,
            'namespace 5f1b7a8e-3c2d-4e6f-9a1b-141000000001, name "{user}:{institution}"'
        );
    }

    #[Test]
    public function an_institution_logo_id_differs_per_user_per_institution_and_from_the_institution_id(): void
    {
        $base = DeterministicId::institutionLogo(self::USER_A, 'ins_logo_1');

        $this->assertNotSame($base, DeterministicId::institutionLogo(self::USER_B, 'ins_logo_1'));
        $this->assertNotSame($base, DeterministicId::institutionLogo(self::USER_A, 'ins_logo_2'));
        $this->assertNotSame($base, DeterministicId::institution(self::USER_A, 'ins_logo_1'), 'a logo row never shares an id with its institution row');
    }

    #[Test]
    public function a_recurring_stream_id_is_a_stable_v5_uuid_under_the_recurring_namespace(): void
    {
        $id = DeterministicId::recurringStream(self::USER_A, 'stream_fixture_1');

        $this->assertTrue(Uuid::isValid($id), "'{$id}' is not a UUID");
        $this->assertSame(5, Uuid::fromString($id)->getFields()->getVersion());
        $this->assertSame($id, DeterministicId::recurringStream(self::USER_A, 'stream_fixture_1'));
        $this->assertSame(
            Uuid::uuid5('5f1b7a8e-3c2d-4e6f-9a1b-143000000001', self::USER_A.':stream_fixture_1')->toString(),
            $id,
            'namespace 5f1b7a8e-3c2d-4e6f-9a1b-143000000001, name "{user}:{stream}"'
        );
        $this->assertSame('5f1b7a8e-3c2d-4e6f-9a1b-143000000001', DeterministicId::RECURRING_STREAM_NAMESPACE);
    }

    #[Test]
    public function a_recurring_stream_id_differs_per_user_and_per_stream_and_from_every_other_kind_of_id(): void
    {
        $base = DeterministicId::recurringStream(self::USER_A, 'same-plaid-id');

        $this->assertTrue(Uuid::isValid($base), 'premise: a real id');
        $this->assertNotSame($base, DeterministicId::recurringStream(self::USER_B, 'same-plaid-id'));
        $this->assertNotSame($base, DeterministicId::recurringStream(self::USER_A, 'other-plaid-id'));
        $this->assertNotSame($base, DeterministicId::transaction(self::USER_A, 'same-plaid-id'));
        $this->assertNotSame($base, DeterministicId::account(self::USER_A, 'same-plaid-id'));
        $this->assertNotSame($base, DeterministicId::institution(self::USER_A, 'same-plaid-id'));
    }

    #[Test]
    public function a_liability_id_is_a_v5_uuid_in_its_own_namespace_named_user_colon_account(): void
    {
        $id = DeterministicId::liability(self::USER_A, 'acc-fixture-1');

        $this->assertTrue(Uuid::isValid($id), "'{$id}' is not a UUID");
        $fields = Uuid::fromString($id)->getFields();
        $this->assertSame(5, $fields->getVersion());
        $this->assertSame(Uuid::RFC_4122, $fields->getVariant());
        $this->assertSame('5f1b7a8e-3c2d-4e6f-9a1b-144000000001', DeterministicId::LIABILITY_NAMESPACE);
        $this->assertSame(
            Uuid::uuid5('5f1b7a8e-3c2d-4e6f-9a1b-144000000001', self::USER_A.':acc-fixture-1')->toString(),
            $id,
            'the name hashed is "{userId}:{plaidAccountId}"'
        );
        $this->assertSame($id, DeterministicId::liability(self::USER_A, 'acc-fixture-1'), 'the same inputs give the same id');
    }

    #[Test]
    public function a_liability_id_differs_per_user_and_per_account_and_from_every_other_kind_of_id(): void
    {
        $base = DeterministicId::liability(self::USER_A, 'same-plaid-id');

        $this->assertTrue(Uuid::isValid($base), 'premise: a real id');
        $this->assertNotSame($base, DeterministicId::liability(self::USER_B, 'same-plaid-id'));
        $this->assertNotSame($base, DeterministicId::liability(self::USER_A, 'other-plaid-id'));
        $this->assertNotSame($base, DeterministicId::account(self::USER_A, 'same-plaid-id'));
        $this->assertNotSame($base, DeterministicId::transaction(self::USER_A, 'same-plaid-id'));
        $this->assertNotSame($base, DeterministicId::recurringStream(self::USER_A, 'same-plaid-id'));
    }

    // ---- Investments ----

    /** @return array<string, array{0: string, 1: string}> method, namespace */
    public static function investmentIds(): array
    {
        return [
            'security'               => ['security', '5f1b7a8e-3c2d-4e6f-9a1b-145000000001'],
            'investment account'     => ['investmentAccount', '5f1b7a8e-3c2d-4e6f-9a1b-145000000002'],
            'investment transaction' => ['investmentTransaction', '5f1b7a8e-3c2d-4e6f-9a1b-145000000003'],
            'investment receipt'     => ['investmentReceipt', '5f1b7a8e-3c2d-4e6f-9a1b-145000000004'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('investmentIds')]
    #[Test]
    public function an_investment_id_is_a_stable_v5_uuid_in_its_own_namespace(string $method, string $namespace): void
    {
        $id = DeterministicId::$method(self::USER_A, 'plaid-id-1');

        $this->assertTrue(Uuid::isValid($id), "'{$id}' is not a UUID");
        $fields = Uuid::fromString($id)->getFields();
        $this->assertInstanceOf(FieldsInterface::class, $fields);
        $this->assertSame(5, $fields->getVersion());
        $this->assertSame(Uuid::RFC_4122, $fields->getVariant());
        $this->assertSame(Uuid::uuid5($namespace, self::USER_A.':plaid-id-1')->toString(), $id, 'the name hashed is "{userId}:{plaidId}"');
        $this->assertSame($id, DeterministicId::$method(self::USER_A, 'plaid-id-1'), 'the same inputs give the same id');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('investmentIds')]
    #[Test]
    public function an_investment_id_differs_per_user_and_per_plaid_id(string $method, string $namespace): void
    {
        $base = DeterministicId::$method(self::USER_A, 'same-plaid-id');

        $this->assertNotSame($base, DeterministicId::$method(self::USER_B, 'same-plaid-id'));
        $this->assertNotSame($base, DeterministicId::$method(self::USER_A, 'other-plaid-id'));
        $this->assertNotSame('', $namespace);
    }

    #[Test]
    public function the_four_investment_ids_and_every_earlier_id_differ_for_the_same_inputs(): void
    {
        $ids = [
            'security'               => DeterministicId::security(self::USER_A, 'same-plaid-id'),
            'investmentAccount'      => DeterministicId::investmentAccount(self::USER_A, 'same-plaid-id'),
            'investmentTransaction'  => DeterministicId::investmentTransaction(self::USER_A, 'same-plaid-id'),
            'investmentReceipt'      => DeterministicId::investmentReceipt(self::USER_A, 'same-plaid-id'),
            'account'                => DeterministicId::account(self::USER_A, 'same-plaid-id'),
            'transaction'            => DeterministicId::transaction(self::USER_A, 'same-plaid-id'),
            'liability'              => DeterministicId::liability(self::USER_A, 'same-plaid-id'),
            'recurringStream'        => DeterministicId::recurringStream(self::USER_A, 'same-plaid-id'),
        ];

        $this->assertCount(8, array_unique($ids), 'no two kinds of id collide for the same user and Plaid id');
        foreach ($ids as $kind => $id) {
            $this->assertTrue(Uuid::isValid($id), $kind);
        }
    }

    // ---- Statements ----

    private const STATEMENT_NAMESPACE = '5f1b7a8e-3c2d-4e6f-9a1b-146000000001';

    #[Test]
    public function a_statement_id_is_a_stable_v5_uuid_in_its_own_namespace(): void
    {
        $id = DeterministicId::statement(self::USER_A, 'stmt-plaid-1');

        $this->assertTrue(Uuid::isValid($id), "'{$id}' is not a UUID");
        $fields = Uuid::fromString($id)->getFields();
        $this->assertInstanceOf(FieldsInterface::class, $fields);
        $this->assertSame(5, $fields->getVersion());
        $this->assertSame(Uuid::RFC_4122, $fields->getVariant());
        $this->assertSame(Uuid::uuid5(self::STATEMENT_NAMESPACE, self::USER_A.':stmt-plaid-1')->toString(), $id, 'the name hashed is "{userId}:{plaidStatementId}"');
        $this->assertSame($id, DeterministicId::statement(self::USER_A, 'stmt-plaid-1'), 'the same inputs give the same id');
    }

    #[Test]
    public function a_statement_id_differs_per_user_and_per_plaid_statement_id(): void
    {
        $base = DeterministicId::statement(self::USER_A, 'same-plaid-id');

        $this->assertNotSame($base, DeterministicId::statement(self::USER_B, 'same-plaid-id'));
        $this->assertNotSame($base, DeterministicId::statement(self::USER_A, 'other-plaid-id'));
    }

    #[Test]
    public function a_statement_id_never_equals_any_other_kind_of_id_for_the_same_inputs(): void
    {
        $ids = [
            'statement'              => DeterministicId::statement(self::USER_A, 'same-plaid-id'),
            'account'                => DeterministicId::account(self::USER_A, 'same-plaid-id'),
            'transaction'            => DeterministicId::transaction(self::USER_A, 'same-plaid-id'),
            'liability'              => DeterministicId::liability(self::USER_A, 'same-plaid-id'),
            'recurringStream'        => DeterministicId::recurringStream(self::USER_A, 'same-plaid-id'),
            'security'               => DeterministicId::security(self::USER_A, 'same-plaid-id'),
            'investmentAccount'      => DeterministicId::investmentAccount(self::USER_A, 'same-plaid-id'),
            'investmentTransaction'  => DeterministicId::investmentTransaction(self::USER_A, 'same-plaid-id'),
            'investmentReceipt'      => DeterministicId::investmentReceipt(self::USER_A, 'same-plaid-id'),
        ];

        $this->assertCount(9, array_unique($ids), 'no two kinds of id collide for the same user and Plaid id');
    }
}
