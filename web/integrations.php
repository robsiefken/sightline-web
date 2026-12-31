<?php
// Scans, credentials, cloud accounts and schedules.

declare(strict_types=1);

// ── Target validation (same private ranges as the Node app) ─────────────────

function ipv4_to_int(string $ip): ?int
{
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
        return null;
    }
    $long = ip2long($ip);
    return $long === false ? null : $long;
}

function validate_scan_target($raw, string $mode): string
{
    $target = trim((string) $raw);
    if ($target === '') {
        throw new HttpError(400, 'Enter an IPv4 address, hostname, range or CIDR block, for example 192.168.10.0/24.');
    }
    $liveMessage = 'Live scans are limited to private networks (10/8, 172.16/12, 192.168/16), loopback and link-local ranges. Hostnames must resolve to private IPv4 addresses. Use Demo lab mode to preview with other addresses.';
    if (preg_match('/[a-z]/i', $target) === 1) {
        if (!is_valid_hostname($target)) {
            throw new HttpError(400, 'Enter a valid hostname or FQDN, for example server.example.local.');
        }
        if ($mode === 'live') {
            $ips = @gethostbynamel(rtrim($target, '.'));
            if (!$ips) {
                throw new HttpError(400, 'Could not resolve ' . $target . '. Check the spelling and DNS settings.');
            }
            foreach ($ips as $ip) {
                if (!is_private_ipv4($ip)) {
                    throw new HttpError(400, $liveMessage);
                }
            }
        }
        return $target;
    }
    if (str_contains($target, '/')) {
        [$ip, $prefixRaw] = array_pad(explode('/', $target, 2), 2, '');
        $base = ipv4_to_int($ip);
        if ($base === null || !ctype_digit($prefixRaw) || (int) $prefixRaw < 8 || (int) $prefixRaw > 32) {
            throw new HttpError(400, 'Invalid CIDR block. Example: 192.168.10.0/24.');
        }
        $prefix = (int) $prefixRaw;
        $size = 1 << (32 - $prefix);
        $network = long2ip($base - ($base % $size));
        $broadcast = long2ip($base - ($base % $size) + $size - 1);
        if ($mode === 'live' && (!is_private_ipv4($network) || !is_private_ipv4($broadcast))) {
            throw new HttpError(400, $liveMessage);
        }
        return $target;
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
        if ($mode === 'live' && (!is_private_ipv4($startRaw) || !is_private_ipv4($endRaw))) {
            throw new HttpError(400, $liveMessage);
        }
        return $target;
    }
    if (ipv4_to_int($target) === null) {
        throw new HttpError(400, 'Invalid IPv4 address. Example: 192.168.10.25.');
    }
    if ($mode === 'live' && !is_private_ipv4($target)) {
        throw new HttpError(400, $liveMessage);
    }
    return $target;
}

function normalize_protocols($raw, string $profile): array
{
    $valid = ['snmp', 'lldp', 'wmi', 'ssh'];
    $source = is_array($raw) && $raw ? $raw : (default_protocols()[$profile] ?? ['snmp']);
    $protocols = array_values(array_filter($valid, fn (string $p): bool => in_array($p, $source, true)));
    if (!$protocols) {
        throw new HttpError(400, 'Select at least one collection protocol (SNMP, LLDP, WMI or SSH).');
    }
    if (in_array('lldp', $protocols, true) && !in_array('snmp', $protocols, true)) {
        array_unshift($protocols, 'snmp');
    }
    return $protocols;
}

// ── Scans ───────────────────────────────────────────────────────────────────

function scan_from_row(array $row): array
{
    return [
        'id' => $row['id'],
        'name' => $row['name'],
        'target' => $row['target'],
        'profile' => $row['profile'],
        'mode' => $row['mode'],
        'protocols' => json_dec($row['protocols'], []),
        'credentialIds' => json_dec($row['credential_ids'], []),
        'status' => $row['status'],
        'progress' => (int) $row['progress'],
        'phase' => $row['phase'],
        'discovered' => (int) $row['discovered'],
        'updated' => (int) $row['updated'],
        'failed' => (int) $row['failed'],
        'startedAt' => $row['started_at'] ?? null,
        'completedAt' => $row['completed_at'] ?? null,
        'durationMs' => isset($row['duration_ms']) ? (int) $row['duration_ms'] : null,
        'logs' => json_dec($row['logs'], []),
        'error' => $row['error'] ?? null,
        'createdAt' => $row['created_at'],
        'pendingCandidates' => (int) ($row['pending_candidates'] ?? 0),
    ];
}

const SCAN_SELECT_SQL = "SELECT scans.*, (SELECT COUNT(*) FROM scan_candidates c WHERE c.scan_id = scans.id AND c.status = 'pending') AS pending_candidates FROM scans";

function get_scan(string $id): ?array
{
    $row = db_one(SCAN_SELECT_SQL . ' WHERE id = ?', [$id]);
    return $row ? scan_from_row($row) : null;
}

