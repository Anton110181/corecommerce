<?php

declare(strict_types=1);

/**
 * What plugins learn about money: the "payment.paid" event (once per payment), the same news for the accounting driver,
 * and the figures of one order (ProfitReportService::order()).
 * Uses the database of .env, makes its own rows (names and codes that start with PNLEVT) and removes them at the end;
 * run it on a development or test database, never on a live shop.
 *   php tests/Profit/events.php
 */

$tree = dirname(__DIR__, 2);
require_once $tree . '/config.php';
$app = require $tree . '/bootstrap/cron.php';

use App\Accounting\AccountingDriverRegistry;
use App\Accounting\AccountingEvent;
use App\Accounting\AccountingProviderInterface;
use App\Accounting\AccountingRelay;
use App\Inventory\InventoryProviderInterface;
use App\Models\Product;
use App\Orders\OrderStatusMover;
use App\Payment\Dto\PaymentNotification;
use App\Payment\PaymentService;
use App\Profit\CostService;
use App\Profit\CurrencyHistory;
use App\Profit\ProfitReportService;
use App\Services\OrderService;
use App\Services\ProductService;
use App\Services\StockService;
use App\Support\Queue\JobRegistry;
use App\Support\Queue\QueueInterface;
use CoreCommerce\Core\Database\Connection;
use CoreCommerce\Core\Hooks\HookService;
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
    $pdo->exec('INSERT INTO ' . $t('brands') . " (name, slug) VALUES ('PNLEVT', 'pnlevt')");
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
            'user_id' => null, 'currency' => $currency, 'customer_name' => 'PNLEVT', 'customer_email' => '', 'customer_phone' => '', 'country' => null, 'region' => null,
            'shipping_address' => '', 'subtotal_cents' => $total, 'delivery_cents' => 0, 'total_cents' => $total, 'delivery_method_name' => 'PNLEVT', 'payment_method_id' => null,
            'payment_method_name' => 'PNLEVT', 'lines' => [], 'prices_include_tax' => false, 'comment' => '', 'locale' => 'en',
        ], $items);

        foreach ($items as $item) {
            $inventory->reserve($item['variant_id'], $item['quantity'], 'PNLEVT', null, 'order:' . $id);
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
    $known = $product('PNLEVT-1');
    $unknown = $product('PNLEVT-2');
    $receive('PNLEVT-1', '10', '100');
    $receive('PNLEVT-2', '10', '');

    $hooks = $app->make(HookService::class);
    $paid = [];
    $hooks->add('payment.paid', function (array $payment) use (&$paid): void {
        $paid[] = $payment;
    });

    // the accounting relay, with its own driver and a queue that only keeps what it is given
    $registry = new AccountingDriverRegistry(static fn (): string => 'pnlevt');
    $registry->register('pnlevt', static fn (): AccountingProviderInterface => new class () implements AccountingProviderInterface {
        public function driver(): string
        {
            return 'pnlevt';
        }

        public function capabilities(): array
        {
            return [];
        }

        public function handle(AccountingEvent $event): void
        {
        }
    });
    $queue = new class () implements QueueInterface {
        public array $jobs = [];

        public function push(string $type, array $payload, int $delaySeconds = 0, int $maxAttempts = 5): int
        {
            $this->jobs[] = $payload;

            return count($this->jobs);
        }
    };
    AccountingRelay::register($registry, $hooks, $queue, new JobRegistry());

    $payments = $app->make(PaymentService::class);
    $attempt = static function (int $orderId, string $reference, string $amount) use ($pdo, $t, $currency): void {
        $pdo->prepare('INSERT INTO ' . $t('payments') . " (order_id, gateway, reference, amount, currency, status) VALUES (?, 'pnlevt', ?, ?, ?, 'pending')")
            ->execute([$orderId, $reference, $amount, $currency]);
    };
    $report = static fn (string $reference, int $cents) => $payments->apply('pnlevt', new PaymentNotification($reference, 'paid', $cents, $currency));
    $status = static fn (int $id): string => (string) $pdo->query('SELECT status FROM ' . $t('orders') . " WHERE id = {$id}")->fetchColumn();

    $id = $order([[$known, 2]]);
    $pdo->exec('UPDATE ' . $t('orders') . " SET status = 'awaiting_payment' WHERE id = {$id}");
    $attempt($id, "PNLEVT-{$id}", '400.00');

    $check('a wrong amount raises nothing', $report("PNLEVT-{$id}", 100) === 'mismatch' && $paid === []);
    $check('the payment is applied and the order confirmed', $report("PNLEVT-{$id}", 40000) === 'paid' && $status($id) === 'confirmed');
    $check('payment.paid tells the order, the money and the gateway', count($paid) === 1 && $paid[0]['order_id'] === $id && $paid[0]['amount'] === '400.00'
        && $paid[0]['currency'] === $currency && $paid[0]['gateway'] === 'pnlevt' && $paid[0]['reference'] === "PNLEVT-{$id}", json_encode($paid));
    $check('a repeated report raises nothing', $report("PNLEVT-{$id}", 40000) === 'ignored' && count($paid) === 1);
    $sent = array_values(array_filter($queue->jobs, static fn (array $job): bool => $job['type'] === AccountingEvent::PAYMENT));
    $check('the accounting driver gets one payment event', count($sent) === 1 && $sent[0]['order_id'] === $id && $sent[0]['data']['amount'] === '400.00', json_encode($queue->jobs));

    $late = $order([[$known, 1]]);
    $move($late, 'new', 'cancelled');
    $attempt($late, "PNLEVT-{$late}", '200.00');
    $check('money for a cancelled order is still reported', $report("PNLEVT-{$late}", 20000) === 'paid' && count($paid) === 2 && $status($late) === 'cancelled');

    // money taken outside the shop, marked by an administrator
    $queue->jobs = [];
    $unpaid = [];
    $hooks->add('payment.unpaid', function (array $payment) use (&$unpaid): void {
        $unpaid[] = $payment;
    });
    $rows = static fn (int $orderId): array => $pdo->query('SELECT id, gateway, status, amount FROM ' . $t('payments') . " WHERE order_id = {$orderId} ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC);

    $cash = $order([[$known, 1]]);
    $before = count($paid);
    $check('a new order can be marked as paid', $payments->canMarkPaid($cash) && $payments->markPaid($cash, null));
    $check('a manual payment of the whole order, the status stays', $rows($cash)[0]['gateway'] === 'manual' && $rows($cash)[0]['status'] === 'paid' && $rows($cash)[0]['amount'] === '200.00' && $status($cash) === 'new');
    $check('payment.paid is raised for it', count($paid) === $before + 1 && $paid[$before]['gateway'] === 'manual' && $paid[$before]['order_id'] === $cash);
    $check('a second mark does nothing', !$payments->markPaid($cash, null) && count($rows($cash)) === 1);
    $paymentId = (int) $rows($cash)[0]['id'];
    $check('the mark is removed only for its own order', !$payments->unmarkPaid($cash + 1000000, $paymentId, null));
    $check('the mark is removed and can be set again', $payments->unmarkPaid($cash, $paymentId, null) && $rows($cash)[0]['status'] === 'failed' && count($unpaid) === 1 && $payments->canMarkPaid($cash));
    $check('a removed mark cannot be removed twice', !$payments->unmarkPaid($cash, $paymentId, null) && count($unpaid) === 1);
    $check('accounting learns both', array_column($queue->jobs, 'type') === [AccountingEvent::PAYMENT, AccountingEvent::PAYMENT_CANCELLED], json_encode($queue->jobs));
    $check('an online payment cannot be removed by hand', !$payments->unmarkPaid($id, (int) $rows($id)[0]['id'], null) && !$payments->canMarkPaid($id));

    $waiting = $order([[$known, 1]]);
    $pdo->exec('UPDATE ' . $t('orders') . " SET status = 'awaiting_payment' WHERE id = {$waiting}");
    $check('an order that waits for payment is confirmed', $payments->markPaid($waiting, null) && $status($waiting) === 'confirmed');
    $check('a cancelled order cannot be marked', !$payments->canMarkPaid($late));

    $service = $app->make(ProfitReportService::class);
    $figures = $service->order($id);
    $check('before shipment: the revenue is known, the cost is not', $figures !== null && $figures->netRevenue() === 40000 && $figures->cogs === null
        && $figures->grossProfit() === null && $figures->shippedAt === null);

    $move($id, 'confirmed', 'shipped');
    $figures = $service->order($id);
    $check('after shipment: cost and profit', $figures->cogs === 20000 && $figures->grossProfit() === 20000 && $figures->shippedAt !== null);
    $check('the lines carry SKU, quantity, revenue and cost', count($figures->lines) === 1 && $figures->lines[0]['sku'] === 'PNLEVT-1' && $figures->lines[0]['quantity'] === 2
        && $figures->lines[0]['revenue'] === 40000 && $figures->lines[0]['cost'] === 20000, json_encode($figures->lines));

    $payments->apply('pnlevt', new PaymentNotification("PNLEVT-{$id}", 'refunded', 10000, $currency));
    $figures = $service->order($id);
    $check('a refund lowers the revenue, the cost stays', $figures->refunds === 10000 && $figures->netRevenue() === 30000 && $figures->cogs === 20000);

    $move($id, 'shipped', 'returned');
    $figures = $service->order($id);
    $check('a return takes back the rest of the revenue and the whole cost', $figures->netRevenue() === 0 && $figures->cogs === 0 && $figures->returnedAt !== null);

    $mixed = $order([[$known, 1], [$unknown, 1]]);
    $move($mixed, 'new', 'shipped');
    $check('one line without a cost: the cost of the order is unknown', $service->order($mixed)->cogs === null && $service->order($mixed)->grossRevenue === 40000);
    $check('an unknown order gives nothing', $service->order(2147483000) === null);
} finally {
    foreach ($orderIds as $id) {
        $pdo->exec('DELETE FROM ' . $t('orders') . " WHERE id = {$id}");
    }

    $pdo->exec('DELETE FROM ' . $t('stock_movements') . " WHERE sku LIKE 'PNLEVT-%'");

    foreach ($productIds as $id) {
        Product::find($id)?->delete();
    }

    if ($ownBrand) {
        $pdo->exec('DELETE FROM ' . $t('brands') . " WHERE name = 'PNLEVT'");
    }
}

echo $failed === 0 ? "All checks passed.\n" : "Failed: {$failed}\n";
exit($failed === 0 ? 0 : 1);
