<?php

declare(strict_types=1);

/**
 * Server-side authorization policies for protected application endpoints.
 * Client-side visibility checks must never replace these checks.
 */
final class Authorization
{
    /** @return array<string, mixed> */
    public static function requireOwner(): array
    {
        return Auth::requireRole('Owner');
    }

    /** @return array<string, mixed> */
    public static function requireEmployee(): array
    {
        return Auth::requireRole('Employee');
    }

    /**
     * Product selling prices, product production-cost components, and labor
     * rates are Owner-only master financial data.
     *
     * @return array<string, mixed>
     */
    public static function requireMasterFinancialEditor(): array
    {
        return self::requireOwner();
    }

    /**
     * Only an Owner may approve or reject order price/discount adjustments.
     * Employee request submission is a separate future application operation.
     *
     * @return array<string, mixed>
     */
    public static function requirePriceAdjustmentReviewer(): array
    {
        return self::requireOwner();
    }
}
