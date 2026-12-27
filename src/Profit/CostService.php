<?php

declare(strict_types=1);

namespace App\Profit;

use CoreCommerce\Core\Database\Connection;

/**
 * Purchase cost of one unit of a SKU (table variant_costs): the weighted average of what was paid for the goods.
 * No row = the cost is unknown, which is not the same as a cost of 0. Amounts are decimal strings in the shop currency.
 * The table is read by the admin panel only: costs must never reach the storefront, feeds or letters.
 */
final class CostService
{
    public const DECIMALS = 4;

    /** What a cost typed by a person may look like ("12", "12,5", "106.6667"). */
    public static function isValid(string $cost): bool
    {
        return preg_match('/^\d{1,10}(?:[.,]\d{1,4})?$/', $cost) === 1;
    }

    /** "106.6667" stays, "110.0000" -> "110.00": at least two decimals, no useless zeros after them. */
    public static function display(?string $cost): string
    {
        if ($cost === null || $cost === '') {
            return '';
        }

        [$whole, $fraction] = array_pad(explode('.', $cost, 2), 2, '');

        return $whole . '.' . str_pad(rtrim($fraction, '0'), 2, '0');
    }

    public function get(int $variantId): ?string
    {
        return $this->forVariants([$variantId])[$variantId] ?? null;
    }

    /**
     * @param int[] $variantIds
     * @return array<int, string> variant id => cost; SKUs with an unknown cost are not in the result
     */
    public function forVariants(array $variantIds): array
    {
        if ($variantIds === []) {
            return [];
        }

        $table = Connection::getQuotedTableName('variant_costs');
        $stmt = Connection::getInstance()->prepare("SELECT variant_id, cost FROM {$table} WHERE variant_id IN (" . implode(',', array_fill(0, count($variantIds), '?')) . ')');
        $stmt->execute(array_values($variantIds));
        $costs = [];

        foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as [$id, $cost]) {
            $costs[(int) $id] = (string) $cost;
        }

        return $costs;
    }

    /** Sets the cost by hand; null = unknown. */
    public function set(int $variantId, ?string $cost): void
    {
        $table = Connection::getQuotedTableName('variant_costs');
        $pdo = Connection::getInstance();

        if ($cost === null || $cost === '') {
            $pdo->prepare("DELETE FROM {$table} WHERE variant_id = ?")->execute([$variantId]);

            return;
        }

        $pdo->prepare("INSERT INTO {$table} (variant_id, cost) VALUES (?, ?) ON DUPLICATE KEY UPDATE cost = VALUES(cost)")
            ->execute([$variantId, str_replace(',', '.', $cost)]);
    }

    /**
     * Goods were bought: the new average of the goods in stock. Call inside the transaction that holds the lock of the SKU.
     * Without goods in stock, or with an unknown old cost, the price of this purchase becomes the cost.
     *
     * @param int $onHandBefore the quantity in stock before the receipt
     */
    public function receive(int $variantId, int $onHandBefore, int $quantity, string $unitCost): void
    {
        if ($quantity < 1) {
            return;
        }

        if ($onHandBefore < 1 || $this->get($variantId) === null) {
            $this->set($variantId, $unitCost);

            return;
        }

        // the database does the arithmetic in exact decimals
        $table = Connection::getQuotedTableName('variant_costs');
        Connection::getInstance()->prepare("UPDATE {$table} SET cost = ROUND((cost * ? + ? * ?) / ?, 4) WHERE variant_id = ?")
            ->execute([$onHandBefore, str_replace(',', '.', $unitCost), $quantity, $onHandBefore + $quantity, $variantId]);
    }
}
