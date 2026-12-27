<?php

declare(strict_types=1);

/**
 * The stock journal: filter by date and the cleanup of old records, which is off until a period is chosen.
 * The cleanup deletes every record older than the period, not only the ones of this test, so it refuses to run
 * when the database already holds records that old. Use a development or test database, never a live shop.
 *   php tests/Profit/journal.php
 */

$tree = dirname(__DIR__, 2);
require_once $tree . '/config.php';
$app = require $tree . '/bootstrap/cron.php';

use App\Cron\CronRegistry;
use App\Database\Migrations\MigrationRunner;
use App\Inventory\StockJournalRetention;
use App\Services\SettingsService;
use App\Services\StockService;
use CoreCommerce\Core\Database\Connection;

$pdo = Connection::getInstance();
$t = static fn (string $table): string => Connection::getQuotedTableName($table);

$failed = 0;
$check = static function (string $name, bool $ok, string $detail = '') use (&$failed): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $name . ($ok || $detail === '' ? '' : '  (' . $detail . ')') . "\n";
    $failed += $ok ? 0 : 1;
};

$old = (int) $pdo->query('SELECT COUNT(*) FROM ' . $t('stock_movements') . ' WHERE created_at < (CURRENT_TIMESTAMP - INTERVAL 12 MONTH)')->fetchColumn();

if ($old > 0) {
    echo "Skipped: the journal holds {$old} records older than 12 months, the test would delete them.\n";
    exit(0);
}

$settings = $app->make(SettingsService::class);
$retention = $app->make(StockJournalRetention::class);
$stock = $app->make(StockService::class);
$previous = $settings->get(StockJournalRetention::SETTING);
$count = static fn (): int => (int) $pdo->query('SELECT COUNT(*) FROM ' . $t('stock_movements') . " WHERE sku = 'PNLJRN'")->fetchColumn();
$add = static fn (string $date) => $pdo->prepare('INSERT INTO ' . $t('stock_movements') . " (variant_id, sku, type, quantity, on_hand_after, reserved_after, created_at) VALUES (0, 'PNLJRN', 'receipt', 1, 1, 0, ?)")->execute([$date]);
$today = date('Y-m-d');
$long = date('Y-m-d', strtotime('-30 months'));
$middle = date('Y-m-d', strtotime('-18 months'));

try {
    $add($long . ' 12:00:00');
    $add($middle . ' 12:00:00');
    $add($today . ' 00:00:00');

    $rows = static fn (string $from, string $to): int => $stock->movements(1, 25, 'PNLJRN', $from, $to)['total'];
    $check('the journal is filtered by date, both days included', $rows('', '') === 3 && $rows($middle, $middle) === 1 && $rows($middle, '') === 2 && $rows('', $middle) === 2);

    $settings->setMany([StockJournalRetention::SETTING => null]);
    $check('cleanup is off by default', $retention->months() === 0 && $retention->expired() === 0 && $retention->prune() === 0 && $count() === 3);
    $check('only the offered periods are accepted', !$retention->setMonths(1) && $retention->setMonths(36) && $retention->months() === 36);
    $check('nothing is older than 36 months', $retention->prune() === 0 && $count() === 3);
    $retention->setMonths(24);
    $check('24 months: one record expired and deleted', $retention->expired() === 1 && $retention->prune() === 1 && $count() === 2);
    $retention->setMonths(12);
    $check('12 months: the next one goes, today stays', $retention->prune() === 1 && $count() === 1);

    $task = $app->make(CronRegistry::class)->get('stock_journal_prune');
    $check('the scheduled task is registered', $task !== null && is_file($tree . '/' . $task->script()) && str_contains($task->run(), 'deleted: 0'));
    $retention->setMonths(0);
    $check('the task does nothing when cleanup is off', str_starts_with($task->run(), 'off'));

    $runner = MigrationRunner::default();
    $runner->ensureTable();
    $migration = '2026_12_27_000001_add_stock_journal_prune_task';

    foreach (['the migration adds the task', 'the migration runs again without a second row'] as $name) {
        $pdo->prepare('DELETE FROM ' . $t('schema_migrations') . ' WHERE name = ?')->execute([$migration]);
        $result = $runner->apply($migration);
        $rowsNow = (int) $pdo->query('SELECT COUNT(*) FROM ' . $t('cron_tasks') . " WHERE code = 'stock_journal_prune'")->fetchColumn();
        $check($name, $result['ok'] && $rowsNow === 1, (string) ($result['error'] ?? $rowsNow));
    }
} finally {
    $pdo->exec('DELETE FROM ' . $t('stock_movements') . " WHERE sku = 'PNLJRN'");
    $settings->setMany([StockJournalRetention::SETTING => $previous]);
}

echo $failed === 0 ? "All checks passed.\n" : "Failed: {$failed}\n";
exit($failed === 0 ? 0 : 1);
