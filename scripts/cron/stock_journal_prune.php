<?php

declare(strict_types=1);

// Cron task "stock_journal_prune". Started by cron_manager.php; can be run by hand: php scripts/cron/stock_journal_prune.php
$app = require dirname(__DIR__, 2) . '/bootstrap/cron.php';

exit(\App\Cron\ScriptRunner::run($app, 'stock_journal_prune'));
