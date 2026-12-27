<?php

declare(strict_types=1);

namespace App\Profit;

use App\Analytics\AnalyticsExport;

/** The CSV files of the profit report. Amounts are in the current shop currency. */
final class ProfitExport
{
    public const SECTIONS = ['periods', 'products'];

    /** @param callable(string): string $trans */
    public static function csv(string $section, ProfitReport $report, callable $trans): string
    {
        $money = static fn (int $cents): float => $cents / 100;
        $rows = [];

        if ($section === 'products') {
            $rows[] = [$trans('profit_col_product'), $trans('profit_col_quantity'), $trans('profit_net_revenue'), $trans('profit_cogs'), $trans('profit_gross_profit'), $trans('profit_col_margin'), $trans('profit_col_currency')];

            foreach ($report->products as $p) {
                $rows[] = [$p->name, $p->quantity, $money($p->revenue), $money($p->cogs), $money($p->profit()), $p->margin() ?? '', $report->currency];
            }

            return AnalyticsExport::csv($rows);
        }

        $rows[] = array_merge(
            [$trans('profit_col_period')],
            array_map($trans, ['profit_orders', 'profit_returns', 'profit_gross_revenue', 'profit_refunds', 'profit_net_revenue', 'profit_without_cost', 'profit_cogs', 'profit_gross_profit', 'profit_expenses', 'profit_net_profit', 'profit_delivery', 'profit_col_currency'])
        );
        $line = static fn (string $label, ProfitTotals $t): array => [
            $label, $t->orders, $t->returns, $money($t->grossRevenue), $money($t->refunds), $money($t->netRevenue()), $money($t->revenueWithoutCost), $money($t->cogs), $money($t->grossProfit()), $money($t->expenses), $money($t->netProfit()), $money($t->delivery), $report->currency,
        ];

        foreach ($report->series as $period => $totals) {
            $rows[] = $line((string) $period, $totals);
        }

        $rows[] = $line($trans('profit_total'), $report->totals);

        return AnalyticsExport::csv($rows);
    }
}
