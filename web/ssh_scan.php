<?php
// Live SSH scans for the PHP site. A live scan is queued and a background CLI worker
// (scripts/scan-worker.php) probes the target and collects facts over SSH.

declare(strict_types=1);

const SSH_SCAN_MAX_TARGETS = 1024;

/** Update fields on a scan row. Only known columns are written. */
function scan_update(string $scanId, array $fields): void
{
    $allowed = ['status', 'progress', 'phase', 'discovered', 'updated', 'failed', 'started_at', 'completed_at', 'duration_ms', 'logs', 'error'];
    $sets = [];
    $params = [];
    foreach ($fields as $column => $value) {
        if (in_array($column, $allowed, true)) {
            $sets[] = "$column = ?";
            $params[] = $value;
        }
    }
    if (!$sets) {
        return;
    }
    $params[] = $scanId;
    q('UPDATE scans SET ' . implode(', ', $sets) . ' WHERE id = ?', $params);
}

/** Add one log line to a scan. */
function scan_log(string $scanId, string $message, string $level = 'info'): void
{
    $row = db_one('SELECT logs FROM scans WHERE id = ?', [$scanId]);
    $logs = json_dec($row['logs'] ?? '', []);
    if (!is_array($logs)) {
        $logs = [];
    }
    $logs[] = ['t' => now_iso(), 'message' => $message, 'level' => $level];
    q('UPDATE scans SET logs = ? WHERE id = ?', [json_enc($logs), $scanId]);
}

/** Mark a scan as failed with an error message. */
function scan_fail(string $scanId, string $message): void
{
    $now = now_iso();
    $row = db_one('SELECT started_at FROM scans WHERE id = ?', [$scanId]);
    $durationMs = 0;
    if ($row && !empty($row['started_at'])) {
        $durationMs = max(0, (int) round((microtime(true) - (float) strtotime((string) $row['started_at'])) * 1000));
    }
    scan_log($scanId, $message, 'error');
    scan_update($scanId, ['status' => 'failed', 'phase' => 'Failed', 'completed_at' => $now, 'duration_ms' => $durationMs, 'error' => $message]);
}

/**
 * Expand a validated scan target into IPv4 addresses.
 * Returns ['kind' => 'hostname|single|cidr|range', 'ips' => string[]].
 */
function expand_scan_target(string $target): array
{
    $target = trim($target);
    $tooMany = 'SSH scans on the web form can cover at most ' . SSH_SCAN_MAX_TARGETS . ' addresses. Use a smaller range or CIDR block.';
    if (preg_match('/[a-z]/i', $target) === 1) {
        $host = rtrim($target, '.');
        $ips = @gethostbynamel($host);
        if (!$ips) {
            throw new HttpError(400, 'Could not resolve ' . $target . '. Check the spelling and DNS settings.');
        }
        $ips = array_values(array_unique($ips));
        return ['kind' => 'hostname', 'ips' => $ips];
    }
    if (str_contains($target, '/')) {
        [$ip, $prefixRaw] = array_pad(explode('/', $target, 2), 2, '');
        $base = ipv4_to_int($ip);
        if ($base === null || !ctype_digit($prefixRaw)) {
            throw new HttpError(400, 'Invalid CIDR block. Example: 192.168.10.0/24.');
        }
        $prefix = (int) $prefixRaw;
        $size = 1 << (32 - $prefix);
        $start = $base - ($base % $size);
        $end = $start + $size - 1;
        $count = $size;
        if ($prefix <= 30) {
            $start += 1;
            $end -= 1;
            $count -= 2;
        }
        if ($count > SSH_SCAN_MAX_TARGETS) {
            throw new HttpError(400, $tooMany);
        }
        $ips = [];
        for ($i = $start; $i <= $end; $i++) {
            $ips[] = long2ip($i);
        }
        return ['kind' => 'cidr', 'ips' => $ips];
    }
    if (str_contains($target, '-')) {
        [$startRaw, $endRaw] = array_map('trim', explode('-', $target, 2));
        if (str_contains($startRaw, '.') && $endRaw !== '' && !str_contains($endRaw, '.')) {
            $parts = explode('.', $startRaw);
            $parts[3] = $endRaw;
            $endRaw = implode('.', $parts);
        }
        $start = ipv4_to_int($startRaw);
        $end = ipv4_to_int($endRaw);
        if ($start === null || $end === null || $end < $start) {
            throw new HttpError(400, 'Invalid IP range. Example: 192.168.10.20-192.168.10.60.');
        }
        $count = $end - $start + 1;
        if ($count > SSH_SCAN_MAX_TARGETS) {
            throw new HttpError(400, $tooMany);
        }
        $ips = [];
        for ($i = $start; $i <= $end; $i++) {
            $ips[] = long2ip($i);
        }
        return ['kind' => 'range', 'ips' => $ips];
    }
    if (ipv4_to_int($target) === null) {
        throw new HttpError(400, 'Invalid IPv4 address. Example: 192.168.10.25.');
    }
    return ['kind' => 'single', 'ips' => [$target]];
}

