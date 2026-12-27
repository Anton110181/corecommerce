<?php

declare(strict_types=1);

namespace App\Profit;

use App\Services\CurrencySwitchService;
use CoreCommerce\Core\Database\Connection;

/**
 * Rates for the reports of the currency switches made without conversion: only the owner knows what the old amounts
 * are worth in the new currency. They change no price and no order.
 */
final class ReportRates
{
    /** @return array<int, array{id: int, from_code: string, to_code: string, report_rate: string, created_at: \DateTimeImmutable}> */
    public function switches(): array
    {
        $table = Connection::getQuotedTableName('currency_switches');
        $rows = Connection::getInstance()->query("SELECT id, from_code, to_code, report_rate, created_at FROM {$table} WHERE rate IS NULL ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC);

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'from_code' => (string) $r['from_code'], 'to_code' => (string) $r['to_code'],
            // "0.02500000" -> "0.025"
            'report_rate' => $r['report_rate'] === null ? '' : rtrim(rtrim((string) $r['report_rate'], '0'), '.'),
            'created_at' => new \DateTimeImmutable((string) $r['created_at']),
        ], $rows);
    }

    /**
     * @param string $rate "1 old currency = rate new currency"; empty = unknown again
     * @return bool false when the rate is not a number in the allowed range
     */
    public function save(int $switchId, string $rate): bool
    {
        $clean = null;

        if (trim($rate) !== '') {
            $clean = CurrencySwitchService::cleanRate($rate);

            if ($clean === null) {
                return false;
            }
        }

        $table = Connection::getQuotedTableName('currency_switches');
        Connection::getInstance()->prepare("UPDATE {$table} SET report_rate = ? WHERE id = ? AND rate IS NULL")->execute([$clean, $switchId]);

        return true;
    }
}
