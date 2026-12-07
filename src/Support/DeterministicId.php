<?php

namespace ClarionApp\PlaidIntegration\Support;

use Ramsey\Uuid\Uuid;

/**
 * Deterministic UUIDv5 ids for accounts, transactions and institutions (research R3).
 *
 * If a database transaction rolls back after some rows were already published
 * to the bridge, the retry republishes the same ids, which peers apply as
 * UPDATEs instead of inserting duplicates. The name hashed is
 * "{userId}:{plaidId}" (data-model.md).
 */
final class DeterministicId
{
    /** Fixed namespaces. Never change them: every stored id depends on them. */
    public const TRANSACTION_NAMESPACE = '5f1b7a8e-3c2d-4e6f-9a1b-137000000001';
    public const ACCOUNT_NAMESPACE = '5f1b7a8e-3c2d-4e6f-9a1b-137000000002';
    public const INSTITUTION_NAMESPACE = '5f1b7a8e-3c2d-4e6f-9a1b-140000000001';
    public const INSTITUTION_LOGO_NAMESPACE = '5f1b7a8e-3c2d-4e6f-9a1b-141000000001';
    public const RECURRING_STREAM_NAMESPACE = '5f1b7a8e-3c2d-4e6f-9a1b-143000000001';
    public const LIABILITY_NAMESPACE = '5f1b7a8e-3c2d-4e6f-9a1b-144000000001';
    public const SECURITY_NAMESPACE = '5f1b7a8e-3c2d-4e6f-9a1b-145000000001';
    public const INVESTMENT_ACCOUNT_NAMESPACE = '5f1b7a8e-3c2d-4e6f-9a1b-145000000002';
    public const INVESTMENT_TRANSACTION_NAMESPACE = '5f1b7a8e-3c2d-4e6f-9a1b-145000000003';
    public const INVESTMENT_RECEIPT_NAMESPACE = '5f1b7a8e-3c2d-4e6f-9a1b-145000000004';
    public const STATEMENT_NAMESPACE = '5f1b7a8e-3c2d-4e6f-9a1b-146000000001';

    public static function transaction(string $userId, string $plaidTransactionId): string
    {
        return Uuid::uuid5(self::TRANSACTION_NAMESPACE, $userId.':'.$plaidTransactionId)->toString();
    }

    public static function institution(string $userId, string $institutionId): string
    {
        return Uuid::uuid5(self::INSTITUTION_NAMESPACE, $userId.':'.$institutionId)->toString();
    }

    public static function institutionLogo(string $userId, string $institutionId): string
    {
        return Uuid::uuid5(self::INSTITUTION_LOGO_NAMESPACE, $userId.':'.$institutionId)->toString();
    }

    public static function account(string $userId, string $plaidAccountId): string
    {
        return Uuid::uuid5(self::ACCOUNT_NAMESPACE, $userId.':'.$plaidAccountId)->toString();
    }

    public static function recurringStream(string $userId, string $plaidStreamId): string
    {
        return Uuid::uuid5(self::RECURRING_STREAM_NAMESPACE, $userId.':'.$plaidStreamId)->toString();
    }

    public static function liability(string $userId, string $plaidAccountId): string
    {
        return Uuid::uuid5(self::LIABILITY_NAMESPACE, $userId.':'.$plaidAccountId)->toString();
    }

    public static function security(string $userId, string $plaidSecurityId): string
    {
        return Uuid::uuid5(self::SECURITY_NAMESPACE, $userId.':'.$plaidSecurityId)->toString();
    }

    public static function investmentAccount(string $userId, string $plaidAccountId): string
    {
        return Uuid::uuid5(self::INVESTMENT_ACCOUNT_NAMESPACE, $userId.':'.$plaidAccountId)->toString();
    }

    public static function investmentTransaction(string $userId, string $plaidInvestmentTransactionId): string
    {
        return Uuid::uuid5(self::INVESTMENT_TRANSACTION_NAMESPACE, $userId.':'.$plaidInvestmentTransactionId)->toString();
    }

    public static function investmentReceipt(string $userId, string $plaidAccountId): string
    {
        return Uuid::uuid5(self::INVESTMENT_RECEIPT_NAMESPACE, $userId.':'.$plaidAccountId)->toString();
    }

    public static function statement(string $userId, string $plaidStatementId): string
    {
        return Uuid::uuid5(self::STATEMENT_NAMESPACE, $userId.':'.$plaidStatementId)->toString();
    }
}
