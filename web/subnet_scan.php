<?php
// Read-only subnet investigation for the PHP site. A background CLI worker probes
// common TCP ports and collects optional SSH facts. It never creates assets.

declare(strict_types=1);

const SUBNET_INVESTIGATION_PORTS = [
    22 => 'ssh', 23 => 'telnet', 80 => 'http', 443 => 'https', 445 => 'microsoft-ds',
    515 => 'printer', 554 => 'rtsp', 631 => 'ipp', 1883 => 'mqtt', 3389 => 'ms-wbt-server',
    8080 => 'http-alt', 8443 => 'https-alt', 9100 => 'pdl-datastream',
];

// ── Storage ─────────────────────────────────────────────────

function subnet_scan_from_row(array $row): array
{
    $devices = json_dec($row['devices'] ?? '', []);
    $logs = json_dec($row['logs'] ?? '', []);
    return [
        'id' => $row['id'],
        'target' => $row['target'],
        'status' => $row['status'],
        'progress' => (int) $row['progress'],
        'phase' => $row['phase'],
        'totalTargets' => (int) $row['total_targets'],
        'devices' => is_array($devices) ? $devices : [],
        'logs' => is_array($logs) ? $logs : [],
        'error' => $row['error'] ?? null,
        'createdAt' => $row['created_at'],
        'startedAt' => $row['started_at'] ?? null,
        'completedAt' => $row['completed_at'] ?? null,
        'durationMs' => $row['duration_ms'] !== null ? (int) $row['duration_ms'] : null,
        'sshCredentialId' => $row['ssh_credential_id'] ?? null,
    ];
}

function get_subnet_scan(string $id): ?array
{
    $row = db_one('SELECT * FROM subnet_scans WHERE id = ?', [$id]);
    return $row ? subnet_scan_from_row($row) : null;
}

function list_subnet_scans(int $limit = 20): array
{
    $rows = db_all('SELECT * FROM subnet_scans ORDER BY created_at DESC, id DESC LIMIT ' . max(1, $limit));
    return array_map('subnet_scan_from_row', $rows);
}

function update_subnet_scan(string $id, array $fields): void
{
    $map = [
        'status' => 'status', 'progress' => 'progress', 'phase' => 'phase', 'devices' => 'devices',
        'logs' => 'logs', 'error' => 'error', 'started_at' => 'started_at', 'completed_at' => 'completed_at',
        'duration_ms' => 'duration_ms',
    ];
    $sets = [];
    $params = [];
    foreach ($fields as $key => $value) {
        if (!isset($map[$key])) {
            continue;
        }
        $sets[] = $map[$key] . ' = ?';
        $params[] = is_array($value) ? json_enc($value) : $value;
    }
    if (!$sets) {
        return;
    }
    $params[] = $id;
    q('UPDATE subnet_scans SET ' . implode(', ', $sets) . ' WHERE id = ?', $params);
}

function append_subnet_log(string $scanId, string $message, string $level = 'info'): void
{
    $row = db_one('SELECT logs FROM subnet_scans WHERE id = ?', [$scanId]);
    if (!$row) {
        return;
    }
    $logs = json_dec($row['logs'] ?? '', []);
    if (!is_array($logs)) {
        $logs = [];
    }
    $logs[] = ['t' => now_iso(), 'message' => $message, 'level' => $level];
    q('UPDATE subnet_scans SET logs = ? WHERE id = ?', [json_enc(array_slice($logs, -500)), $scanId]);
}

function fail_stale_subnet_scans(): void
{
    q(
        "UPDATE subnet_scans SET status = 'failed', phase = 'Failed', error = ?, completed_at = ? WHERE status IN ('queued', 'running')",
        ['The server restarted before this investigation finished.', now_iso()]
    );
}

// ── Worker launcher ─────────────────────────────────────────

