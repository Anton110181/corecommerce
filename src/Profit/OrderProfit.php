<?php

declare(strict_types=1);

namespace App\Profit;

/**
 * What one order earned so far (ProfitReportService::order()). Amounts are in cents of the current shop currency.
 * The revenue is without tax and after discounts; delivery is kept apart and is not part of the profit.
 * It holds the purchase cost: never show it to a buyer (storefront, e-mails, feeds).
 */
final class OrderProfit
{
    /**
     * @param int $grossRevenue revenue of the goods as sold
     * @param int $refunds revenue taken back by refunds and by a return
     * @param int $delivery delivery paid by the buyer, less what was given back of it
     * @param ?int $cogs purchase cost of the goods; null when it is not known for every line (it is not zero then)
     * @param ?string $shippedAt "2026-12-27 10:00:00"; null while the goods have not left
     * @param list<array{product_id: int, sku: string, name: string, quantity: int, revenue: int, cost: ?int}> $lines the sale, before refunds
     */
    public function __construct(
        public readonly int $orderId,
        public readonly string $currency,
        public readonly int $grossRevenue,
        public readonly int $refunds,
        public readonly int $delivery,
        public readonly ?int $cogs,
        public readonly ?string $shippedAt,
        public readonly ?string $returnedAt,
        public readonly array $lines,
    ) {
    }

    public function netRevenue(): int
    {
        return $this->grossRevenue - $this->refunds;
    }

    /** Null while the cost is not fully known. */
    public function grossProfit(): ?int
    {
        return $this->cogs === null ? null : $this->netRevenue() - $this->cogs;
    }
}
