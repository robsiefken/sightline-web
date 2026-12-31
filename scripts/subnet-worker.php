#!/usr/bin/env php
<?php
// Background worker for read-only subnet investigations on the PHP site.
// Started by launch_subnet_worker() in web/subnet_scan.php. Runs one investigation, then exits.
// Usage: php scripts/subnet-worker.php <scanId>

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}

require_once __DIR__ . '/../web/bootstrap.php';

$scanId = $argv[1] ?? '';
if ($scanId === '') {
    fwrite(STDERR, "Usage: php scripts/subnet-worker.php <scanId>\n");
    exit(1);
}

try {
    run_subnet_investigation($scanId);
} catch (Throwable $e) {
    error_log('[sightline] subnet worker failed: ' . $e->getMessage());
    exit(1);
}
