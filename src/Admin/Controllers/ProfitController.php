<?php

declare(strict_types=1);

namespace App\Admin\Controllers;

use App\Analytics\AnalyticsPeriod;
use App\Analytics\AnalyticsService;
use App\Profit\ProfitChart;
use App\Profit\ProfitExport;
use App\Profit\ProfitReport;
use App\Profit\ProfitReportService;
use App\Profit\ReportRates;
use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Http\Flash;
use CoreCommerce\Core\Security\Auth;

/** Admin → Profit: what was earned in a period, compared with the period before it, and its CSV files. */
final class ProfitController extends BaseController
{
    /** Longer periods are shown month by month. */
    private const DAILY_UP_TO = 92;
    private const TOP = 10;

    public function index(): void
    {
        $period = $this->period();
        $previous = $period->previous();
        $step = $period->days() > self::DAILY_UP_TO ? 'month' : 'day';
        $service = $this->make(ProfitReportService::class);
        $report = $service->report($period->from, $period->to, $step);
        $before = $service->report($previous->from, $previous->to, $step);
        $translator = $this->make('translator');

        $ranges = [];

        foreach (AnalyticsPeriod::RANGES as $range) {
            $ranges[] = ['key' => $range, 'label' => $translator->trans('analytics_range_' . $range)];
        }

        $now = $report->totals;
        $then = $before->totals;

        $this->view('admin/profit/index', [
            'user' => Auth::user(),
            'period' => $period,
            'previous_period' => $previous,
            'ranges' => $ranges,
            'max_days' => AnalyticsPeriod::MAX_DAYS,
            'today' => $this->make(AnalyticsService::class)->today(),
            'query' => http_build_query($period->query()),
            'report' => $report,
            'totals' => $now,
            'deltas' => [
                'net_revenue' => $this->delta($now->netRevenue(), $then->netRevenue()),
                'cogs' => $this->delta($now->cogs, $then->cogs),
                'gross_profit' => $this->delta($now->grossProfit(), $then->grossProfit()),
                'net_profit' => $this->delta($now->netProfit(), $then->netProfit()),
            ],
            'previous_totals' => $then,
            'step' => $step,
            'periods' => array_map('strval', array_keys($report->series)),
            'chart' => $this->chart($report),
            'top_products' => $report->topProducts(self::TOP),
            'loss_products' => $report->lossProducts(self::TOP),
            'top' => self::TOP,
            'switches' => $this->make(ReportRates::class)->switches(),
        ]);
    }

    public function export(string $section): void
    {
        if (!in_array($section, ProfitExport::SECTIONS, true)) {
            $this->notFound();

            return;
        }

        $period = $this->period();
        $report = $this->make(ProfitReportService::class)->report($period->from, $period->to, $period->days() > self::DAILY_UP_TO ? 'month' : 'day');
        $translator = $this->make('translator');
        $name = 'profit-' . $section . '-' . $period->from->format('Ymd') . '-' . $period->to->format('Ymd') . '-' . $report->currency . '.csv';

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        echo ProfitExport::csv($section, $report, fn (string $key): string => $translator->trans($key));
    }

    public function rate(): void
    {
        $id = $this->request()->post->string('switch_id');
        $saved = ctype_digit($id) && $this->make(ReportRates::class)->save((int) $id, $this->request()->post->string('rate'));

        Flash::add($saved ? 'success' : 'error', $saved ? 'flash_profit_rate_saved' : 'error_currency_rate_invalid');
        $this->redirect('/admin/profit');
    }

    private function period(): AnalyticsPeriod
    {
        return AnalyticsPeriod::resolve($this->request()->query->all(), $this->make(AnalyticsService::class)->today());
    }

    /** Like the change of the Analytics page, but a loss that grows is still a change downwards. */
    private function delta(int $current, int $previous): array
    {
        if ($previous === 0) {
            return ['percent' => null, 'direction' => $current > 0 ? 'up' : ($current < 0 ? 'down' : 'flat')];
        }

        $percent = round(($current - $previous) / abs($previous) * 100, 1);

        return ['percent' => $percent, 'direction' => $percent > 0 ? 'up' : ($percent < 0 ? 'down' : 'flat')];
    }

    private function chart(ProfitReport $report): array
    {
        return ProfitChart::build([
            'revenue' => array_values(array_map(static fn ($t): float => $t->netRevenue() / 100, $report->series)),
            'profit' => array_values(array_map(static fn ($t): float => $t->grossProfit() / 100, $report->series)),
        ]);
    }
}
