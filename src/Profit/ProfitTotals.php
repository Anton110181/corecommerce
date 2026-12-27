<?php

declare(strict_types=1);

namespace App\Profit;

/**
 * Sums of one period, in cents of the current shop currency. Revenue is without tax and after discounts; delivery is kept apart.
 * Goods with an unknown purchase cost are in the revenue, but never in the profit: their cost is not zero, it is unknown.
 */
final class ProfitTotals
{
    public int $orders = 0;
    public int $returns = 0;
    public int $grossRevenue = 0;
    public int $refunds = 0;
    public int $cogs = 0;
    public int $delivery = 0;
    /** Operating expenses dated in the period. */
    public int $expenses = 0;
    /** The part of the net revenue whose goods have no known cost. */
    public int $revenueWithoutCost = 0;

    public function netRevenue(): int
    {
        return $this->grossRevenue - $this->refunds;
    }

    /** Net revenue with a known cost. */
    public function revenueWithCost(): int
    {
        return $this->netRevenue() - $this->revenueWithoutCost;
    }

    public function grossProfit(): int
    {
        return $this->revenueWithCost() - $this->cogs;
    }

    /** Gross profit less the operating expenses. */
    public function netProfit(): int
    {
        return $this->grossProfit() - $this->expenses;
    }

    /** Percent of the revenue with a known cost; null when there is none. */
    public function margin(): ?float
    {
        $base = $this->revenueWithCost();

        return $base > 0 ? round($this->grossProfit() * 100 / $base, 1) : null;
    }
}
