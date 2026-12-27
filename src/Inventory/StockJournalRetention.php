<?php

declare(strict_types=1);

namespace App\Inventory;

use App\Services\SettingsService;
use CoreCommerce\Core\Database\Connection;

/**
 * How long the stock journal keeps its records. Off by default: nothing is deleted until the owner chooses a period.
 * Stock quantities, orders and the profit report do not depend on old records; only the history itself is lost.
 */
final class StockJournalRetention
{
    public const SETTING = 'stock.journal_months';
    /** 0 = keep everything. */
    public const OPTIONS = [0, 12, 24, 36];
    private const BATCH = 5000;

    public function __construct(private SettingsService $settings)
    {
    }

    public function months(): int
    {
        $months = (int) $this->settings->get(self::SETTING, '0');

        return in_array($months, self::OPTIONS, true) ? $months : 0;
    }

    /** @return bool false for a period that is not offered */
    public function setMonths(int $months): bool
    {
        if (!in_array($months, self::OPTIONS, true)) {
            return false;
        }

        $this->settings->setMany([self::SETTING => (string) $months]);

        return true;
    }

    /** Records older than the chosen period; 0 when everything is kept. */
    public function expired(): int
    {
        $months = $this->months();

        if ($months === 0) {
            return 0;
        }

        return (int) Connection::getInstance()->query('SELECT COUNT(*) FROM ' . $this->table() . ' WHERE ' . $this->olderThan($months))->fetchColumn();
    }

    /**
     * Deletes the records older than the chosen period, in small portions so that the shop is not held up.
     *
     * @return int records deleted
     */
    public function prune(): int
    {
        $months = $this->months();

        if ($months === 0) {
            return 0;
        }

        $sql = 'DELETE FROM ' . $this->table() . ' WHERE ' . $this->olderThan($months) . ' LIMIT ' . self::BATCH;
        $deleted = 0;

        do {
            $count = (int) Connection::getInstance()->exec($sql);
            $deleted += $count;
        } while ($count === self::BATCH);

        return $deleted;
    }

    private function table(): string
    {
        return Connection::getQuotedTableName('stock_movements');
    }

    private function olderThan(int $months): string
    {
        return "created_at < (CURRENT_TIMESTAMP - INTERVAL {$months} MONTH)";
    }
}
