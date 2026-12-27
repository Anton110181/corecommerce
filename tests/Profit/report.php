<?php

declare(strict_types=1);

/**
 * The profit report: discounts, tax, refunds, returns, unknown costs, currencies, the series and the products.
 * Its orders are dated 2035, apart from anything the shop has sold. Uses the database of .env, makes its own rows
 * (names and codes that start with PNLREP) and removes them at the end; never run it on a live shop.
 *   php tests/Profit/report.php
 */

$tree = dirname(__DIR__, 2);
require_once $tree . '/config.php';
$app = require $tree . '/bootstrap/cron.php';

use App\Models\Product;
use App\Profit\ExpenseService;
use App\Profit\ProfitReportService;
use App\Services\ProductService;
use CoreCommerce\Core\Database\Connection;

$pdo = Connection::getInstance();
$t = static fn (string $table): string => Connection::getQuotedTableName($table);

$failed = 0;
$check = static function (string $name, mixed $expected, mixed $actual) use (&$failed): void {
    $ok = $expected === $actual;
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . ($ok ? '' : '  (expected ' . json_encode($expected) . ', got ' . json_encode($actual) . ')') . "\n";
    $failed += $ok ? 0 : 1;
};

$app->getContainer()->singleton(App\Services\MediaSettingsService::class, fn ($c) => new App\Services\MediaSettingsService($c->make(App\Services\SettingsService::class), PUBLIC_PATH . DIRECTORY_SEPARATOR . 'uploads'));
$products = $app->make(ProductService::class);
$currency = $app->make(App\Profit\CurrencyHistory::class)->currentCode();
// the factor cache of a service lives as long as the service: a new one for every report
$report = static fn (string $from, string $to, string $step = 'day') => (new ProfitReportService())->report(new DateTimeImmutable($from), new DateTimeImmutable($to), $step);

$brandId = (int) $pdo->query('SELECT id FROM ' . $t('brands') . ' ORDER BY id LIMIT 1')->fetchColumn();
$ownBrand = $brandId === 0;

if ($ownBrand) {
    $pdo->exec('INSERT INTO ' . $t('brands') . " (name, slug) VALUES ('PNLREP', 'pnlrep')");
    $brandId = (int) $pdo->lastInsertId();
}

$made = [];
$orderIds = [];
$product = static function (string $sku) use ($products, $pdo, $t, $brandId, &$made): array {
    $id = (int) $products->save(['name' => $sku, 'brand_id' => (string) $brandId, 'price' => '100', 'stock' => '0', 'sku' => $sku, 'cost' => ''])['product']->id;
    $made[] = $id;
    $stmt = $pdo->prepare('SELECT id FROM ' . $t('product_variants') . ' WHERE product_id = ?');
    $stmt->execute([$id]);

    return ['product_id' => $id, 'variant_id' => (int) $stmt->fetchColumn(), 'name' => $sku];
};

