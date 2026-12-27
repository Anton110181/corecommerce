<?php

declare(strict_types=1);

/**
 * The tables of the profit report: the migration runs (and runs again), costs are removed together with their owner,
 * and old orders get the date of shipment and return. Uses the database of .env, makes its own rows and removes them
 * at the end; run it on a development or test database, never on a live shop.
 *   php tests/Profit/schema.php
 */

$tree = dirname(__DIR__, 2);
require_once $tree . '/config.php';
$app = require $tree . '/bootstrap/cron.php';

use App\Database\Migrations\MigrationRunner;
use CoreCommerce\Core\Database\Connection;

const MIGRATION = '2026_12_26_000001_create_profit_tables';

$pdo = Connection::getInstance();
$t = static fn (string $table): string => Connection::getQuotedTableName($table);

$failed = 0;
$check = static function (string $name, bool $ok, string $detail = '') use (&$failed): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . ($ok || $detail === '' ? '' : '  (' . $detail . ')') . "\n";
    $failed += $ok ? 0 : 1;
};
$value = static function (string $sql, array $params = []) use ($pdo): mixed {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $result = $stmt->fetchColumn();
    $stmt->closeCursor();

    return $result;
};
$runner = MigrationRunner::default();
// Forgetting the record and applying again proves that the file is safe to run twice.
$run = static function () use ($runner, $pdo, $t): array {
    $runner->ensureTable();
    $pdo->prepare('DELETE FROM ' . $t('schema_migrations') . ' WHERE name = ?')->execute([MIGRATION]);

    return $runner->apply(MIGRATION);
};

$first = $run();
$check('the migration runs', $first['ok'], (string) $first['error']);
$second = $run();
$check('the migration runs a second time', $second['ok'], (string) $second['error']);

foreach (['variant_costs' => 'cost', 'order_item_costs' => 'unit_cost', 'expenses' => 'amount', 'orders' => 'returned_at', 'stock_movements' => 'cost_currency', 'currency_switches' => 'report_rate'] as $table => $column) {
    $check("{$table}.{$column} exists", (int) $value('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [trim($t($table), '`'), $column]) === 1);
}

$orders = [];
$order = static function (string $status, array $movements) use ($pdo, $t, &$orders): int {
    $pdo->prepare('INSERT INTO ' . $t('orders') . " (status, total, created_at, updated_at) VALUES (?, 0, '2026-01-01 10:00:00', '2026-03-01 10:00:00')")->execute([$status]);
    $id = (int) $pdo->lastInsertId();
    $orders[] = $id;

    foreach ($movements as [$type, $at]) {
        $pdo->prepare('INSERT INTO ' . $t('stock_movements') . " (variant_id, sku, type, quantity, on_hand_after, reserved_after, reference, created_at) VALUES (0, 'PNLTEST', ?, 1, 0, 0, ?, ?)")
            ->execute([$type, 'order:' . $id, $at]);
    }

    return $id;
};
$dates = static function (int $id) use ($pdo, $t): array {
    $stmt = $pdo->prepare('SELECT sold_at, returned_at, updated_at FROM ' . $t('orders') . ' WHERE id = ?');
    $stmt->execute([$id]);

    return $stmt->fetch(\PDO::FETCH_ASSOC);
};

try {
    $shipped = $order('shipped', [['sale', '2026-01-05 12:00:00']]);
    $old = $order('completed', []);
    $returned = $order('returned', [['sale', '2026-01-06 12:00:00'], ['receipt', '2026-02-07 12:00:00']]);
    $neverShipped = $order('returned', []);
    $new = $order('new', []);
    $run();

    $check('shipped order: date from the stock journal', $dates($shipped)['sold_at'] === '2026-01-05 12:00:00');
    $check('shipped order without a journal: date of the order', $dates($old)['sold_at'] === '2026-01-01 10:00:00');
    $check('returned order: both dates', $dates($returned)['sold_at'] === '2026-01-06 12:00:00' && $dates($returned)['returned_at'] === '2026-02-07 12:00:00');
    $check('returned before shipment: no dates', $dates($neverShipped)['sold_at'] === null && $dates($neverShipped)['returned_at'] === null);
    $check('new order: no date of shipment', $dates($new)['sold_at'] === null);
    $check('the date of the last change of an order is kept', $dates($shipped)['updated_at'] === '2026-03-01 10:00:00');

    $variant = (int) $value('SELECT id FROM ' . $t('product_variants') . ' v WHERE NOT EXISTS (SELECT 1 FROM ' . $t('variant_costs') . ' c WHERE c.variant_id = v.id) ORDER BY id LIMIT 1');

    if ($variant > 0) {
        $product = (int) $value('SELECT product_id FROM ' . $t('product_variants') . ' WHERE id = ?', [$variant]);
        $pdo->prepare('INSERT INTO ' . $t('order_items') . ' (order_id, product_id, variant_id, quantity, price) VALUES (?, ?, ?, 1, 10)')->execute([$new, $product, $variant]);
        $item = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO ' . $t('order_item_costs') . " (order_item_id, unit_cost, currency) VALUES (?, 7.1234, 'USD')")->execute([$item]);
        $pdo->prepare('DELETE FROM ' . $t('order_items') . ' WHERE id = ?')->execute([$item]);
        $check('the cost of an order line is deleted with the line', (int) $value('SELECT COUNT(*) FROM ' . $t('order_item_costs') . ' WHERE order_item_id = ?', [$item]) === 0);
    }
} finally {
    $pdo->exec('DELETE FROM ' . $t('stock_movements') . " WHERE sku = 'PNLTEST'");

    foreach ($orders as $id) {
        $pdo->prepare('DELETE FROM ' . $t('orders') . ' WHERE id = ?')->execute([$id]);
    }
}

echo $failed === 0 ? "All checks passed.\n" : "Failed: {$failed}\n";
exit($failed === 0 ? 0 : 1);