function list_scans(int $limit = 100): array
{
    $rows = db_all(SCAN_SELECT_SQL . ' ORDER BY created_at DESC, id DESC LIMIT ' . max(1, $limit));
    return array_map('scan_from_row', $rows);
}

function insert_scan(array $fields): string
{
    $id = $fields['id'] ?? new_id('scan');
    q(
        'INSERT INTO scans (id, name, target, profile, mode, protocols, credential_ids, status, progress, phase, discovered, updated, failed, started_at, completed_at, duration_ms, logs, error, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [
            $id, $fields['name'], $fields['target'], $fields['profile'], $fields['mode'],
            json_enc($fields['protocols'] ?? []), json_enc($fields['credentialIds'] ?? []),
            $fields['status'], $fields['progress'] ?? 0, $fields['phase'] ?? 'Queued',
            $fields['discovered'] ?? 0, $fields['updated'] ?? 0, $fields['failed'] ?? 0,
            $fields['started_at'] ?? null, $fields['completed_at'] ?? null, $fields['duration_ms'] ?? null,
            json_enc($fields['logs'] ?? []), $fields['error'] ?? null, now_iso(),
        ]
    );
    return $id;
}

function handle_scans_list(): void
{
    require_any_permission(['discovery.view', 'discovery.run']);
    $items = list_scans(100);
    $active = array_values(array_filter($items, fn (array $s): bool => in_array($s['status'], ['running', 'queued'], true)));
    json_out(['items' => $items, 'active' => $active]);
}

function handle_scan_get(string $id): void
{
    require_any_permission(['discovery.view', 'discovery.run']);
    $scan = get_scan($id);
    if (!$scan) {
        throw new HttpError(404, 'Scan not found.');
    }
    json_out($scan);
}

// ── Found devices (range scan candidates) ───────────────────────────────────

function scan_candidate_from_row(array $row): array
{
    $payload = json_dec($row['payload'] ?? null, []);
    $payload = is_array($payload) ? $payload : [];
    $fact = is_array($payload['fact'] ?? null) ? $payload['fact'] : [];
    $source = is_string($payload['source'] ?? null) ? $payload['source'] : null;
    $sources = is_array($fact['sources'] ?? null) ? array_values($fact['sources']) : ($source !== null ? [$source] : []);
    $type = is_string($fact['type'] ?? null) && is_known_asset_type($fact['type']) ? $fact['type'] : 'unknown';
    return [
        'id' => $row['id'],
        'scanId' => $row['scan_id'],
        'status' => $row['status'],
        'assetId' => $row['asset_id'] ?? null,
        'createdAt' => $row['created_at'],
        'resolvedAt' => $row['resolved_at'] ?? null,
        'hostname' => (string) (($fact['hostname'] ?? '') !== '' ? $fact['hostname'] : (($fact['ip'] ?? '') !== '' ? $fact['ip'] : 'unknown')),
        'ip' => $fact['ip'] ?? null,
        'mac' => $fact['mac'] ?? null,
        'type' => $type,
        'manufacturer' => $fact['manufacturer'] ?? null,
        'model' => $fact['model'] ?? null,
        'serial' => $fact['serial'] ?? null,
        'os' => $fact['os'] ?? null,
        'osVersion' => $fact['os_version'] ?? ($fact['osVersion'] ?? null),
        'firmware' => $fact['firmware'] ?? null,
        'sources' => $sources,
        'tags' => is_array($fact['tags'] ?? null) ? array_values($fact['tags']) : [],
        'notes' => is_string($fact['notes'] ?? null) ? $fact['notes'] : '',
        'openPorts' => is_array($fact['openPorts'] ?? null) ? array_values($fact['openPorts']) : [],
    ];
}

function list_scan_candidates(string $scanId): array
{
    $rows = db_all('SELECT * FROM scan_candidates WHERE scan_id = ? ORDER BY created_at ASC, id ASC', [$scanId]);
    return array_map('scan_candidate_from_row', $rows);
}

function add_scan_candidate(string $scanId, array $payload): string
{
    $id = new_id('cand');
    q(
        'INSERT INTO scan_candidates (id, scan_id, status, payload, created_at) VALUES (?, ?, ?, ?, ?)',
        [$id, $scanId, 'pending', json_enc($payload), now_iso()]
    );
    return $id;
}

function handle_scan_candidates_list(string $scanId): void
{
    require_any_permission(['discovery.view', 'discovery.run']);
    if (!get_scan($scanId)) {
        throw new HttpError(404, 'Scan not found.');
    }
    json_out(['items' => list_scan_candidates($scanId)]);
}

