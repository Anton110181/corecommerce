<?php

declare(strict_types=1);

namespace App\Profit;

use App\Services\CurrencyService;
use App\Services\TaxService;
use App\Support\Money;
use CoreCommerce\Core\Application;
use CoreCommerce\Core\Database\Connection;
use DateTimeImmutable;

/**
 * The profit of a period.
 *
 * - A sale counts on the day the goods were shipped (orders.sold_at): revenue without tax and after discounts, plus surcharges.
 * - Money given back for a part of an order lowers the revenue on the day of the refund (the cost stays: the goods did not come back).
 *   The refunded money is split between goods, delivery and tax in the proportion of the order.
 * - A return (orders.returned_at) takes back what is left of the revenue and the whole cost, and nothing is refunded a second time.
 * - Operating expenses count on their own date and lower the gross profit to the net profit.
 * - Orders and expenses in an earlier currency are converted through the currency switches; without a rate they are counted apart.
 */
final class ProfitReportService
{
    private const CHUNK = 500;

    public function __construct(private CurrencyHistory $history = new CurrencyHistory())
    {
    }

    /**
     * @param DateTimeImmutable $from first day of the period
     * @param DateTimeImmutable $to last day of the period (included)
     * @param 'day'|'month' $step the step of the series
     */
    public function report(DateTimeImmutable $from, DateTimeImmutable $to, string $step = 'day'): ProfitReport
    {
        $start = $from->format('Y-m-d') . ' 00:00:00';
        $end = $to->modify('+1 day')->format('Y-m-d') . ' 00:00:00';
        $length = $step === 'month' ? 7 : 10;
        $series = [];

        for ($day = $from->setTime(0, 0); $day->format('Y-m-d') <= $to->format('Y-m-d'); $day = $day->modify('+1 day')) {
            $series[substr($day->format('Y-m-d'), 0, $length)] ??= new ProfitTotals();
        }

        $totals = new ProfitTotals();
        $products = [];
        $unconverted = [];

        foreach (array_chunk($this->orderIds($start, $end), self::CHUNK) as $ids) {
            [$orders, $items, $refunds] = $this->load($ids);

            foreach ($orders as $order) {
                $id = (int) $order['id'];
                $currency = (string) ($order['currency'] ?? $this->history->currentCode());
                $factor = $this->history->factor($currency, (string) $order['created_at']);

                if ($factor === null) {
                    $unconverted[$currency] = ($unconverted[$currency] ?? 0) + 1;
                    continue;
                }

                foreach ($this->events($order, $items[$id] ?? [], $refunds[$id] ?? [], $factor) as $event) {
                    if ($event['at'] < $start || $event['at'] >= $end) {
                        continue;
                    }

                    $this->add($totals, $event);
                    $this->add($series[substr($event['at'], 0, $length)], $event);

                    foreach ($event['lines'] as $line) {
                        if ($line['cost'] === null || $line['product_id'] === 0) {
                            continue;
                        }

                        $product = $products[$line['product_id']] ??= new ProductProfit($line['product_id'], $line['name']);
                        $product->quantity += $line['quantity'];
                        $product->revenue += $line['revenue'];
                        $product->cogs += $line['cost'];
                    }
                }
            }
        }

        $expenses = [];
        $unconvertedExpenses = [];
        $service = new ExpenseService(Application::getInstance()->make(CurrencyService::class));

        foreach ($service->between($from, $to) as $expense) {
            $factor = $this->history->factor((string) $expense['currency'], (string) $expense['created_at']);

            if ($factor === null) {
                $unconvertedExpenses[$expense['currency']] = ($unconvertedExpenses[$expense['currency']] ?? 0) + 1;
                continue;
            }

            $cents = (int) round(Money::cents((string) $expense['amount']) * $factor);
            $totals->expenses += $cents;
            $series[substr((string) $expense['spent_on'], 0, $length)]->expenses += $cents;
            $expenses[$expense['category']] = ($expenses[$expense['category']] ?? 0) + $cents;
        }

        arsort($expenses);

        return new ProfitReport($this->history->currentCode(), $totals, $series, $products, $unconverted, $expenses, $unconvertedExpenses);
    }