/** @param array<int, array{0: array, 1: int, 2: string, 3: ?string}> $lines product, quantity, price, cost */
$order = static function (array $o, array $lines) use ($pdo, $t, $currency, &$orderIds): int {
    $pdo->prepare('INSERT INTO ' . $t('orders') . ' (status, total, currency, customer_name, delivery_cost, lines_json, created_at, sold_at, returned_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([isset($o['returned']) ? 'returned' : 'shipped', $o['total'], $o['currency'] ?? $currency, 'PNLREP', $o['delivery'] ?? '0', json_encode($o['adjust'] ?? []), $o['sold'] ?? '2035-03-01 09:00:00', array_key_exists('sold', $o) ? $o['sold'] : '2035-03-01 09:00:00', $o['returned'] ?? null]);
    $id = (int) $pdo->lastInsertId();
    $orderIds[] = $id;

    foreach ($lines as [$p, $quantity, $price, $cost]) {
        $pdo->prepare('INSERT INTO ' . $t('order_items') . ' (order_id, product_id, variant_id, sku, name, quantity, price, line_total) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$id, $p['product_id'], $p['variant_id'], $p['name'], $p['name'], $quantity, $price, number_format($quantity * (float) $price, 2, '.', '')]);

        if ($cost !== null) {
            $pdo->prepare('INSERT INTO ' . $t('order_item_costs') . ' (order_item_id, unit_cost, currency, created_at) VALUES (?, ?, ?, ?)')
                ->execute([(int) $pdo->lastInsertId(), $cost, $o['currency'] ?? $currency, '2035-03-01 09:00:00']);
        }
    }

    return $id;
};
$refund = static function (int $orderId, string $amount, string $at) use ($pdo, $t, $currency): void {
    $pdo->prepare('INSERT INTO ' . $t('payments') . " (order_id, gateway, reference, amount, currency, status) VALUES (?, 'offline', ?, ?, ?, 'paid')")
        ->execute([$orderId, 'PNLREP-' . bin2hex(random_bytes(6)), $amount, $currency]);
    $pdo->prepare('INSERT INTO ' . $t('payment_refunds') . ' (payment_id, amount, currency, created_at) VALUES (?, ?, ?, ?)')->execute([(int) $pdo->lastInsertId(), $amount, $currency, $at]);
};

try {
    $a = $product('PNLREP-A');
    $b = $product('PNLREP-B');

    // goods 300 (A 2x100 cost 60, B 1x100 cost 130), a cart discount of 30, a surcharge of 9, included tax of 45, delivery 20
    $first = $order(['total' => '299.00', 'delivery' => '20.00', 'adjust' => [
        ['type' => 'discount', 'cents' => -3000, 'included' => false], ['type' => 'fee', 'cents' => 900, 'included' => false], ['type' => 'tax', 'cents' => 4500, 'included' => true],
    ]], [[$a, 2, '100.00', '60'], [$b, 1, '100.00', '130']]);

    $r = $report('2035-03-01', '2035-03-31');
    $check('revenue: 300 - 30 + 9 - 45', 23400, $r->totals->grossRevenue);
    $check('cost of goods sold', 25000, $r->totals->cogs);
    $check('gross profit', -1600, $r->totals->grossProfit());
    $check('delivery is apart', 2000, $r->totals->delivery);
    $check('the discount is shared by the lines: A', [15600, 12000], [$r->products[$a['product_id']]->revenue, $r->products[$a['product_id']]->cogs]);
    $check('a loss-making product is listed', [$b['name']], array_map(fn ($p) => $p->name, $r->lossProducts()));
    $check('a profitable product is listed', [$a['name']], array_map(fn ($p) => $p->name, $r->topProducts()));
    $check('every day of the period is in the series', 31, count($r->series));
    $check('the sale is on the day of shipment', 23400, $r->series['2035-03-01']->grossRevenue);

    // a discount that fell on one line only
    $order(['total' => '150.00', 'sold' => '2035-04-10 12:00:00', 'adjust' => [['type' => 'discount', 'cents' => -5000, 'included' => false, 'lines' => [1 => 5000]]]], [[$a, 1, '100.00', '60'], [$b, 1, '100.00', '30']]);
    $r = $report('2035-04-01', '2035-04-30');
    $check('a discount of one line lowers only that line', [10000, 5000], [$r->products[$a['product_id']]->revenue, $r->products[$b['product_id']]->revenue]);

    // unknown cost
    $order(['total' => '100.00', 'sold' => '2035-05-05 12:00:00'], [[$a, 1, '100.00', null]]);
    $r = $report('2035-05-01', '2035-05-31');
    $check('an unknown cost is not zero: revenue apart, no profit', [10000, 10000, 0, 0], [$r->totals->grossRevenue, $r->totals->revenueWithoutCost, $r->totals->grossProfit(), count($r->products)]);

    // part of the money back in the next month, then the goods come back a month later
    $second = $order(['total' => '120.00', 'delivery' => '20.00', 'sold' => '2035-06-10 12:00:00', 'returned' => '2035-08-02 12:00:00'], [[$a, 1, '100.00', '60']]);
    $refund($second, '30.00', '2035-07-03 10:00:00');
    $june = $report('2035-06-01', '2035-06-30');
    $july = $report('2035-07-01', '2035-07-31');
    $august = $report('2035-08-01', '2035-08-31');
    $check('June has the sale', [10000, 0, 6000, 4000], [$june->totals->grossRevenue, $june->totals->refunds, $june->totals->cogs, $june->totals->grossProfit()]);
    $check('July has the refund: a quarter of the order, the cost stays', [0, 2500, 0, -500], [$july->totals->grossRevenue, $july->totals->refunds, $july->totals->cogs, $july->totals->delivery]);
    $check('August has the return: what was left, and the cost', [7500, -6000, -1500, -1500, 1], [$august->totals->refunds, $august->totals->cogs, $august->totals->grossProfit(), $august->totals->delivery, $august->totals->returns]);
    $all = $report('2035-06-01', '2035-08-31', 'month');
    $check('together nothing is left', [0, 0, 0], [$all->totals->netRevenue(), $all->totals->grossProfit(), $all->totals->delivery]);
    $check('the series by month', ['2035-06', '2035-07', '2035-08'], array_keys($all->series));
    $refund($second, '90.00', '2035-08-20 10:00:00');
    $check('money given back after the return is not counted again', 7500, $report('2035-08-01', '2035-08-31')->totals->refunds);

    $cancelled = $order(['total' => '100.00', 'sold' => null], [[$a, 1, '100.00', '60']]);
    $refund($cancelled, '100.00', '2035-09-02 10:00:00');
    $check('an order that was never shipped is not in the report', 0, $report('2035-09-01', '2035-09-30')->totals->refunds);

    $order(['total' => '100.00', 'sold' => '2035-10-01 12:00:00', 'currency' => 'ZZA'], [[$a, 1, '100.00', '60']]);
    $r = $report('2035-10-01', '2035-10-31');
    $check('without a rate the order is counted apart', [['ZZA' => 1], 0], [$r->unconverted, $r->totals->grossRevenue]);
    $pdo->prepare('INSERT INTO ' . $t('currency_switches') . " (from_code, to_code, mode, rate, source_url, created_at) VALUES ('ZZA', ?, 'manual', 0.5, 'PNLREP', '2035-11-01 00:00:00')")->execute([$currency]);
    $r = $report('2035-10-01', '2035-10-31');
    $check('with a rate revenue and cost are converted', [5000, 3000], [$r->totals->grossRevenue, $r->totals->cogs]);

    // operating expenses lower the gross profit to the net profit
    $expenses = $app->make(ExpenseService::class);
    $today = new DateTimeImmutable('2035-12-31');
    $add = static fn (array $o) => $expenses->add($o + ['spent_on' => '2035-03-15', 'category' => 'PNLREP rent', 'amount' => '50', 'comment' => ''], null, $today)['errors'];
    $check('wrong expenses are refused', ['spent_on' => 'error_expense_date', 'category' => 'error_expense_category', 'amount' => 'error_expense_amount'], $add(['spent_on' => '2036-01-01', 'category' => ' ', 'amount' => '-5']));
    $check('expenses are saved, with a decimal comma too', [[], [], []], [$add(['amount' => '40']), $add(['amount' => '10,50']), $add(['category' => 'PNLREP ads', 'amount' => '100', 'spent_on' => '2035-03-31'])]);
    $r = $report('2035-03-01', '2035-03-31');
    $check('net profit = gross profit - expenses', [-1600, 15050, -16650], [$r->totals->grossProfit(), $r->totals->expenses, $r->totals->netProfit()]);
    $check('by category, the biggest first', ['PNLREP ads' => 10000, 'PNLREP rent' => 5050], $r->expenses);
    $check('an expense is in the series on its date', 5050, $r->series['2035-03-15']->expenses);
    $check('one can be deleted', true, $expenses->delete($expenses->between(new DateTimeImmutable('2035-03-31'), new DateTimeImmutable('2035-03-31'))[0]['id']));
    $check('and is gone from the report', 5050, $report('2035-03-01', '2035-03-31')->totals->expenses);
} finally {
    $pdo->exec('DELETE FROM ' . $t('expenses') . " WHERE category LIKE 'PNLREP%'");
    $pdo->exec('DELETE FROM ' . $t('currency_switches') . " WHERE source_url = 'PNLREP'");

    foreach ($orderIds as $id) {
        $pdo->exec('DELETE FROM ' . $t('orders') . " WHERE id = {$id}");
    }

    foreach ($made as $id) {
        Product::find($id)?->delete();
    }

    if ($ownBrand) {
        $pdo->exec('DELETE FROM ' . $t('brands') . " WHERE name = 'PNLREP'");
    }
}

echo $failed === 0 ? "All checks passed.\n" : "Failed: {$failed}\n";
exit($failed === 0 ? 0 : 1);
