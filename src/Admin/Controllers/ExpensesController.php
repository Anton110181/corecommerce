<?php

declare(strict_types=1);

namespace App\Admin\Controllers;

use App\Analytics\AnalyticsPeriod;
use App\Analytics\AnalyticsService;
use App\Profit\ExpenseService;
use App\Services\CurrencyService;
use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Http\Flash;
use CoreCommerce\Core\Security\Auth;

/** Admin → Profit → Expenses: the expenses of a period, adding and deleting one. */
final class ExpensesController extends BaseController
{
    public function index(): void
    {
        $this->page();
    }

    public function store(): void
    {
        $result = $this->expenses()->add($this->request()->post->all(), Auth::id(), $this->today());

        if ($result['errors'] !== []) {
            http_response_code(422);
            $this->page($result['errors'], $result['values']);

            return;
        }

        Flash::add('success', 'flash_expense_added');
        // the period that shows the new expense, wherever its date is
        $month = new \DateTimeImmutable($result['values']['spent_on']);
        $this->redirect('/admin/profit/expenses?' . http_build_query([
            'range' => 'custom', 'from' => $month->modify('first day of this month')->format('Y-m-d'), 'to' => $month->modify('last day of this month')->format('Y-m-d'),
        ]));
    }

    public function destroy(string $id): void
    {
        if (ctype_digit($id) && $this->expenses()->delete((int) $id)) {
            Flash::add('success', 'flash_expense_deleted');
        }

        $this->back();
    }

    /**
     * @param array<string, string> $errors
     * @param array<string, string> $values
     */
    private function page(array $errors = [], array $values = []): void
    {
        $today = $this->today();
        $period = AnalyticsPeriod::resolve($this->request()->query->all(), $today);
        $translator = $this->make('translator');
        $ranges = [];

        foreach (AnalyticsPeriod::RANGES as $range) {
            $ranges[] = ['key' => $range, 'label' => $translator->trans('analytics_range_' . $range)];
        }

        $this->view('admin/profit/expenses', [
            'user' => Auth::user(),
            'period' => $period,
            'ranges' => $ranges,
            'max_days' => AnalyticsPeriod::MAX_DAYS,
            'today' => $today,
            'query' => http_build_query($period->query()),
            'rows' => array_map(static fn (array $r): array => ['date' => new \DateTimeImmutable($r['spent_on'])] + $r, $this->expenses()->between($period->from, $period->to)),
            'categories' => $this->expenses()->categories(),
            'currency_code' => $this->make(CurrencyService::class)->currentCode(),
            'errors' => $errors,
            'values' => $values + ['spent_on' => $today->format('Y-m-d'), 'category' => '', 'amount' => '', 'comment' => ''],
        ]);
    }

    private function today(): \DateTimeImmutable
    {
        return $this->make(AnalyticsService::class)->today();
    }

    private function expenses(): ExpenseService
    {
        return $this->make(ExpenseService::class);
    }
}
