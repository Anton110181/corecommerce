-- Scheduled task that deletes old records of the stock journal. It does nothing until a period is chosen on the journal page.

INSERT INTO `cron_tasks` (`code`, `title_key`, `script`, `schedule`, `is_enabled`, `timeout_seconds`, `next_run`, `run_requested`, `created_at`, `updated_at`)
SELECT 'stock_journal_prune', 'cron_task_stock_journal_prune', 'scripts/cron/stock_journal_prune.php', '45 3 * * *', 1, 900, UTC_TIMESTAMP(), 0, UTC_TIMESTAMP(), UTC_TIMESTAMP()
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `cron_tasks` WHERE `code` = 'stock_journal_prune');