/** Find which of these addresses accept a TCP connection on the port. Checks run in parallel batches. */
function tcp_probe_ips(array $ips, int $port, float $timeout = 1.2): array
{
    $open = [];
    foreach (array_chunk($ips, 128) as $chunk) {
        $pending = [];
        foreach ($chunk as $ip) {
            $errno = 0;
            $errstr = '';
            $sock = @stream_socket_client("tcp://$ip:$port", $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);
            if (is_resource($sock)) {
                stream_set_blocking($sock, false);
                $pending[(int) $sock] = ['sock' => $sock, 'ip' => $ip];
            }
        }
        $deadline = microtime(true) + $timeout;
        while ($pending && microtime(true) < $deadline) {
            $read = null;
            $write = [];
            $except = null;
            foreach ($pending as $entry) {
                $write[] = $entry['sock'];
            }
            $ready = @stream_select($read, $write, $except, 0, 100000);
            if ($ready === false || $ready === 0) {
                continue;
            }
            foreach ($write as $sock) {
                $id = (int) $sock;
                if (!isset($pending[$id])) {
                    continue;
                }
                if (@stream_socket_get_name($sock, true) !== false) {
                    $open[$pending[$id]['ip']] = true;
                }
                @fclose($sock);
                unset($pending[$id]);
            }
        }
        foreach ($pending as $entry) {
            @fclose($entry['sock']);
        }
    }
    return array_values(array_filter($ips, fn (string $ip): bool => isset($open[$ip])));
}

/**
 * Create or update an asset from SSH facts. Manual fields are left alone.
 * Returns ['asset' => row, 'created' => bool].
 */
function find_ssh_existing_asset(array $fact): ?array
{
    $row = db_one('SELECT * FROM assets WHERE ip = ? AND is_demo = 0 ORDER BY created_at ASC LIMIT 1', [(string) $fact['ip']]);
    if (!$row) {
        $row = db_one('SELECT * FROM assets WHERE hostname = ? AND is_demo = 0 ORDER BY created_at ASC LIMIT 1', [$fact['hostname']]);
    }
    return $row ?: null;
}

function save_ssh_fact(array $fact, string $scanId, ?string $credentialId): array
{
    $now = now_iso();
    $ip = (string) $fact['ip'];
    $row = find_ssh_existing_asset($fact);
    $fields = [
        'hostname' => mb_substr((string) $fact['hostname'], 0, 255),
        'type' => (string) $fact['type'],
        'manufacturer' => $fact['manufacturer'],
        'model' => $fact['model'] !== null ? mb_substr((string) $fact['model'], 0, 200) : null,
        'serial' => $fact['serial'] !== null ? mb_substr((string) $fact['serial'], 0, 200) : null,
        'os' => $fact['os'] !== null ? mb_substr((string) $fact['os'], 0, 200) : null,
        'os_version' => $fact['os_version'] !== null ? mb_substr((string) $fact['os_version'], 0, 120) : null,
        'cpu_model' => $fact['cpu_model'] !== null ? mb_substr((string) $fact['cpu_model'], 0, 200) : null,
        'cpu_cores' => $fact['cpu_cores'],
        'memory_gb' => $fact['memory_gb'],
        'disk_gb' => $fact['disk_gb'],
    ];
    if (!$row) {
        $id = insert_asset(array_merge($fields, [
            'ip' => $ip,
            'status' => 'online',
            'sources' => json_enc(['ssh']),
            'tags' => json_enc([]),
            'notes' => '',
            'last_seen' => $now,
            'last_scan_id' => $scanId,
            'updated_at' => $now,
        ]));
        return ['asset' => get_asset_row($id), 'created' => true];
    }
    $manual = asset_manual_state_from_row($row);
    $manualFields = is_array($manual['manualFields'] ?? null) ? $manual['manualFields'] : [];
    $updates = [];
    foreach ($fields as $column => $value) {
        if ($value === null || in_array($column, $manualFields, true)) {
            continue;
        }
        $updates[$column] = $value;
    }
    if (!in_array('status', $manualFields, true)) {
        $updates['status'] = 'online';
    }
    $sources = json_dec($row['sources'] ?? '', []);
    if (!is_array($sources)) {
        $sources = [];
    }
    if (!in_array('ssh', $sources, true)) {
        $sources[] = 'ssh';
    }
    $updates['sources'] = json_enc($sources);
    $updates['last_seen'] = $now;
    $updates['last_scan_id'] = $scanId;
    $updates['updated_at'] = $now;
    $sets = [];
    $params = [];
    foreach ($updates as $column => $value) {
        $sets[] = "$column = ?";
        $params[] = $value;
    }
    $params[] = $row['id'];
    q('UPDATE assets SET ' . implode(', ', $sets) . ' WHERE id = ?', $params);
    if ($credentialId !== null) {
        // Remember which profile last worked on this host (same idea as the Node app).
        touch_credential($credentialId);
    }
    return ['asset' => get_asset_row($row['id']), 'created' => false];
}