    /**
     * What one order earned so far, by the same rules and in the same currency as the report: for plugins (bookkeeping, analytics).
     * An order that was not shipped yet shows the revenue it will bring; its cost is not known yet.
     *
     * @return ?OrderProfit null when there is no such order, or no rate from its currency to the current one is known
     */
    public function order(int $orderId): ?OrderProfit
    {
        [$orders, $items, $refunds] = $this->load([$orderId]);

        if ($orders === []) {
            return null;
        }

        $order = $orders[0];
        $factor = $this->history->factor((string) ($order['currency'] ?? $this->history->currentCode()), (string) $order['created_at']);

        if ($factor === null) {
            return null;
        }

        $shippedAt = $order['sold_at'] !== null ? (string) $order['sold_at'] : null;
        $order['sold_at'] ??= $order['created_at'];
        $totals = new ProfitTotals();
        $lines = [];

        foreach ($this->events($order, $items[$orderId] ?? [], $refunds[$orderId] ?? [], $factor) as $event) {
            $this->add($totals, $event);

            if ($event['type'] === 'sale') {
                $lines = array_values($event['lines']);
            }
        }

        $costKnown = $lines !== [] && !in_array(null, array_column($lines, 'cost'), true);

        return new OrderProfit(
            $orderId,
            $this->history->currentCode(),
            $totals->grossRevenue,
            $totals->refunds,
            $totals->delivery,
            $costKnown ? $totals->cogs : null,
            $shippedAt,
            $order['returned_at'] !== null ? (string) $order['returned_at'] : null,
            $lines
        );
    }

