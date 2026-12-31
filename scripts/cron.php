#!/usr/bin/env php
<?php
// Sightline web cron runner. Run every minute or every five minutes from cron:
//   * * * * * php /path/to/sightline-web/scripts/cron.php
// It runs due website monitor checks, the weekly update check and due schedules.

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "Run this script from the command line.\n";
    exit(1);
}

require_once __DIR__ . '/../web/bootstrap.php';

$now = now_iso();
try {
    // 1. Due website monitor checks.
    $due = db_all('SELECT id, name FROM website_monitors WHERE enabled = 1 AND (next_check_at IS NULL OR next_check_at <= ?) ORDER BY next_check_at ASC LIMIT 20', [$now]);
    foreach ($due as $monitor) {
        try {
            [$checked] = run_website_check($monitor['id']);
            echo "monitor {$monitor['name']}: {$checked['status']}\n";
        } catch (Throwable $e) {
            echo "monitor {$monitor['name']}: FAILED {$e->getMessage()}\n";
        }
    }

    // 2. Weekly update check when due.
    $cached = read_setting('update_check');
    if (getenv('SIGHTLINE_DISABLE_UPDATE_CHECK') !== '1' && update_check_due(is_array($cached) ? $cached : null)) {
        $result = run_update_check(false, 5);
        echo 'update check: ' . ($result['updateAvailable'] ? 'new version ' . $result['latestVersion'] : (!empty($result['error']) ? $result['error'] : 'up to date')) . "\n";
    }

    // 3. Due schedules. Live scans run from the site app (Node app or portable app), so cron only records the due run and advances the next run.
    $schedules = db_all('SELECT * FROM schedules WHERE enabled = 1 AND next_run IS NOT NULL AND next_run <= ? ORDER BY next_run ASC LIMIT 20', [$now]);
    foreach ($schedules as $schedule) {
        $seconds = $schedule['cadence'] === 'hourly' ? 3600 : ($schedule['cadence'] === 'weekly' ? 7 * 86400 : 86400);
        $next = gmdate('Y-m-d\TH:i:s', time() + $seconds) . '.000Z';
        q('UPDATE schedules SET last_run = ?, next_run = ? WHERE id = ?', [$now, $next, $schedule['id']]);
        add_activity('system', 'Schedule due: ' . $schedule['name'], "{$schedule['target']} · live scans run from the site app · next run $next");
        echo "schedule {$schedule['name']}: due (recorded)\n";
    }

    echo "cron done\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'cron failed: ' . $e->getMessage() . "\n");
    exit(1);
}