function handle_scan_candidate_add(string $scanId, string $candidateId): void
{
    require_permission('discovery.run');
    if (!get_scan($scanId)) {
        throw new HttpError(404, 'Scan not found.');
    }
    $row = db_one('SELECT * FROM scan_candidates WHERE scan_id = ? AND id = ?', [$scanId, $candidateId]);
    if (!$row) {
        throw new HttpError(404, 'Found device not found.');
    }
    if ($row['status'] === 'ignored') {
        throw new HttpError(400, 'This device was dismissed from the scan results.');
    }
    if ($row['status'] === 'added' && !empty($row['asset_id'])) {
        $existing = get_asset((string) $row['asset_id']);
        if ($existing !== null) {
            json_out(['asset' => $existing, 'candidate' => scan_candidate_from_row($row)]);
        }
    }
    $payload = json_dec($row['payload'] ?? null, []);
    $fact = is_array($payload['fact'] ?? null) ? $payload['fact'] : null;
    if ($fact === null || !isset($fact['ip'], $fact['hostname'])) {
        throw new HttpError(400, 'This found device has no saved facts.');
    }
    $source = is_string($payload['source'] ?? null) ? $payload['source'] : 'ssh';
    if ($source !== 'ssh') {
        throw new HttpError(400, 'This web form can only add SSH devices.');
    }
    $credentialId = is_string($payload['sshCredentialId'] ?? null) ? $payload['sshCredentialId'] : null;
    $saved = save_ssh_fact($fact, $scanId, $credentialId);
    $assetId = (string) $saved['asset']['id'];
    $now = now_iso();
    q("UPDATE scan_candidates SET status = 'added', asset_id = ?, resolved_at = ? WHERE scan_id = ? AND id = ?", [$assetId, $now, $scanId, $candidateId]);
    if ($saved['created']) {
        add_activity('discovery', 'New asset discovered', "{$fact['hostname']} · {$fact['ip']} · via SSH", $assetId);
    }
    $r = req_scan_candidate_row($scanId, $candidateId);
    json_out(['asset' => get_asset($assetId), 'candidate' => scan_candidate_from_row($r)]);
}

function req_scan_candidate_row(string $scanId, string $candidateId): array
{
    $row = db_one('SELECT * FROM scan_candidates WHERE scan_id = ? AND id = ?', [$scanId, $candidateId]);
    if (!$row) {
        throw new HttpError(404, 'Found device not found.');
    }
    return $row;
}

function handle_scan_candidate_ignore(string $scanId, string $candidateId): void
{
    require_permission('discovery.run');
    if (!get_scan($scanId)) {
        throw new HttpError(404, 'Scan not found.');
    }
    $row = req_scan_candidate_row($scanId, $candidateId);
    if ($row['status'] === 'added') {
        throw new HttpError(400, 'This device is already in the inventory.');
    }
    if ($row['status'] !== 'ignored') {
        q("UPDATE scan_candidates SET status = 'ignored', resolved_at = ? WHERE scan_id = ? AND id = ?", [now_iso(), $scanId, $candidateId]);
        $row = req_scan_candidate_row($scanId, $candidateId);
    }
    json_out(['candidate' => scan_candidate_from_row($row)]);
}