    /** @return int[] orders that were shipped, returned or refunded in the period */
    private function orderIds(string $start, string $end): array
    {
        $orders = Connection::getQuotedTableName('orders');
        $payments = Connection::getQuotedTableName('payments');
        $refunds = Connection::getQuotedTableName('payment_refunds');
        $stmt = Connection::getInstance()->prepare(
            "SELECT id FROM {$orders} WHERE sold_at >= ? AND sold_at < ?
             UNION SELECT id FROM {$orders} WHERE returned_at >= ? AND returned_at < ? AND sold_at IS NOT NULL
             UNION SELECT o.id FROM {$refunds} r JOIN {$payments} p ON p.id = r.payment_id JOIN {$orders} o ON o.id = p.order_id
                    WHERE r.created_at >= ? AND r.created_at < ? AND o.sold_at IS NOT NULL"
        );
        $stmt->execute([$start, $end, $start, $end, $start, $end]);

        return array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * @param int[] $ids
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<int, array<string, mixed>>>, 2: array<int, array<int, array<string, mixed>>>}
     */
    private function load(array $ids): array
    {
        $pdo = Connection::getInstance();
        $in = implode(',', array_fill(0, count($ids), '?'));
        $query = function (string $sql) use ($pdo, $ids): array {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($ids);

            return $stmt->fetchAll(\PDO::FETCH_ASSOC);
        };
        $byOrder = static function (array $rows): array {
            $out = [];

            foreach ($rows as $row) {
                $out[(int) $row['order_id']][] = $row;
            }

            return $out;
        };

        $orders = $query('SELECT id, currency, total, delivery_cost, lines_json, sold_at, returned_at, created_at FROM ' . Connection::getQuotedTableName('orders') . " WHERE id IN ({$in}) ORDER BY id");
        $items = $query('SELECT i.order_id, i.product_id, i.sku, i.name, i.quantity, i.price, i.line_total, c.unit_cost, c.currency AS cost_currency, c.created_at AS cost_at
                FROM ' . Connection::getQuotedTableName('order_items') . ' i LEFT JOIN ' . Connection::getQuotedTableName('order_item_costs') . " c ON c.order_item_id = i.id
               WHERE i.order_id IN ({$in}) ORDER BY i.id");
        $refunds = $query('SELECT p.order_id, r.amount, r.created_at FROM ' . Connection::getQuotedTableName('payment_refunds') . ' r JOIN ' . Connection::getQuotedTableName('payments') . " p ON p.id = r.payment_id
               WHERE p.order_id IN ({$in}) ORDER BY r.created_at, r.id");

        return [$orders, $byOrder($items), $byOrder($refunds)];
    }

    /**
     * Everything an order did to the profit, with its date: the sale, the refunds, the return.
     *
     * @return array<int, array{type: string, at: string, delivery: int, lines: array<int, array{product_id: int, sku: string, name: string, quantity: int, revenue: int, cost: ?int}>}>
     */
    private function events(array $order, array $items, array $refunds, float $factor): array
    {
        $soldAt = $order['sold_at'];

        if ($soldAt === null) {
            return [];
        }

        $revenue = $this->lineRevenue($items, (string) $order['lines_json']);
        $total = Money::cents((string) $order['total']);
        $delivery = Money::cents((string) $order['delivery_cost']);
        $lines = [];

        foreach ($items as $i => $item) {
            $costFactor = $item['unit_cost'] !== null ? $this->history->factor((string) $item['cost_currency'], (string) $item['cost_at']) : null;
            $lines[$i] = [
                'product_id' => (int) $item['product_id'], 'sku' => (string) $item['sku'], 'name' => (string) $item['name'], 'quantity' => (int) $item['quantity'],
                'revenue' => (int) round($revenue[$i] * $factor),
                'cost' => $costFactor === null ? null : (int) round((float) $item['unit_cost'] * (int) $item['quantity'] * $costFactor * 100),
            ];
        }

        $delivery = (int) round($delivery * $factor);
        $events = [['type' => 'sale', 'at' => (string) $soldAt, 'delivery' => $delivery, 'lines' => $lines]];
        $returnedAt = $order['returned_at'];
        $given = 0.0;   // the share of the order whose money has gone back

        // a part of the order as negative amounts: between two shares, so that the parts add up exactly
        $back = static function (float $before, float $after) use ($lines, $delivery): array {
            $part = static fn (int $amount): int => -((int) round($amount * $after) - (int) round($amount * $before));

            return [
                $part($delivery),
                array_map(static fn (array $l): array => ['revenue' => $part($l['revenue']), 'quantity' => 0, 'cost' => $l['cost'] === null ? null : 0] + $l, $lines),
            ];
        };

        foreach ($refunds as $refund) {
            if ($total <= 0 || ($returnedAt !== null && $refund['created_at'] >= $returnedAt)) {
                continue;
            }

            $after = min(1.0, $given + Money::cents((string) $refund['amount']) / $total);
            [$deliveryBack, $linesBack] = $back($given, $after);
            $given = $after;
            // money given back before the goods left lowers the revenue of the sale itself
            $events[] = ['type' => 'refund', 'at' => max((string) $refund['created_at'], (string) $soldAt), 'delivery' => $deliveryBack, 'lines' => $linesBack];
        }

        if ($returnedAt !== null) {
            [$deliveryBack, $linesBack] = $back($given, 1.0);

            foreach ($linesBack as $i => &$line) {
                $line['quantity'] = -$lines[$i]['quantity'];
                $line['cost'] = $lines[$i]['cost'] === null ? null : -$lines[$i]['cost'];
            }

            unset($line);
            $events[] = ['type' => 'return', 'at' => (string) $returnedAt, 'delivery' => $deliveryBack, 'lines' => $linesBack];
        }

        return $events;
    }

    private function add(ProfitTotals $totals, array $event): void
    {
        $revenue = array_sum(array_column($event['lines'], 'revenue'));
        $totals->delivery += $event['delivery'];

        if ($event['type'] === 'sale') {
            $totals->orders++;
            $totals->grossRevenue += $revenue;
        } else {
            $totals->returns += $event['type'] === 'return' ? 1 : 0;
            $totals->refunds -= $revenue;
        }

        foreach ($event['lines'] as $line) {
            if ($line['cost'] === null) {
                $totals->revenueWithoutCost += $line['revenue'];
            } else {
                $totals->cogs += $line['cost'];
            }
        }
    }

    /**
     * The revenue of every line of an order, in cents of its currency: the price of the line minus its discounts
     * and included tax, plus its share of the surcharges.
     *
     * @return int[] in the order of $items
     */
    private function lineRevenue(array $items, string $linesJson): array
    {
        $amounts = array_map(static fn (array $i): int => $i['line_total'] !== null ? Money::cents((string) $i['line_total']) : Money::cents((string) $i['price']) * (int) $i['quantity'], $items);
        $adjustments = json_decode($linesJson, true);
        $shared = 0;
        $fees = 0;
        $tax = 0;

        foreach (is_array($adjustments) ? $adjustments : [] as $line) {
            $type = $line['type'] ?? '';
            $cents = (int) ($line['cents'] ?? 0);

            if ($type === 'discount' && isset($line['lines']) && is_array($line['lines'])) {
                // a discount that knows which lines it fell on
                foreach ($line['lines'] as $index => $part) {
                    if (isset($amounts[$index])) {
                        $amounts[$index] = max(0, $amounts[$index] - (int) $part);
                    }
                }
            } elseif ($type === 'discount') {
                $shared -= $cents;
            } elseif ($type === 'fee') {
                $fees += $cents;
            } elseif ($type === 'tax' && !empty($line['included'])) {
                $tax += $cents;
            }
        }

        $discounts = TaxService::share($amounts, $shared);

        foreach ($amounts as $i => $amount) {
            $amounts[$i] = $amount - $discounts[$i];
        }

        $change = $fees - $tax;
        $parts = TaxService::share($amounts, abs($change));

        // surcharges larger than the goods themselves do not fit into the shares: the rest goes to the first line
        if ($change > 0 && $amounts !== []) {
            $parts[array_key_first($parts)] += $change - array_sum($parts);
        }

        foreach ($amounts as $i => $amount) {
            $amounts[$i] = $amount + ($change < 0 ? -$parts[$i] : $parts[$i]);
        }

        return $amounts;
    }
}