function launch_subnet_worker(string $scanId): bool
{
    $worker = dirname(__DIR__) . '/scripts/subnet-worker.php';
    if (!is_file($worker)) {
        return false;
    }
    $log = scan_worker_log_file();
    $binary = scan_worker_php_binary();
    if (PHP_OS_FAMILY === 'Windows') {
        if (!function_exists('popen')) {
            return false;
        }
        $cmd = 'start "" /B ' . escapeshellarg($binary) . ' ' . escapeshellarg($worker) . ' ' . escapeshellarg($scanId) . ' >> ' . escapeshellarg($log) . ' 2>&1';
        $handle = @popen($cmd, 'r');
        if (!is_resource($handle)) {
            return false;
        }
        pclose($handle);
        return true;
    }
    if (function_exists('exec')) {
        $cmd = escapeshellarg($binary) . ' ' . escapeshellarg($worker) . ' ' . escapeshellarg($scanId) . ' >> ' . escapeshellarg($log) . ' 2>&1 &';
        $output = [];
        $code = 1;
        @exec($cmd, $output, $code);
        return true;
    }
    if (function_exists('proc_open')) {
        $spec = [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']];
        $proc = @proc_open([$binary, $worker, $scanId], $spec, $pipes);
        return is_resource($proc);
    }
    return false;
}

// ── Investigation runner ────────────────────────────────────

function subnet_device_type(array $ports): string
{
    $set = array_flip($ports);
    if (isset($set[515]) || isset($set[631]) || isset($set[9100])) {
        return 'printer';
    }
    if (isset($set[554]) || isset($set[1883])) {
        return 'iot';
    }
    if (isset($set[3389]) || isset($set[445])) {
        return 'workstation';
    }
    if (isset($set[22]) && (isset($set[80]) || isset($set[443]) || isset($set[8080]) || isset($set[8443]))) {
        return 'server';
    }
    return 'unknown';
}

/** Run one queued subnet investigation. Called by scripts/subnet-worker.php. */
function run_subnet_investigation(string $scanId): void
{
    $scan = get_subnet_scan($scanId);
    if (!$scan) {
        throw new RuntimeException("Investigation $scanId not found.");
    }
    $started = microtime(true);
    try {
        update_subnet_scan($scanId, ['status' => 'running', 'progress' => 3, 'phase' => 'Resolving target', 'started_at' => now_iso(), 'error' => null]);
        $expanded = expand_scan_target((string) $scan['target']);
        $ips = $expanded['ips'];
        if (!$ips) {
            throw new RuntimeException('The target did not resolve to any IPv4 address.');
        }
        $total = count($ips);
        append_subnet_log($scanId, "Read-only investigation of {$scan['target']} · $total address" . ($total === 1 ? '' : 'es') . '.');
        append_subnet_log($scanId, 'Nothing found here is added to the inventory. This page is only for investigation.');

        // Pick the saved SSH profile, if any. It adds OS and hardware facts only.
        $sshCredential = null;
        if (!empty($scan['sshCredentialId'])) {
            $sshCredential = db_one('SELECT * FROM credentials WHERE id = ? AND protocol = ? AND is_demo = 0', [(string) $scan['sshCredentialId'], 'ssh']);
        }
        if (!$sshCredential) {
            $sshCredential = db_one('SELECT * FROM credentials WHERE protocol = ? AND is_demo = 0 ORDER BY created_at ASC LIMIT 1', ['ssh']);
        }
        $sshPort = 22;
        if ($sshCredential) {
            $sshCfg = ssh_config_from_credential($sshCredential);
            $sshPort = (int) $sshCfg['port'];
        }

        // Phase 1: TCP probe sweep on common service ports.
        update_subnet_scan($scanId, ['progress' => 10, 'phase' => 'Probing live hosts']);
        append_subnet_log($scanId, "Probing $total address" . ($total === 1 ? '' : 'es') . ' on common TCP service ports.');
        $openPorts = [];
        $portsToProbe = SUBNET_INVESTIGATION_PORTS;
        if ($sshCredential && !isset($portsToProbe[$sshPort]) && $sshPort >= 1 && $sshPort <= 65535) {
            $portsToProbe[$sshPort] = 'ssh';
        }
        ksort($portsToProbe);
        $portCount = count($portsToProbe);
        $donePorts = 0;
        foreach ($portsToProbe as $port => $service) {
            $open = tcp_probe_ips($ips, (int) $port, 0.7);
            foreach ($open as $ip) {
                $openPorts[$ip][(int) $port] = ['port' => (int) $port, 'protocol' => 'tcp', 'service' => $service];
            }
            $donePorts++;
            update_subnet_scan($scanId, ['progress' => 10 + (int) round(($donePorts / max(1, $portCount)) * 45)]);
        }
        ksort($openPorts);
        append_subnet_log($scanId, count($openPorts) . ' of ' . $total . ' address' . ($total === 1 ? '' : 'es') . ' answered on common TCP service ports.', $openPorts ? 'info' : 'warn');

        // Phase 2: Build the read-only device list.
        update_subnet_scan($scanId, ['progress' => 62, 'phase' => 'Collecting device details']);
        $devices = [];
        $processed = 0;
        foreach ($ips as $ip) {
            $processed++;
            $ports = $openPorts[$ip] ?? [];
            if (!$ports) {
                continue;
            }
            $portNumbers = array_map('intval', array_keys($ports));
            $ports = array_values($ports);
            usort($ports, fn (array $a, array $b): int => $a['port'] <=> $b['port']);
            $hostname = gethostbyaddr($ip);
            $hostname = is_string($hostname) && $hostname !== '' && $hostname !== $ip ? $hostname : $ip;
            $device = [
                'ip' => $ip,
                'hostname' => $hostname,
                'type' => subnet_device_type($portNumbers),
                'manufacturer' => null,
                'model' => null,
                'serial' => null,
                'os' => null,
                'osVersion' => null,
                'firmware' => null,
                'mac' => null,
                'openPorts' => $ports,
                'sources' => ['network'],
                'lldpLinks' => [],
                'notes' => '',
            ];
            if ($sshCredential && (in_array(22, $portNumbers, true) || in_array($sshPort, $portNumbers, true))) {
                try {
                    $fact = ssh_collect($ip, $sshCfg);
                    if (is_array($fact)) {
                        if (!empty($fact['hostname'])) {
                            $device['hostname'] = (string) $fact['hostname'];
                        }
                        if (!empty($fact['type']) && is_known_asset_type((string) $fact['type']) && !in_array($device['type'], ['printer', 'iot'], true)) {
                            $device['type'] = (string) $fact['type'];
                        }
                        foreach (['manufacturer', 'model', 'serial', 'os', 'firmware'] as $field) {
                            if (!empty($fact[$field])) {
                                $device[$field] = (string) $fact[$field];
                            }
                        }
                        if (!empty($fact['os_version'])) {
                            $device['osVersion'] = (string) $fact['os_version'];
                        }
                        $notes = [];
                        if (!empty($fact['cpu_model'])) {
                            $notes[] = 'CPU: ' . $fact['cpu_model'] . (!empty($fact['cpu_cores']) ? ' (' . $fact['cpu_cores'] . ' cores)' : '');
                        }
                        if (!empty($fact['memory_gb'])) {
                            $notes[] = 'Memory: ' . $fact['memory_gb'] . ' GB';
                        }
                        $device['notes'] = implode("\n", $notes);
                        if (!in_array('ssh', $device['sources'], true)) {
                            $device['sources'][] = 'ssh';
                        }
                    }
                } catch (Throwable $e) {
                    // SSH is optional for investigation. Keep the network facts.
                }
            }
            $devices[] = $device;
            if ($processed % max(1, (int) floor($total / 20)) === 0 || $processed === $total) {
                update_subnet_scan($scanId, ['progress' => 62 + (int) round(($processed / $total) * 30)]);
            }
        }
        append_subnet_log($scanId, count($devices) . ' device' . (count($devices) === 1 ? '' : 's') . ' answered probes.');

        $durationMs = max(0, (int) round((microtime(true) - $started) * 1000));
        update_subnet_scan($scanId, [
            'status' => 'completed', 'progress' => 100, 'phase' => 'Completed', 'devices' => $devices,
            'completed_at' => now_iso(), 'duration_ms' => $durationMs,
        ]);
        append_subnet_log($scanId, $devices
            ? 'Investigation complete · ' . count($devices) . ' device' . (count($devices) === 1 ? '' : 's') . ' found · nothing added to the inventory.'
            : "Investigation complete · no devices found on {$scan['target']}.", $devices ? 'success' : 'warn');
    } catch (Throwable $e) {
        update_subnet_scan($scanId, [
            'status' => 'failed', 'phase' => 'Failed', 'error' => $e->getMessage(),
            'completed_at' => now_iso(), 'duration_ms' => max(0, (int) round((microtime(true) - $started) * 1000)),
        ]);
        append_subnet_log($scanId, 'Investigation failed: ' . $e->getMessage(), 'error');
    }
}

// ── CSV export ──────────────────────────────────────────────

/** Build a CSV file for one subnet investigation. The file is read-only output. */
function subnet_scan_csv(array $scan): string
{
    $headers = [
        'IP address', 'Hostname', 'Type', 'Manufacturer', 'Model', 'Serial', 'OS', 'OS version', 'Firmware',
        'MAC address', 'Open ports', 'Sources', 'LLDP links', 'Notes',
    ];
    $labels = type_labels();
    $rows = [array_map('csv_cell', $headers)];
    foreach ($scan['devices'] ?? [] as $device) {
        $ports = [];
        foreach ($device['openPorts'] ?? [] as $port) {
            $ports[] = $port['port'] . '/' . $port['protocol'] . ' ' . $port['service']
                . (!empty($port['product']) ? ' (' . $port['product'] . ')' : '');
        }
        $sources = array_map(fn ($source): string => strtoupper((string) $source), $device['sources'] ?? []);
        $links = [];
        foreach ($device['lldpLinks'] ?? [] as $link) {
            $links[] = ($link['localPort'] ?? '') . ' -> ' . ($link['neighbor'] ?? '')
                . (!empty($link['neighborPort']) ? ' (' . $link['neighborPort'] . ')' : '');
        }
        $notes = preg_replace('/\s+/', ' ', (string) ($device['notes'] ?? '')) ?? '';
        $type = (string) ($device['type'] ?? '');
        $rows[] = array_map('csv_cell', [
            $device['ip'] ?? '',
            $device['hostname'] ?? '',
            $labels[$type] ?? $type,
            $device['manufacturer'] ?? '',
            $device['model'] ?? '',
            $device['serial'] ?? '',
            $device['os'] ?? '',
            $device['osVersion'] ?? '',
            $device['firmware'] ?? '',
            $device['mac'] ?? '',
            implode('; ', $ports),
            implode('; ', $sources),
            implode('; ', $links),
            trim($notes),
        ]);
    }
    return implode("\r\n", array_map(fn (array $row): string => implode(',', $row), $rows));
}

function subnet_scan_csv_filename(array $scan): string
{
    $safe = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) ($scan['target'] ?? '')) ?? '';
    $safe = trim($safe, '-');
    if ($safe === '') {
        $safe = 'subnet';
    }
    return 'subnet-scan-' . $safe . '-' . gmdate('Y-m-d') . '.csv';
}

