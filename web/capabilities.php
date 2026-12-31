<?php
// Capability flags for the PHP form. The shared UI reads these from /api/capabilities
// and hides or marks features that only run in the Node and portable apps.

declare(strict_types=1);

function php_ssh_library_loaded(): bool
{
    return is_file(dirname(__DIR__) . '/vendor/phpseclib/Net/SSH2.php');
}

/** True when the PHP server can start the background scan worker. */
function php_scan_worker_available(): bool
{
    if (!php_ssh_library_loaded()) {
        return false;
    }
    if (PHP_OS_FAMILY === 'Windows') {
        return function_exists('popen');
    }
    return function_exists('exec') || function_exists('proc_open');
}

/** Protocols that can run in a live scan on the PHP site. */
function php_live_scan_protocols(): array
{
    return php_scan_worker_available() ? ['ssh'] : [];
}

function app_capabilities(): array
{
    $protocols = php_live_scan_protocols();
    $ssh = in_array('ssh', $protocols, true);
    return [
        'form' => 'php',
        'scans' => ['live' => count($protocols) > 0, 'protocols' => $protocols],
        'deviceImages' => function_exists('curl_init'),
        'terminals' => ['ssh' => false, 'telnet' => false],
        'windowsActions' => ['power' => false, 'command' => false],
        'credentialTests' => ['snmp' => false, 'ssh' => $ssh, 'wmi' => false],
        'schedules' => false,
        'cloudSync' => false,
        'sharedContacts' => false,
        // The web version receives sync from site apps and queues commands for them.
        'siteSync' => false,
        // Subnet investigation runs on the PHP worker with TCP probes and optional SSH facts.
        'subnetScan' => $ssh,
    ];
}

function handle_capabilities(): void
{
    json_out(app_capabilities());
}
