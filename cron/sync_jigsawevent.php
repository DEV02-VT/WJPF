<?php
/*
 * Cron job: imports the published events from jigsawevent. Run hourly:
 *   https://<host>/cron/sync_jigsawevent.php?key=<Config::CRON_SECRET>
 *   https://<host>/cron/sync_jigsawevent.php?key=<Config::CRON_SECRET>&dry_run=1
 * Locally: php cron/sync_jigsawevent.php [--dry-run]
 *
 * HTTP status: 200 ok, 403 wrong key, 409 already running, 500 error.
 * An empty or missing CRON_SECRET blocks the call via HTTP.
 */
ini_set('display_errors', '0');
chdir(dirname(__DIR__));
require_once 'includes/settings/config.php';

$cli = php_sapi_name() === 'cli';
if (!$cli) {
    $secret = defined('Config::CRON_SECRET') ? trim((string)constant('Config::CRON_SECRET')) : '';
    $key = $_GET['key'] ?? '';
    if ($secret === '' || !is_string($key) || !hash_equals($secret, $key)) {
        http_response_code(403);
        exit('Forbidden');
    }
}
$dry_run = $cli ? in_array('--dry-run', $argv, true) : ($_GET['dry_run'] ?? '') === '1';

// The caller may hang up early; the run shall finish nevertheless.
ignore_user_abort(true);
set_time_limit(120);

require_once 'includes/init.php';
require_once 'includes/functions_jigsawevent.php';

if (!$cli) {
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
}

// Locks are valid server-wide, therefore the database name is part of it.
$lock = "'" . escape(Config::DB_NAME . '.sync_jigsawevent') . "'";
$status = 200;
$locked = false;
try {
    $locked = (int)query_row("SELECT GET_LOCK($lock, 0) AS locked")['locked'] === 1;
    if (!$locked) {
        $status = 409;
        echo "Already running\n";
    } else {
        $stats = sync_jigsawevent(fetch_jigsawevent_events(), $dry_run);
        $summary = ($dry_run ? 'Dry run: ' : '') . "{$stats['created']} created, {$stats['updated']} updated, "
            . "{$stats['unchanged']} unchanged, {$stats['withdrawn']} withdrawn, {$stats['skipped']} skipped";
        echo $summary . "\n";
        foreach ($stats['messages'] as $message) {
            echo html_entity_decode($message) . "\n";
        }
        log_info('jigsawevent import: ' . $summary, $dry_run ? [] : $stats['messages']);
        if ($stats['error'] !== '') {
            $status = 500;
            echo 'ERROR: ' . $stats['error'] . "\n";
            log_error('jigsawevent import: ' . $stats['error']);
        }
    }
} catch (Throwable $e) {
    // Details only go to the log.
    $status = 500;
    log_error('jigsawevent import failed: ' . $e->getMessage());
    echo "Import failed, see log\n";
} finally {
    if ($locked) {
        query("SELECT RELEASE_LOCK($lock)", false);
    }
}

if ($cli) {
    exit($status === 200 ? 0 : 1);
}
http_response_code($status);