// ── HTTP handlers ───────────────────────────────────────────

function handle_subnet_scans_list(): void
{
    require_any_permission(['discovery.view', 'discovery.run']);
    json_out(['items' => list_subnet_scans(20)]);
}

function handle_subnet_scan_get(string $id): void
{
    require_any_permission(['discovery.view', 'discovery.run']);
    $scan = get_subnet_scan($id);
    if (!$scan) {
        throw new HttpError(404, 'Investigation not found.');
    }
    json_out($scan);
}

function handle_subnet_scan_export(string $id): void
{
    require_any_permission(['discovery.view', 'discovery.run']);
    $scan = get_subnet_scan($id);
    if (!$scan) {
        throw new HttpError(404, 'Investigation not found.');
    }
    $csv = subnet_scan_csv($scan);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . subnet_scan_csv_filename($scan) . '"');
    header('X-Total-Count: ' . count($scan['devices'] ?? []));
    header('Cache-Control: no-store');
    echo "\xEF\xBB\xBF" . $csv . "\r\n";
    exit;
}

function handle_subnet_scan_create(): void
{
    require_permission('discovery.run');
    $body = read_json_body();
    $target = required_field($body['target'] ?? '', 'Subnet', 253);
    $expanded = expand_scan_target($target);
    $ips = $expanded['ips'];
    foreach ($ips as $ip) {
        if (!is_private_ipv4($ip)) {
            throw new HttpError(400, 'Subnet scans are limited to private networks (10/8, 172.16/12, 192.168/16), loopback and link-local ranges.');
        }
    }
    if (count($ips) > SSH_SCAN_MAX_TARGETS) {
        throw new HttpError(400, 'Subnet scans are limited to ' . SSH_SCAN_MAX_TARGETS . ' addresses. Use a smaller CIDR block such as /24 or /22.');
    }
    $sshCredentialId = null;
    if (!empty($body['sshCredentialId']) && is_string($body['sshCredentialId'])) {
        $cred = db_one('SELECT id FROM credentials WHERE id = ? AND protocol = ? AND is_demo = 0', [$body['sshCredentialId'], 'ssh']);
        if (!$cred) {
            throw new HttpError(400, 'Choose a valid SSH credential profile.');
        }
        $sshCredentialId = (string) $cred['id'];
    }
    $id = new_id('sub');
    q(
        'INSERT INTO subnet_scans (id, target, status, progress, phase, total_targets, devices, logs, ssh_credential_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$id, $target, 'queued', 0, 'Queued', count($ips), '[]', '[]', $sshCredentialId, now_iso()]
    );
    if (!launch_subnet_worker($id)) {
        update_subnet_scan($id, ['status' => 'failed', 'phase' => 'Failed', 'error' => 'The server could not start the investigation worker.', 'completed_at' => now_iso()]);
        throw new HttpError(503, 'The server could not start the investigation worker.');
    }
    json_out(['scan' => get_subnet_scan($id)], 201);
}

function handle_subnet_scan_delete(string $id): void
{
    require_permission('discovery.run');
    $scan = get_subnet_scan($id);
    if (!$scan) {
        throw new HttpError(404, 'Investigation not found.');
    }
    if (in_array($scan['status'], ['queued', 'running'], true)) {
        throw new HttpError(400, 'Wait for the investigation to finish before you delete it.');
    }
    q('DELETE FROM subnet_scans WHERE id = ?', [$id]);
    json_out(['ok' => true]);
}