function create_demo_scan(string $name, string $target, string $profile, array $protocols, array $credentialIds): array
{
    $now = now_iso();
    $startedAt = $now;
    $logT = $now;
    $logs = [
        ['t' => $logT, 'message' => "Demo lab scan started for $target. No packets are sent.", 'level' => 'info'],
        ['t' => $logT, 'message' => 'Lab devices simulated: 3 found (1 switch, 1 printer, 1 workstation).', 'level' => 'success'],
        ['t' => $logT, 'message' => 'Demo sweep completed.', 'level' => 'success'],
    ];
    $octet = '10';
    if (filter_var($target, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
        $parts = explode('.', $target);
        $octet = $parts[3];
    }
    $logBase = 20 + ((int) $octet % 200);
    $defs = [
        ['hostname' => "DEMO-{$octet}-SW", 'ip' => "192.168.50." . min(254, $logBase), 'type' => 'switch', 'manufacturer' => 'TP-Link', 'model' => 'TL-SG3428', 'status' => 'online', 'criticality' => 'high', 'sources' => ['snmp'], 'notes' => 'Demo lab sample switch. No packets were sent.'],
        ['hostname' => "demo-printer-{$octet}", 'ip' => "192.168.50." . min(254, $logBase + 1), 'type' => 'printer', 'manufacturer' => 'HP', 'model' => 'LaserJet Pro M404dn', 'status' => 'warning', 'criticality' => 'low', 'sources' => ['snmp', 'network'], 'notes' => 'Demo lab sample printer. No packets were sent.'],
        ['hostname' => "demo-pc-{$octet}", 'ip' => "192.168.50." . min(254, $logBase + 2), 'type' => 'workstation', 'manufacturer' => 'Dell', 'model' => 'OptiPlex 7010', 'status' => 'online', 'criticality' => 'medium', 'sources' => ['network'], 'notes' => 'Demo lab sample workstation. No packets were sent.'],
    ];
    $created = [];
    foreach ($defs as $def) {
        $existing = db_one('SELECT id FROM assets WHERE hostname = ? AND is_demo = 1', [$def['hostname']]);
        if ($existing) {
            q('UPDATE assets SET last_seen = ?, updated_at = ? WHERE id = ?', [$now, $now, $existing['id']]);
            $created[] = $existing['id'];
            continue;
        }
        $fields = [
            'hostname' => $def['hostname'], 'ip' => $def['ip'], 'type' => $def['type'],
            'manufacturer' => $def['manufacturer'], 'model' => $def['model'], 'status' => $def['status'],
            'criticality' => $def['criticality'], 'sources' => json_enc($def['sources']),
            'notes' => $def['notes'], 'is_demo' => 1,
            'open_ports' => json_enc([['port' => 80, 'protocol' => 'tcp', 'service' => 'http'], ['port' => 443, 'protocol' => 'tcp', 'service' => 'https']]),
        ];
        if ($def['type'] === 'printer') {
            $fields['open_ports'] = json_enc([['port' => 9100, 'protocol' => 'tcp', 'service' => 'pdl-datastream'], ['port' => 631, 'protocol' => 'tcp', 'service' => 'ipp']]);
        }
        $id = insert_asset($fields);
        $created[] = $id;
        if ($def['type'] === 'printer') {
            $finding = db_one("SELECT id FROM findings WHERE asset_id = ? AND title = 'Demo: printer supply is low' AND status = 'open'", [$id]);
            if (!$finding) {
                q(
                    'INSERT INTO findings (id, asset_id, title, description, severity, category, remediation, status, detected_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [new_id('fnd'), $id, 'Demo: printer supply is low', 'Demo lab data shows a low toner supply on the sample printer.', 'medium', 'Printer health', 'Replace the toner cartridge.', 'open', $now]
                );
            }
        }
    }
    add_activity('scan', "Demo scan started: $name", "$target · " . implode(', ', array_map('strtoupper', $protocols)) . ' · ' . (profile_labels()[$profile] ?? $profile));
    $scanId = insert_scan([
        'name' => $name, 'target' => $target, 'profile' => $profile, 'mode' => 'demo',
        'protocols' => $protocols, 'credentialIds' => $credentialIds, 'status' => 'completed', 'progress' => 100,
        'phase' => 'Completed', 'discovered' => count($created), 'updated' => 0, 'failed' => 0,
        'started_at' => $startedAt, 'completed_at' => now_iso(), 'duration_ms' => 900, 'logs' => $logs, 'error' => null,
    ]);
    return get_scan($scanId);
}

function handle_scan_create(): void
{
    require_permission('discovery.run');
    $body = read_json_body();
    $target = required_field($body['target'] ?? null, 'Target', 253);
    $mode = ($body['mode'] ?? 'live') === 'demo' ? 'demo' : 'live';
    $profile = array_key_exists((string) ($body['profile'] ?? ''), profile_labels()) ? (string) $body['profile'] : 'custom';
    $protocols = normalize_protocols($body['protocols'] ?? null, $profile);
    $target = validate_scan_target($target, $mode);
    $credentialIds = [];
    if (is_array($body['credentialIds'] ?? null)) {
        foreach (array_unique($body['credentialIds']) as $cid) {
            if (is_string($cid) && db_one('SELECT id FROM credentials WHERE id = ?', [$cid])) {
                $credentialIds[] = $cid;
            }
        }
    }
    $name = str_field($body['name'] ?? '', 80) ?: ($target . ($mode === 'demo' ? ' demo sweep' : ' sweep'));
    if ($mode === 'demo') {
        $scan = create_demo_scan($name, $target, $profile, $protocols, $credentialIds);
        json_out(['scan' => $scan], 201);
    }
    // Live scans: the PHP site can run SSH scans with its background worker.
    $supported = php_live_scan_protocols();
    if (!$supported) {
        throw new HttpError(400, 'Live scans are not available on this server. Use Demo lab mode to preview assets, or run live scans in the Node app or portable app.');
    }
    $unsupported = array_values(array_diff($protocols, $supported));
    if ($unsupported) {
        throw new HttpError(400, 'Live ' . strtoupper(implode('/', $unsupported)) . ' scans are not available on the web form. Use ' . strtoupper(implode(', ', $supported)) . ' here, or run this scan in the Node app or portable app.');
    }
    // Check the target can be expanded before the scan is created (max 1024 addresses).
    expand_scan_target($target);
    $credential = null;
    foreach ($credentialIds as $cid) {
        $candidate = db_one('SELECT * FROM credentials WHERE id = ? AND protocol = ?', [$cid, 'ssh']);
        if ($candidate) {
            $credential = $candidate;
            break;
        }
    }
    if (!$credential) {
        throw new HttpError(400, 'Select an SSH credential profile for a live SSH scan.');
    }
    $port = ssh_config_from_credential($credential)['port'];
    $now = now_iso();
    $message = "SSH scan queued for $target. The server worker will check TCP port $port and collect facts over SSH.";
    $scanId = insert_scan([
        'name' => $name, 'target' => $target, 'profile' => $profile, 'mode' => 'live',
        'protocols' => ['ssh'], 'credentialIds' => [(string) $credential['id']], 'status' => 'queued', 'progress' => 0,
        'phase' => 'Queued', 'discovered' => 0, 'updated' => 0, 'failed' => 0,
        'started_at' => null, 'completed_at' => null, 'duration_ms' => null,
        'logs' => [['t' => $now, 'message' => $message, 'level' => 'info']], 'error' => null,
    ]);
    add_activity('scan', "Scan started: $name", "$target · SSH · " . (profile_labels()[$profile] ?? $profile));
    if (!launch_scan_worker($scanId)) {
        scan_fail($scanId, 'The server could not start the background scan worker. Check that the PHP CLI binary can run scripts/scan-worker.php.');
    }
    json_out(['scan' => get_scan($scanId)], 201);
}

// ── Credentials ─────────────────────────────────────────────────────────────

const KIND_PROTOCOL = ['snmp_v2c' => 'snmp', 'snmp_v3' => 'snmp', 'ssh_password' => 'ssh', 'ssh_key' => 'ssh', 'wmi' => 'wmi'];

function credential_from_row(array $row): array
{
    return [
        'id' => $row['id'],
        'name' => $row['name'],
        'protocol' => $row['protocol'],
        'kind' => $row['kind'],
        'hostHint' => $row['host_hint'] ?? null,
        'username' => $row['username'] ?? null,
        'summary' => $row['summary'] ?? '',
        'fields' => json_dec($row['meta'], []),
        'isDemo' => (bool) $row['is_demo'],
        'lastUsedAt' => $row['last_used_at'] ?? null,
        'lastTestStatus' => $row['last_test_status'] ?? null,
        'lastTestMessage' => $row['last_test_message'] ?? null,
        'createdAt' => $row['created_at'],
    ];
}

function connector_runtime(): array
{
    return [
        'wmi' => [
            'backend' => null,
            'command' => null,
            'note' => 'WMI probes run from the Node app or portable app, not from the PHP site.',
            'setupCommand' => null,
        ],
    ];
}

function handle_credentials_list(): void
{
    require_any_permission(['integrations.view', 'integrations.manage', 'discovery.run']);
    $rows = db_all('SELECT * FROM credentials ORDER BY created_at DESC');
    json_out(['items' => array_map('credential_from_row', $rows), 'runtime' => connector_runtime()]);
}

function handle_credential_create(): void
{
    require_permission('integrations.manage');
    $body = read_json_body();
    $name = required_field($body['name'] ?? null, 'Profile name', 80);
    $kind = str_field($body['kind'] ?? '', 20);
    if (!isset(KIND_PROTOCOL[$kind])) {
        throw new HttpError(400, 'Choose a valid credential type.');
    }
    $protocol = KIND_PROTOCOL[$kind];
    $hostHint = str_field($body['hostHint'] ?? '', 253) ?: null;
    $usernameRaw = str_field($body['username'] ?? '', 120);
    $fieldsIn = is_array($body['fields'] ?? null) ? $body['fields'] : [];
    $secretIn = is_array($body['secret'] ?? null) ? $body['secret'] : [];
    $portRaw = (int) ($fieldsIn['port'] ?? 0);
    if ($portRaw === 0) {
        $portRaw = in_array($kind, ['snmp_v2c', 'snmp_v3'], true) ? 161 : (in_array($kind, ['ssh_password', 'ssh_key'], true) ? 22 : 0);
    }
    if ($portRaw && ($portRaw < 1 || $portRaw > 65535)) {
        throw new HttpError(400, 'Port must be between 1 and 65535.');
    }
    $username = $usernameRaw !== '' ? $usernameRaw : null;
    $meta = [];
    $secret = [];
    $summary = '';
    if ($kind === 'snmp_v2c') {
        $community = required_field($secretIn['community'] ?? null, 'Community string', 200);
        $meta = ['port' => (string) ($portRaw ?: 161)];
        $secret = ['community' => $community];
        $summary = 'Community · ' . mask_secret($community);
        $username = null;
    } elseif ($kind === 'snmp_v3') {
        $username = required_field($usernameRaw, 'SNMPv3 username', 80);
        $securityLevel = in_array($fieldsIn['securityLevel'] ?? '', ['noAuthNoPriv', 'authNoPriv', 'authPriv'], true) ? $fieldsIn['securityLevel'] : 'authPriv';
        $authProtocols = ['md5', 'sha', 'sha224', 'sha256', 'sha384', 'sha512'];
        $privProtocols = ['des', 'aes', 'aes256b', 'aes256r'];
        $authProtocol = in_array($fieldsIn['authProtocol'] ?? '', $authProtocols, true) ? $fieldsIn['authProtocol'] : 'sha';
        $privProtocol = in_array($fieldsIn['privProtocol'] ?? '', $privProtocols, true) ? $fieldsIn['privProtocol'] : 'aes';
        $meta = ['port' => (string) ($portRaw ?: 161), 'securityLevel' => $securityLevel, 'authProtocol' => $authProtocol, 'privProtocol' => $privProtocol];
        foreach (['authKey', 'privKey'] as $k) {
            if (is_string($secretIn[$k] ?? null) && $secretIn[$k] !== '') {
                $secret[$k] = $secretIn[$k];
            }
        }
        $summary = "SNMPv3 · $username · $securityLevel";
    } elseif ($kind === 'ssh_password') {
        if ($username === null) {
            throw new HttpError(400, 'SSH username is required.');
        }
        $meta = ['port' => (string) ($portRaw ?: 22)];
        if (is_string($secretIn['password'] ?? null) && $secretIn['password'] !== '') {
            $secret['password'] = $secretIn['password'];
        }
        $summary = "SSH password · $username@{$meta['port']}";
    } elseif ($kind === 'ssh_key') {
        if ($username === null) {
            throw new HttpError(400, 'SSH username is required.');
        }
        $meta = ['port' => (string) ($portRaw ?: 22)];
        if (is_string($secretIn['privateKey'] ?? null) && $secretIn['privateKey'] !== '') {
            $secret['privateKey'] = $secretIn['privateKey'];
        }
        if (is_string($secretIn['passphrase'] ?? null) && $secretIn['passphrase'] !== '') {
            $secret['passphrase'] = $secretIn['passphrase'];
        }
        $summary = "SSH key · $username@{$meta['port']}";
    } else {
        $username = required_field($usernameRaw, 'WMI username', 120);
        if (is_string($fieldsIn['domain'] ?? null) && trim($fieldsIn['domain']) !== '') {
            $meta['domain'] = str_field($fieldsIn['domain'], 120);
        }
        if (is_string($secretIn['password'] ?? null) && $secretIn['password'] !== '') {
            $secret['password'] = $secretIn['password'];
        }
        $summary = 'WMI · ' . ($meta['domain'] ?? '') . ($meta['domain'] ? '\\' : '') . $username;
    }
    $id = new_id('cred');
    q(
        'INSERT INTO credentials (id, name, protocol, kind, host_hint, username, summary, meta, secret_encrypted, is_demo, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?)',
        [$id, $name, $protocol, $kind, $hostHint, $username, $summary, json_enc($meta), encrypt_secret(json_enc($secret)), now_iso()]
    );
    add_activity('system', 'Credential profile added', "$name · " . strtoupper($protocol));
    json_out(['credential' => credential_from_row(db_one('SELECT * FROM credentials WHERE id = ?', [$id]))], 201);
}

function handle_credential_delete(string $id): void
{
    require_permission('integrations.manage');
    $row = db_one('SELECT * FROM credentials WHERE id = ?', [$id]);
    if (!$row) {
        throw new HttpError(404, 'Credential profile not found.');
    }
    q('DELETE FROM credentials WHERE id = ?', [$id]);
    add_activity('system', 'Credential profile removed', $row['name']);
    json_out(['ok' => true]);
}

function handle_credential_test(string $id): void
{
    require_permission('integrations.manage');
    $row = db_one('SELECT * FROM credentials WHERE id = ?', [$id]);
    if (!$row) {
        throw new HttpError(404, 'Credential profile not found.');
    }
    if (in_array($row['kind'], ['ssh_password', 'ssh_key'], true)) {
        $host = trim((string) ($row['host_hint'] ?? ''));
        if ($host === '') {
            $result = ['ok' => false, 'message' => 'Add a host name or IP address to this SSH profile so the test knows where to connect.'];
        } else {
            $result = ssh_test_connection($host, ssh_config_from_credential($row));
        }
        q('UPDATE credentials SET last_test_status = ?, last_test_message = ? WHERE id = ?', [$result['ok'] ? 'ok' : 'failed', mb_substr($result['message'], 0, 500), $id]);
        json_out($result);
    }
    json_out(['ok' => false, 'message' => 'SNMP and WMI credential tests run from the Node app or portable app. SSH profiles can be tested here.']);
}

// ── Cloud accounts ──────────────────────────────────────────────────────────

function cloud_from_row(array $row): array
{
    return [
        'id' => $row['id'],
        'provider' => $row['provider'],
        'name' => $row['name'],
        'accountId' => $row['account_id'],
        'regions' => json_dec($row['regions'], []),
        'summary' => $row['summary'] ?? '',
        'status' => $row['status'],
        'assetCount' => (int) $row['asset_count'],
        'lastSync' => $row['last_sync'] ?? null,
        'lastError' => $row['last_error'] ?? null,
        'isDemo' => (bool) $row['is_demo'],
        'fields' => json_dec($row['meta'], []),
        'createdAt' => $row['created_at'],
    ];
}

function parse_regions($regions): array
{
    if (is_array($regions)) {
        return array_values(array_unique(array_filter(array_map(fn ($r): string => trim((string) $r), $regions))));
    }
    if (is_string($regions) && trim($regions) !== '') {
        return array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,]+/', $regions) ?: []))));
    }
    return [];
}

