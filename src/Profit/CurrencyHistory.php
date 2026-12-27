<?php

declare(strict_types=1);

namespace App\Profit;

use App\Services\CurrencyService;
use CoreCommerce\Core\Application;
use CoreCommerce\Core\Database\Connection;

/**
 * Brings an amount recorded earlier to the currency of the shop today, through the switches made since then (table currency_switches).
 * A switch without conversion has no rate until the owner gives one for the reports (report_rate): until then the amount is unknown.
 */
final class CurrencyHistory
{
    public function currentCode(): string
    {
        return Application::getInstance()->make(CurrencyService::class)->currentCode();
    }

    /** @var array<int, array{from_code: string, to_code: string, rate: ?string, created_at: string}>|null */
    private ?array $switches = null;

    /**
     * The same chain as toCurrent(), as one factor: for reports that convert many amounts. The switches are read once per instance.
     *
     * @return float|null null when the amount cannot be known
     */
    public function factor(string $currency, string $recordedAt): ?float
    {
        if ($this->switches === null) {
            $table = Connection::getQuotedTableName('currency_switches');
            $this->switches = Connection::getInstance()->query("SELECT from_code, to_code, COALESCE(rate, report_rate) AS rate, created_at FROM {$table} ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC);
        }

        $factor = 1.0;

        foreach ($this->switches as $switch) {
            if ($switch['created_at'] < $recordedAt || $switch['from_code'] !== $currency) {
                continue;
            }

            if ($switch['rate'] === null) {
                return null;
            }

            $factor *= (float) $switch['rate'];
            $currency = (string) $switch['to_code'];
        }

        return $currency === $this->currentCode() ? $factor : null;
    }

    /**
     * @param string $amount decimal string, recorded in $currency at $recordedAt (database time)
     * @return string|null the amount in the current currency with 4 decimals; null when it cannot be known
     */
    public function toCurrent(string $amount, string $currency, string $recordedAt): ?string
    {
        $pdo = Connection::getInstance();
        $table = Connection::getQuotedTableName('currency_switches');
        $stmt = $pdo->prepare("SELECT from_code, to_code, COALESCE(rate, report_rate) AS rate FROM {$table} WHERE created_at >= ? ORDER BY id");
        $stmt->execute([$recordedAt]);
        // the database does the arithmetic in exact decimals
        $multiply = $pdo->prepare('SELECT ROUND(CAST(? AS DECIMAL(24,8)) * CAST(? AS DECIMAL(24,8)), 4)');

        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $switch) {
            if ($switch['from_code'] !== $currency) {
                continue;
            }

            if ($switch['rate'] === null) {
                return null;
            }

            $multiply->execute([$amount, $switch['rate']]);
            $amount = (string) $multiply->fetchColumn();
            $currency = (string) $switch['to_code'];
        }

        return $currency === $this->currentCode() ? $amount : null;
    }
}