function touch_credential(string $credentialId): void
{
    q('UPDATE credentials SET last_used_at = ? WHERE id = ?', [now_iso(), $credentialId]);
}

/** Run one queued live SSH scan. Called by scripts/scan-worker.php. */
function run_ssh_scan(string $scanId): void
{
    $scan = get_scan($scanId);
    if (!$scan) {
        throw new RuntimeException("Scan $scanId not found.");
    }
    try {
        $protocols = is_array($scan['protocols']) ? $scan['protocols'] : [];
        $supported = php_live_scan_protocols();
        if (!in_array('ssh', $supported, true) || in_array('ssh', $protocols, true) === false) {
            throw new RuntimeException('Live SSH scans are not available on this server. Use the Node app or portable app.');
        }
        $unsupported = array_diff($protocols, $supported);
        if ($unsupported) {
            throw new RuntimeException('Live ' . strtoupper(implode('/', $unsupported)) . ' scans are not available on the web form.');
        }
        $credential = null;
        foreach ($scan['credentialIds'] as $cid) {
            if (!is_string($cid)) {
                continue;
            }
            $candidate = db_one('SELECT * FROM credentials WHERE id = ? AND protocol = ?', [$cid, 'ssh']);
            if ($candidate) {
                $credential = $candidate;
                break;
            }
        }
        if (!$credential) {
            throw new RuntimeException('Select an SSH credential profile for a live SSH scan.');
        }
        $cfg = ssh_config_from_credential($credential);
        $port = (int) $cfg['port'];
        $now = now_iso();
        scan_update($scanId, ['status' => 'running', 'progress' => 5, 'phase' => 'Resolving target', 'started_at' => $now, 'error' => null]);
        scan_log($scanId, "Live SSH scan started for {$scan['target']} using {$credential['name']} (port $port).");
        touch_credential((string) $credential['id']);

        $expanded = expand_scan_target((string) $scan['target']);
        $ips = $expanded['ips'];
        if (!$ips) {
            throw new RuntimeException('The target did not resolve to any IPv4 address.');
        }
        if ($expanded['kind'] === 'hostname') {
            scan_log($scanId, "{$scan['target']} resolved to " . implode(', ', $ips) . '.');
        }
        $isRange = in_array($expanded['kind'], ['cidr', 'range'], true) || count($ips) > 1;
        if ($isRange) {
            scan_log($scanId, 'Range scan: found devices wait for review. Nothing is added to the inventory until you select Add for a device.');
        }

        scan_update($scanId, ['progress' => 15, 'phase' => 'Probing TCP port ' . $port]);
        scan_log($scanId, 'Checking ' . count($ips) . ' address' . (count($ips) === 1 ? '' : 'es') . " for an open TCP port $port.");
        $candidates = tcp_probe_ips($ips, $port, 1.2);
        scan_log($scanId, count($candidates) . ' host' . (count($candidates) === 1 ? '' : 's') . " with port $port open.");

        $discovered = 0;
        $updated = 0;
        $pending = 0;
        $errorsShown = 0;
        $total = max(1, count($candidates));
        $done = 0;
        foreach ($candidates as $ip) {
            try {
                $fact = ssh_collect($ip, $cfg);
                if ($fact === null) {
                    scan_log($scanId, "SSH $ip: the session opened, but the host did not return POSIX inventory data.", 'warn');
                } elseif ($isRange && find_ssh_existing_asset($fact) === null) {
                    // A range can include guest and other non-company devices. Keep new ones for review.
                    add_scan_candidate($scanId, ['fact' => $fact, 'source' => 'ssh', 'sshCredentialId' => (string) $credential['id']]);
                    $pending++;
                    scan_log($scanId, "SSH $ip: {$fact['hostname']} · {$fact['type']} · waiting for review (not added).", 'info');
                } else {
                    $saved = save_ssh_fact($fact, $scanId, (string) $credential['id']);
                    if ($saved['created']) {
                        $discovered++;
                        add_activity('discovery', 'New asset discovered', "{$fact['hostname']} · $ip · via SSH", $saved['asset']['id']);
                    } else {
                        $updated++;
                    }
                    scan_log($scanId, "SSH $ip: {$fact['hostname']} · {$fact['type']} · " . ($fact['os'] ?? 'OS unknown') . '.', 'success');
                }
            } catch (\Throwable $e) {
                if ($errorsShown < 5) {
                    $errorsShown++;
                    scan_log($scanId, "SSH $ip: " . $e->getMessage(), 'warn');
                }
            } finally {
                $done++;
                scan_update($scanId, ['progress' => 20 + (int) round(($done / $total) * 72), 'discovered' => $discovered, 'updated' => $updated]);
            }
        }
        $durationMs = max(0, (int) round((microtime(true) - (float) strtotime($now)) * 1000));
        $warn = $errorsShown > 0 ? ' · some hosts failed' : '';
        $pendingText = $pending > 0 ? " · $pending waiting for review" : '';
        if ($pending > 0) {
            scan_log($scanId, "$pending device" . ($pending === 1 ? '' : 's') . ' found for review. Open the scan results and select Add for each device you want in the inventory.', 'info');
        }
        $summary = count($candidates) === 0
            ? "No hosts with TCP port $port open on {$scan['target']}."
            : "SSH scan complete · $discovered new asset" . ($discovered === 1 ? '' : 's') . " · $updated refreshed$pendingText$warn";
        scan_log($scanId, $summary, count($candidates) === 0 ? 'warn' : 'success');
        scan_update($scanId, [
            'status' => 'completed', 'progress' => 100, 'phase' => 'Completed',
            'discovered' => $discovered, 'updated' => $updated, 'completed_at' => now_iso(), 'duration_ms' => $durationMs,
        ]);
        add_activity('scan', "{$scan['name']} completed", "$discovered new · $updated refreshed$pendingText · SSH");
    } catch (\Throwable $e) {
        scan_fail($scanId, $e->getMessage());
        add_activity('scan', "{$scan['name']} failed", $e->getMessage());
    }
}

/** PHP CLI binary used to start the scan worker. Under php-fpm PHP_BINARY is not a CLI binary. */
function scan_worker_php_binary(): string
{
    $configured = trim((string) getenv('SIGHTLINE_PHP_CLI'));
    if ($configured !== '' && is_file($configured) && is_executable($configured)) {
        return $configured;
    }
    if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'cli-server') {
        $cli = PHP_BINDIR . DIRECTORY_SEPARATOR . (PHP_OS_FAMILY === 'Windows' ? 'php.exe' : 'php');
        if (is_executable($cli)) {
            return $cli;
        }
    }
    return PHP_BINARY;
}

/** Log file for background scan worker errors (created on first use). */
function scan_worker_log_file(): string
{
    $dir = dirname(__DIR__) . '/logs';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return is_dir($dir) && is_writable($dir) ? $dir . '/scan-worker.log' : sys_get_temp_dir() . '/sightline-scan-worker.log';
}

/** Start scripts/scan-worker.php in the background so the web request can return now. */
function launch_scan_worker(string $scanId): bool
{
    $worker = dirname(__DIR__) . '/scripts/scan-worker.php';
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