function handle_cloud_list(): void
{
    require_any_permission(['integrations.view', 'integrations.manage']);
    $rows = db_all('SELECT * FROM cloud_accounts ORDER BY created_at DESC');
    json_out(['items' => array_map('cloud_from_row', $rows), 'runtime' => connector_runtime()]);
}

function handle_cloud_create(): void
{
    require_permission('integrations.manage');
    $body = read_json_body();
    $provider = str_field($body['provider'] ?? '', 20);
    if (!in_array($provider, ['aws', 'azure', 'gcp'], true)) {
        throw new HttpError(400, 'Choose a valid cloud provider.');
    }
    $name = required_field($body['name'] ?? null, 'Account name', 80);
    $fields = is_array($body['fields'] ?? null) ? $body['fields'] : [];
    $regions = parse_regions($body['regions'] ?? ($fields['regions'] ?? []));
    $accountId = str_field($body['accountId'] ?? '', 160);
    $meta = [];
    $summary = '';
    if ($provider === 'aws') {
        $accessKeyId = required_field($fields['accessKeyId'] ?? null, 'Access key ID', 200);
        $secretAccessKey = required_field($fields['secretAccessKey'] ?? null, 'Secret access key', 300);
        if (!$regions) {
            $regions = ['us-east-1'];
        }
        $accountId = $accountId ?: 'AWS account';
        $meta = ['accessKeyHint' => mask_secret($accessKeyId)];
        $summary = 'Read-only IAM key · ' . mask_secret($accessKeyId);
        $secret = ['accessKeyId' => $accessKeyId, 'secretAccessKey' => $secretAccessKey];
    } elseif ($provider === 'azure') {
        $tenantId = required_field($fields['tenantId'] ?? null, 'Tenant ID', 100);
        $clientId = required_field($fields['clientId'] ?? null, 'Client ID', 100);
        $clientSecret = required_field($fields['clientSecret'] ?? null, 'Client secret', 400);
        $subscriptionId = required_field($fields['subscriptionId'] ?? null, 'Subscription ID', 100);
        $accountId = $subscriptionId;
        $meta = ['tenantId' => $tenantId, 'clientId' => $clientId, 'subscriptionId' => $subscriptionId];
        $summary = 'Reader role · App registration';
        $secret = ['tenantId' => $tenantId, 'clientId' => $clientId, 'clientSecret' => $clientSecret, 'subscriptionId' => $subscriptionId];
    } else {
        $rawKey = $fields['serviceAccountJson'] ?? null;
        $parsed = is_string($rawKey) ? json_dec($rawKey, null) : (is_array($rawKey) ? $rawKey : null);
        if (!is_array($parsed)) {
            throw new HttpError(400, 'The service account key must be valid JSON. Paste the full JSON key file.');
        }
        if (empty($parsed['client_email']) || empty($parsed['private_key'])) {
            throw new HttpError(400, 'The service account key is missing client_email or private_key.');
        }
        $projectId = str_field($fields['projectId'] ?? '', 100) ?: str_field($parsed['project_id'] ?? '', 100);
        if ($projectId === '') {
            throw new HttpError(400, 'Project ID is required.');
        }
        $accountId = $projectId;
        $meta = ['projectId' => $projectId, 'clientEmail' => (string) $parsed['client_email']];
        $summary = 'Read-only service account · Compute Viewer';
        $secret = ['serviceAccountJson' => json_enc($parsed), 'projectId' => $projectId];
        $regions = [];
    }
    $id = new_id('cloud');
    q(
        'INSERT INTO cloud_accounts (id, provider, name, account_id, regions, summary, meta, credential_encrypted, status, asset_count, is_demo, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, ?)',
        [$id, $provider, $name, $accountId, json_enc($regions), $summary, json_enc($meta), encrypt_secret(json_enc($secret)), 'saved', now_iso()]
    );
    add_activity('cloud', 'Cloud account saved', "$name · " . strtoupper($provider) . ($regions ? ' · regions: ' . implode(', ', $regions) : ''));
    json_out(['account' => cloud_from_row(db_one('SELECT * FROM cloud_accounts WHERE id = ?', [$id]))], 201);
}

