#!/usr/bin/env php
<?php
// Background worker for live scans on the PHP site.
// Started by launch_scan_worker() in web/ssh_scan.php. Runs one scan, then exits.
// Usage: php scripts/scan-worker.php <scanId>

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}

require_once __DIR__ . '/../web/bootstrap.php';

$scanId = $argv[1] ?? '';
if ($scanId === '') {
    fwrite(STDERR, "Usage: php scripts/scan-worker.php <scanId>\n");
    exit(1);
}

try {
    run_ssh_scan($scanId);
} catch (Throwable $e) {
    error_log('[sightline] scan worker failed: ' . $e->getMessage());
    exit(1);
}
