-- Removes the scheduled task and the chosen period. Records already deleted cannot be restored.

DELETE FROM `cron_tasks` WHERE `code` = 'stock_journal_prune';
DELETE FROM `settings` WHERE `setting_key` = 'stock.journal_months';