function handle_cloud_delete(string $id): void
{
    require_permission('integrations.manage');
    $row = db_one('SELECT * FROM cloud_accounts WHERE id = ?', [$id]);
    if (!$row) {
        throw new HttpError(404, 'Cloud account not found.');
    }
    q('DELETE FROM cloud_accounts WHERE id = ?', [$id]);
    add_activity('cloud', 'Cloud account removed', $row['name']);
    json_out(['ok' => true]);
}

function handle_cloud_sync(string $id): void
{
    require_permission('integrations.manage');
    if (!db_one('SELECT id FROM cloud_accounts WHERE id = ?', [$id])) {
        throw new HttpError(404, 'Cloud account not found.');
    }
    throw new HttpError(501, 'Cloud sync is not available on the PHP site. Use the Node app or portable app to sync cloud accounts.');
}

// ── Schedules ───────────────────────────────────────────────────────────────

function schedule_from_row(array $row): array
{
    return [
        'id' => $row['id'],
        'name' => $row['name'],
        'target' => $row['target'],
        'profile' => $row['profile'],
        'mode' => $row['mode'],
        'protocols' => json_dec($row['protocols'], []),
        'cadence' => $row['cadence'],
        'nextRun' => $row['next_run'] ?? null,
        'lastRun' => $row['last_run'] ?? null,
        'enabled' => (bool) $row['enabled'],
        'isDemo' => (bool) $row['is_demo'],
        'createdAt' => $row['created_at'],
    ];
}

