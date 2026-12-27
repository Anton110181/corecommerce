<?php

declare(strict_types=1);

namespace App\Profit;

/** What one product earned in a period (only the sales whose cost is known), in cents of the current shop currency. */
final class ProductProfit
{
    public int $quantity = 0;
    public int $revenue = 0;
    public int $cogs = 0;

    public function __construct(public readonly int $productId, public readonly string $name)
    {
    }

    public function profit(): int
    {
        return $this->revenue - $this->cogs;
    }

    public function margin(): ?float
    {
        return $this->revenue > 0 ? round($this->profit() * 100 / $this->revenue, 1) : null;
    }
}
