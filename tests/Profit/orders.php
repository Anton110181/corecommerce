<?php

declare(strict_types=1);

/**
 * What an order leaves for the profit report: dates of shipment and return, the cost of its lines at shipment,
 * returned goods going back into the average cost, and the conversion through currency switches.
 * Uses the database of .env, makes its own rows (names and codes that start with PNLORD) and removes them at the end;
 * run it on a development or test database, never on a live shop.
 *   php tests/Profit/orders.php
 */

$tree = dirname(__DIR__, 2);
require_once $tree . '/config.php';
$app = require $tree . '/bootstrap/cron.php';

use App\Inventory\InventoryProviderInterface;
use App\Models\Product;
use App\Orders\OrderStatusMover;
use App\Profit\CostService;
use App\Profit\CurrencyHistory;
use App\Services\OrderService;
use App\Services\ProductService;
use App\Services\StockService;
use CoreCommerce\Core\Database\Connection;
use CoreCommerce\Core\TransactionManager;

$pdo = Connection::getInstance();
$t = static fn (string $table): string => Connection::getQuotedTableName($table);

$failed = 0;
$check = static function (string $name, bool $ok, string $detail = '') use (&$failed): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . ($ok || $detail === '' ? '' : '  (' . $detail . ')') . "\n";
    $failed += $ok ? 0 : 1;
};

$app->getContainer()->singleton(App\Services\MediaSettingsService::class, fn ($c) => new App\Services\MediaSettingsService($c->make(App\Services\SettingsService::class), PUBLIC_PATH . DIRECTORY_SEPARATOR . 'uploads'));
$products = $app->make(ProductService::class);
$stock = $app->make(StockService::class);
$costs = $app->make(CostService::class);
$history = $app->make(CurrencyHistory::class);
$orders = $app->make(OrderService::class);
$inventory = $app->make(InventoryProviderInterface::class);
$mover = $app->make(OrderStatusMover::class);
$currency = $history->currentCode();

$brandId = (int) $pdo->query('SELECT id FROM ' . $t('brands') . ' ORDER BY id LIMIT 1')->fetchColumn();
$ownBrand = $brandId === 0;

if ($ownBrand) {
    $pdo->exec('INSERT INTO ' . $t('brands') . " (name, slug) VALUES ('PNLORD', 'pnlord')");
    $brandId = (int) $pdo->lastInsertId();
}

$productIds = [];
$orderIds = [];

$product = static function (string $sku) use ($products, $pdo, $t, $brandId, &$productIds): array {
    $result = $products->save(['name' => $sku, 'brand_id' => (string) $brandId, 'price' => '200', 'stock' => '0', 'sku' => $sku, 'cost' => '']);
    $id = (int) $result['product']->id;
    $productIds[] = $id;
    $stmt = $pdo->prepare('SELECT id FROM ' . $t('product_variants') . ' WHERE product_id = ?');
    $stmt->execute([$id]);

    return ['product_id' => $id, 'variant_id' => (int) $stmt->fetchColumn(), 'sku' => $sku];
};
$receive = static fn (string $sku, string $quantity, string $cost) => $stock->adjust(['sku' => $sku, 'type' => 'add', 'quantity' => $quantity, 'cost' => $cost], null);

// an order with its goods reserved, as the checkout makes it
$order = static function (array $lines) use ($orders, $inventory, $currency, &$orderIds): int {
    return (int) TransactionManager::transaction(function () use ($lines, $orders, $inventory, $currency, &$orderIds): int {
        $items = array_map(fn (array $l): array => ['product_id' => $l[0]['product_id'], 'variant_id' => $l[0]['variant_id'], 'sku' => $l[0]['sku'], 'name' => $l[0]['sku'], 'options' => [], 'quantity' => $l[1], 'price_cents' => 20000], $lines);
        $total = array_sum(array_map(fn (array $i): int => $i['quantity'] * $i['price_cents'], $items));
        $id = $orders->create([
            'user_id' => null, 'currency' => $currency, 'customer_name' => 'PNLORD', 'customer_email' => '', 'customer_phone' => '', 'country' => null, 'region' => null,
            'shipping_address' => '', 'subtotal_cents' => $total, 'delivery_cents' => 0, 'total_cents' => $total, 'delivery_method_name' => 'PNLORD', 'payment_method_id' => null,
            'payment_method_name' => 'PNLORD', 'lines' => [], 'prices_include_tax' => false, 'comment' => '', 'locale' => 'en',
        ], $items);

        foreach ($items as $item) {
            $inventory->reserve($item['variant_id'], $item['quantity'], 'PNLORD', null, 'order:' . $id);
        }

        $orderIds[] = $id;

        return $id;
    });
};
$move = static function (int $id, string $from, string $to) use ($mover, $pdo, $t): void {
    TransactionManager::transaction(function () use ($mover, $pdo, $t, $id, $from, $to): void {
        $stmt = $pdo->prepare('SELECT variant_id, quantity FROM ' . $t('order_items') . ' WHERE order_id = ? ORDER BY id');
        $stmt->execute([$id]);
        $mover->move($id, $from, $to, array_map(fn (array $r): array => ['variant_id' => (int) $r['variant_id'], 'quantity' => (int) $r['quantity']], $stmt->fetchAll(\PDO::FETCH_ASSOC)), null);
    });
};
$dates = static function (int $id) use ($pdo, $t): array {
    $stmt = $pdo->prepare('SELECT sold_at, returned_at FROM ' . $t('orders') . ' WHERE id = ?');
    $stmt->execute([$id]);

    return $stmt->fetch(\PDO::FETCH_ASSOC);
};
$lineCosts = static function (int $id) use ($pdo, $t): array {
    $stmt = $pdo->prepare('SELECT i.variant_id, c.unit_cost FROM ' . $t('order_item_costs') . ' c JOIN ' . $t('order_items') . ' i ON i.id = c.order_item_id WHERE i.order_id = ?');
    $stmt->execute([$id]);

    return $stmt->fetchAll(\PDO::FETCH_KEY_PAIR);
};