function get_schedule(string $id): ?array
{
    $row = db_one('SELECT * FROM schedules WHERE id = ?', [$id]);
    return $row ? schedule_from_row($row) : null;
}

function handle_schedules_list(): void
{
    require_any_permission(['discovery.view', 'discovery.run']);
    $rows = db_all('SELECT * FROM schedules ORDER BY created_at DESC');
    json_out(['items' => array_map('schedule_from_row', $rows)]);
}

function handle_schedule_create(): void
{
    require_permission('discovery.run');
    $body = read_json_body();
    $target = required_field($body['target'] ?? null, 'Target', 253);
    $mode = ($body['mode'] ?? 'live') === 'demo' ? 'demo' : 'live';
    $profile = array_key_exists((string) ($body['profile'] ?? ''), profile_labels()) ? (string) $body['profile'] : 'custom';
    $protocols = normalize_protocols($body['protocols'] ?? null, $profile);
    $cadence = in_array($body['cadence'] ?? '', ['hourly', 'daily', 'weekly'], true) ? $body['cadence'] : 'daily';
    $liveMessage = 'Scheduled live scans are limited to private networks (10/8, 172.16/12, 192.168/16), loopback and link-local ranges. Hostnames must resolve to private IPv4 addresses.';
    try {
        $target = validate_scan_target($target, $mode === 'live' ? 'live' : 'demo');
    } catch (HttpError $e) {
        if ($mode === 'live' && str_contains($e->getMessage(), 'Live scans are limited')) {
            throw new HttpError(400, $liveMessage);
        }
        throw $e;
    }
    $cadenceSeconds = $cadence === 'hourly' ? 3600 : ($cadence === 'weekly' ? 7 * 86400 : 86400);
    $nextRun = gmdate('Y-m-d\TH:i:s', time() + $cadenceSeconds) . '.000Z';
    $name = str_field($body['name'] ?? '', 80) ?: "$target $cadence sweep";
    $id = new_id('sch');
    q(
        'INSERT INTO schedules (id, name, target, profile, mode, protocols, cadence, next_run, enabled, is_demo, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, 0, ?)',
        [$id, $name, $target, $profile, $mode, json_enc($protocols), $cadence, $nextRun, now_iso()]
    );
    add_activity('system', 'Schedule created', "$name · $cadence · next run $nextRun");
    json_out(['schedule' => get_schedule($id)], 201);
}

