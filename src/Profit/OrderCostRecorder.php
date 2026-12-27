<?php

declare(strict_types=1);

namespace App\Profit;

use CoreCommerce\Core\Database\Connection;

/**
 * What the profit report needs to know about an order, written when its goods move (see OrderStatusMover, which calls this
 * inside its transaction): the date of shipment with the cost of every line at that moment, and the date of return with
 * the returned goods going back into the average cost at the cost they left with.
 */
final class OrderCostRecorder
{
    public function __construct(private CostService $costs = new CostService(), private CurrencyHistory $history = new CurrencyHistory())
    {
    }

    /** The goods have left the warehouse. Lines of a SKU with an unknown cost get no cost row. */
    public function shipped(int $orderId): void
    {
        $pdo = Connection::getInstance();
        $items = Connection::getQuotedTableName('order_items');
        $variantCosts = Connection::getQuotedTableName('variant_costs');
        $itemCosts = Connection::getQuotedTableName('order_item_costs');
        $orders = Connection::getQuotedTableName('orders');

        $pdo->prepare("INSERT INTO {$itemCosts} (order_item_id, unit_cost, currency)
                SELECT i.id, c.cost, ? FROM {$items} i JOIN {$variantCosts} c ON c.variant_id = i.variant_id WHERE i.order_id = ?
                ON DUPLICATE KEY UPDATE unit_cost = {$itemCosts}.unit_cost")
            ->execute([$this->history->currentCode(), $orderId]);
        $pdo->prepare("UPDATE {$orders} SET sold_at = COALESCE(sold_at, NOW()) WHERE id = ?")->execute([$orderId]);
    }

    /** The shipped goods came back. An order shipped before the date was recorded counts as sold when it was placed. */
    public function returned(int $orderId): void
    {
        $orders = Connection::getQuotedTableName('orders');
        Connection::getInstance()->prepare("UPDATE {$orders} SET sold_at = COALESCE(sold_at, created_at), returned_at = COALESCE(returned_at, NOW()) WHERE id = ?")
            ->execute([$orderId]);
    }

    /**
     * The cost the units of an order left with, in the current currency.
     *
     * @return array<int, string> variant id => unit cost; SKUs whose cost is unknown are not in the result
     */
    public function shippedCosts(int $orderId): array
    {
        $items = Connection::getQuotedTableName('order_items');
        $itemCosts = Connection::getQuotedTableName('order_item_costs');
        $stmt = Connection::getInstance()->prepare(
            "SELECT i.variant_id, i.quantity, c.unit_cost, c.currency, c.created_at FROM {$items} i JOIN {$itemCosts} c ON c.order_item_id = i.id WHERE i.order_id = ?"
        );
        $stmt->execute([$orderId]);
        $sums = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $cost = $this->history->toCurrent((string) $row['unit_cost'], (string) $row['currency'], (string) $row['created_at']);

            if ($cost === null) {
                continue;
            }

            // counted in 1/10000 so that the average of several lines stays exact
            $id = (int) $row['variant_id'];
            [$total, $quantity] = $sums[$id] ?? [0, 0];
            $sums[$id] = [$total + (int) round((float) $cost * 10000) * (int) $row['quantity'], $quantity + (int) $row['quantity']];
        }

        $costs = [];

        foreach ($sums as $id => [$total, $quantity]) {
            if ($quantity > 0) {
                $costs[$id] = number_format(round($total / $quantity) / 10000, CostService::DECIMALS, '.', '');
            }
        }

        return $costs;
    }

    /**
     * Returned goods are back in stock: they join the average cost, and the receipt in the stock journal shows their cost.
     * Call inside the transaction that holds the lock of the SKU.
     *
     * @param int $onHandBefore the quantity in stock before the goods came back
     */
    public function restocked(int $orderId, int $variantId, int $onHandBefore, int $quantity, string $unitCost): void
    {
        $this->costs->receive($variantId, $onHandBefore, $quantity, $unitCost);

        $movements = Connection::getQuotedTableName('stock_movements');
        Connection::getInstance()->prepare("UPDATE {$movements} SET unit_cost = ?, cost_currency = ? WHERE reference = ? AND variant_id = ? AND type = 'receipt'")
            ->execute([$unitCost, $this->history->currentCode(), 'order:' . $orderId, $variantId]);
    }
}