try {
    $known = $product('PNLORD-1');
    $unknown = $product('PNLORD-2');
    $receive('PNLORD-1', '10', '100');
    $receive('PNLORD-2', '10', '');

    $first = $order([[$known, 4], [$unknown, 1]]);
    $check('a new order has no dates', $dates($first) === ['sold_at' => null, 'returned_at' => null]);

    $move($first, 'new', 'shipped');
    $check('shipment sets the date of sale', $dates($first)['sold_at'] !== null && $dates($first)['returned_at'] === null);
    $check('the line keeps the cost; an unknown cost gives no row', $lineCosts($first) === [$known['variant_id'] => '100.0000'], json_encode($lineCosts($first)));

    $receive('PNLORD-1', '6', '160');   // 6 in stock at 100 + 6 at 160
    $check('a later receipt changes the average', $costs->get($known['variant_id']) === '130.0000', (string) $costs->get($known['variant_id']));

    $pdo->exec('UPDATE ' . $t('orders') . " SET sold_at = '2026-01-15 10:00:00' WHERE id = {$first}");
    $move($first, 'shipped', 'delivered');
    $check('delivery keeps the date and the cost of the sale', $dates($first)['sold_at'] === '2026-01-15 10:00:00' && $lineCosts($first) === [$known['variant_id'] => '100.0000']);

    $move($first, 'delivered', 'returned');
    $check('return sets its own date', $dates($first)['returned_at'] !== null && $dates($first)['sold_at'] === '2026-01-15 10:00:00');
    $check('returned goods join the average at their cost: (12 x 130 + 4 x 100) / 16', $costs->get($known['variant_id']) === '122.5000', (string) $costs->get($known['variant_id']));
    $check('a SKU with an unknown cost stays unknown', $costs->get($unknown['variant_id']) === null);
    $movement = $pdo->query('SELECT unit_cost, cost_currency FROM ' . $t('stock_movements') . " WHERE reference = 'order:{$first}' AND type = 'receipt' AND sku = 'PNLORD-1'")->fetch(\PDO::FETCH_ASSOC);
    $check('the journal shows the cost of the returned goods', $movement['unit_cost'] === '100.0000' && $movement['cost_currency'] === $currency);

    $cancelled = $order([[$known, 1]]);
    $move($cancelled, 'new', 'cancelled');
    $check('a cancelled order is neither sold nor returned', $dates($cancelled) === ['sold_at' => null, 'returned_at' => null] && $lineCosts($cancelled) === []);

    $counter = $order([[$known, 1]]);
    $move($counter, 'new', 'completed');
    $check('a sale straight to "completed" is recorded too', $dates($counter)['sold_at'] !== null && $lineCosts($counter) === [$known['variant_id'] => '122.5000']);

    // shipped before this data was recorded
    $old = $order([[$known, 1]]);
    $move($old, 'new', 'shipped');
    $pdo->exec('UPDATE ' . $t('orders') . " SET sold_at = NULL WHERE id = {$old}");
    $pdo->exec('DELETE c FROM ' . $t('order_item_costs') . ' c JOIN ' . $t('order_items') . " i ON i.id = c.order_item_id WHERE i.order_id = {$old}");
    $move($old, 'shipped', 'returned');
    $check('an old order without a cost leaves the average alone', $costs->get($known['variant_id']) === '122.5000' && $dates($old)['sold_at'] !== null);

    $switch = $pdo->prepare('INSERT INTO ' . $t('currency_switches') . ' (from_code, to_code, mode, rate, report_rate, source_url, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $switch->execute(['ZZA', 'ZZB', 'manual', '2', null, 'PNLORD', '2030-01-01 00:00:00']);
    $switch->execute(['ZZB', $currency, 'relabel', null, null, 'PNLORD', '2030-01-02 00:00:00']);
    $check('a switch without a rate makes the amount unknown', $history->toCurrent('10', 'ZZA', '2029-01-01 00:00:00') === null);
    $pdo->exec('UPDATE ' . $t('currency_switches') . " SET report_rate = 0.25 WHERE source_url = 'PNLORD' AND mode = 'relabel'");
    $check('the rates of the chain are applied: 10 x 2 x 0.25', $history->toCurrent('10', 'ZZA', '2029-01-01 00:00:00') === '5.0000', (string) $history->toCurrent('10', 'ZZA', '2029-01-01 00:00:00'));
    $check('the current currency stays as it is', $history->toCurrent('10.0000', $currency, '2029-01-01 00:00:00') === '10.0000');
    $check('an unrelated currency is unknown', $history->toCurrent('10', 'ZZX', '2029-01-01 00:00:00') === null);
} finally {
    $pdo->exec('DELETE FROM ' . $t('currency_switches') . " WHERE source_url = 'PNLORD'");

    foreach ($orderIds as $id) {
        $pdo->exec('DELETE FROM ' . $t('orders') . " WHERE id = {$id}");
    }

    $pdo->exec('DELETE FROM ' . $t('stock_movements') . " WHERE sku LIKE 'PNLORD-%'");

    foreach ($productIds as $id) {
        Product::find($id)?->delete();
    }

    if ($ownBrand) {
        $pdo->exec('DELETE FROM ' . $t('brands') . " WHERE name = 'PNLORD'");
    }
}

echo $failed === 0 ? "All checks passed.\n" : "Failed: {$failed}\n";
exit($failed === 0 ? 0 : 1);
