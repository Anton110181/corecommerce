<?php

declare(strict_types=1);

namespace App\Profit;

/** The answer of ProfitReportService. */
final class ProfitReport
{
    /**
     * @param array<string, ProfitTotals> $series "2026-12-27" or "2026-12" => sums, every day or month of the period, in order
     * @param array<int, ProductProfit> $products product id => what it earned
     * @param array<string, int> $unconverted currency => orders left out because no rate to the current currency is known
     * @param array<string, int> $expenses category => cents of the period, the biggest first
     * @param array<string, int> $unconvertedExpenses currency => expenses left out for the same reason
     */
    public function __construct(
        public readonly string $currency,
        public readonly ProfitTotals $totals,
        public readonly array $series,
        public readonly array $products,
        public readonly array $unconverted,
        public readonly array $expenses = [],
        public readonly array $unconvertedExpenses = [],
    ) {
    }

    /** @return ProductProfit[] the products that earned the most */
    public function topProducts(int $limit = 10): array
    {
        $rows = array_values(array_filter($this->products, fn (ProductProfit $p): bool => $p->profit() > 0));
        usort($rows, fn (ProductProfit $a, ProductProfit $b): int => [$b->profit(), $a->productId] <=> [$a->profit(), $b->productId]);

        return array_slice($rows, 0, $limit);
    }

    /** @return ProductProfit[] the products sold at a loss, the biggest loss first */
    public function lossProducts(int $limit = 10): array
    {
        $rows = array_values(array_filter($this->products, fn (ProductProfit $p): bool => $p->profit() < 0));
        usort($rows, fn (ProductProfit $a, ProductProfit $b): int => [$a->profit(), $a->productId] <=> [$b->profit(), $b->productId]);

        return array_slice($rows, 0, $limit);
    }
}