function handle_schedule_patch(string $id): void
{
    require_permission('discovery.run');
    $body = read_json_body();
    if (!array_key_exists('enabled', $body) || !is_bool($body['enabled'])) {
        throw new HttpError(400, 'enabled must be true or false.');
    }
    $existing = get_schedule($id);
    if (!$existing) {
        throw new HttpError(404, 'Schedule not found.');
    }
    if ($existing['isDemo']) {
        throw new HttpError(400, 'This is a sample schedule. Create a new schedule to automate real scans.');
    }
    $nextRun = $existing['nextRun'];
    $cadenceSeconds = $existing['cadence'] === 'hourly' ? 3600 : ($existing['cadence'] === 'weekly' ? 7 * 86400 : 86400);
    if ($body['enabled'] && (!$nextRun || strtotime($nextRun) < time())) {
        $nextRun = gmdate('Y-m-d\TH:i:s', time() + $cadenceSeconds) . '.000Z';
    }
    q('UPDATE schedules SET enabled = ?, next_run = ? WHERE id = ?', [$body['enabled'] ? 1 : 0, $nextRun, $id]);
    json_out(['schedule' => get_schedule($id)]);
}

function handle_schedule_delete(string $id): void
{
    require_permission('discovery.run');
    if (!get_schedule($id)) {
        throw new HttpError(404, 'Schedule not found.');
    }
    q('DELETE FROM schedules WHERE id = ?', [$id]);
    json_out(['ok' => true]);
}
