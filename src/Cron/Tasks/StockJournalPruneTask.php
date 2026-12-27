<?php

declare(strict_types=1);

namespace App\Cron\Tasks;

use App\Cron\CronTaskInterface;
use App\Inventory\StockJournalRetention;

/** Deletes old records of the stock journal, only when the owner has chosen how long to keep them. */
final class StockJournalPruneTask implements CronTaskInterface
{
    /** @param \Closure():StockJournalRetention $retention */
    public function __construct(private \Closure $retention)
    {
    }

    public function code(): string
    {
        return 'stock_journal_prune';
    }

    public function titleKey(): string
    {
        return 'cron_task_stock_journal_prune';
    }

    public function descriptionKey(): string
    {
        return 'cron_task_stock_journal_prune_desc';
    }

    public function defaultSchedule(): string
    {
        return '45 3 * * *';
    }

    public function defaultTimeout(): int
    {
        return 900;
    }

    public function script(): string
    {
        return 'scripts/cron/stock_journal_prune.php';
    }

    public function run(array $options = []): string
    {
        $retention = ($this->retention)();

        if ($retention->months() === 0) {
            return 'off: the whole journal is kept';
        }

        return sprintf('deleted: %d (older than %d months)', $retention->prune(), $retention->months());
    }
}
