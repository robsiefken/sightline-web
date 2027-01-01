<?php
// Remote site sync API (site-key auth), queued site commands, and site key management.
// The Windows portable app is the site agent. It keeps all data in its local
// database and syncs one site's assets up with a site key. The web
// version can queue commands for a site; the site app downloads and runs them on sync.

declare(strict_types=1);

const SITE_SYNC_COMMAND_TYPES = [
    'check_status' => 'Check status',
    'ping' => 'Ping host',
    'run_scan' => 'Run scan',
    'update_app' => 'Update app',
];
const SITE_SYNC_MAX_ASSETS = 2000;
const SITE_SYNC_MAX_COMMANDS = 20;
const SITE_SYNC_SCAN_PROFILES = ['quick', 'deep', 'windows-wmi', 'network-snmp', 'linux-ssh', 'lldp', 'custom'];
const SITE_SYNC_PROTOCOLS = ['snmp', 'lldp', 'wmi', 'ssh'];

// ── Site-key auth ────────────────────────────────────────────────────────────

function site_sync_agent_from_request(): array
{
    $key = $_SERVER['HTTP_X_SITE_KEY'] ?? '';
    if (!is_string($key) || trim($key) === '') {
        throw new HttpError(401, 'Enter a valid site key.');
    }
    $hash = hash('sha256', trim($key));
    $row = db_one(
        'SELECT sa.site_id, sa.key_hash, sa.key_prefix, sa.agent_version, sa.last_seen_at, s.name AS site_name
         FROM site_agents sa JOIN sites s ON s.id = sa.site_id WHERE sa.key_hash = ?',
        [$hash]
    );
    if (!$row || !hash_equals($row['key_hash'], $hash)) {
        throw new HttpError(401, 'Enter a valid site key.');
    }
    return $row;
}

function site_sync_touch(array $agent, ?string $version, ?string $error = null): void
{
    $now = now_iso();
    $storedVersion = ($version !== null && trim($version) !== '') ? mb_substr(trim($version), 0, 32) : ($agent['agent_version'] ?? null);
    q(
        'UPDATE site_agents SET last_seen_at = ?, last_ip = ?, agent_version = ?, last_error = ?, updated_at = ? WHERE site_id = ?',
        [$now, request_ip(), $storedVersion, $error, $now, $agent['site_id']]
    );
}

function site_sync_status_key(string $siteId): string
{
    return 'site_sync_' . $siteId;
}

function site_sync_status(string $siteId): ?array
{
    $value = read_setting(site_sync_status_key($siteId));
    return is_array($value) ? $value : null;
}

// ── Incoming asset upsert ────────────────────────────────────────────────────

function site_sync_text($value, int $max): ?string
{
    if (!is_string($value) && !is_numeric($value)) {
        return null;
    }
    $text = trim((string) $value);
    return $text === '' ? null : mb_substr($text, 0, $max);
}

function site_sync_number($value, bool $integer = false): int|float|null
{
    if (!is_numeric($value)) {
        return null;
    }
    return $integer ? (int) $value : (float) $value;
}

function site_sync_json_list($value, int $max = 100000): string
{
    if (!is_array($value)) {
        return '[]';
    }
    $encoded = json_enc(array_values($value));
    return strlen($encoded) > $max ? '[]' : $encoded;
}

/**
 * Create or update one web asset for the site that owns the key.
 * Returns created, updated or skipped. Assets on other sites are never touched.
 */
function site_sync_upsert_asset(string $siteId, array $asset, string $now): string
{
    $sourceId = site_sync_text($asset['sourceId'] ?? null, 128);
    $externalId = site_sync_text($asset['externalId'] ?? null, 200);
    if ($externalId === null && $sourceId === null) {
        return 'skipped';
    }
    $externalId = $externalId ?? ('local:' . $sourceId);
    $externalId = mb_substr($externalId, 0, 200);

    $hostname = site_sync_text($asset['hostname'] ?? null, 200) ?? 'unknown';
    $type = site_sync_text($asset['type'] ?? null, 40) ?? 'unknown';
    if (!is_known_asset_type($type)) {
        $type = 'unknown';
    }
    $status = site_sync_text($asset['status'] ?? null, 20) ?? 'unknown';
    if (!in_array($status, statuses(), true)) {
        $status = 'unknown';
    }
    $criticality = site_sync_text($asset['criticality'] ?? null, 20) ?? 'medium';
    if (!in_array($criticality, criticalities(), true)) {
        $criticality = 'medium';
    }
    $ip = site_sync_text($asset['ip'] ?? null, 64);
    if ($ip !== null && filter_var($ip, FILTER_VALIDATE_IP) === false) {
        $ip = null;
    }
    $mac = site_sync_text($asset['mac'] ?? null, 32);
    if ($mac !== null) {
        $mac = strtoupper($mac);
    }
    $lastSeen = site_sync_text($asset['lastSeen'] ?? null, 32) ?? $now;
    $notes = site_sync_text($asset['notes'] ?? null, 5000);

    $fields = [
        'hostname' => $hostname,
        'ip' => $ip,
        'mac' => $mac,
        'type' => $type,
        'manufacturer' => site_sync_text($asset['manufacturer'] ?? null, 160),
        'model' => site_sync_text($asset['model'] ?? null, 160),
        'serial' => site_sync_text($asset['serial'] ?? null, 160),
        'os' => site_sync_text($asset['os'] ?? null, 160),
        'os_version' => site_sync_text($asset['osVersion'] ?? null, 160),
        'firmware' => site_sync_text($asset['firmware'] ?? null, 160),
        'status' => $status,
        'criticality' => $criticality,
        'location' => site_sync_text($asset['location'] ?? null, 160),
        'department' => site_sync_text($asset['department'] ?? null, 160),
        'owner' => site_sync_text($asset['owner'] ?? null, 160),
        'subnet' => site_sync_text($asset['subnet'] ?? null, 64),
        'vlan' => site_sync_text($asset['vlan'] ?? null, 64),
        'gateway' => site_sync_text($asset['gateway'] ?? null, 64),
        'uptime_hours' => site_sync_number($asset['uptimeHours'] ?? null, true),
        'cpu_model' => site_sync_text($asset['cpuModel'] ?? null, 160),
        'cpu_cores' => site_sync_number($asset['cpuCores'] ?? null, true),
        'memory_gb' => site_sync_number($asset['memoryGb'] ?? null),
        'disk_gb' => site_sync_number($asset['diskGb'] ?? null),
        'open_ports' => site_sync_json_list($asset['openPorts'] ?? []),
        'lldp_links' => site_sync_json_list($asset['lldpLinks'] ?? []),
        'sources' => site_sync_json_list($asset['sources'] ?? []),
        'tags' => site_sync_json_list($asset['tags'] ?? []),
        'last_seen' => $lastSeen,
    ];
    if ($notes !== null) {
        $fields['notes'] = $notes;
    }

    $existing = db_one(
        'SELECT * FROM assets WHERE external_id = ? AND site_id = ? LIMIT 1',
        [$externalId, $siteId]
    );
    if (!$existing) {
        insert_asset($fields + [
            'external_id' => $externalId,
            'site_id' => $siteId,
            'notes' => $notes ?? '',
            'first_seen' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        return 'created';
    }

    $manual = json_dec($existing['manual_fields'] ?? null, []);
    $manualFields = is_array($manual) ? array_values(array_filter($manual, 'is_string')) : [];
    $updates = [];
    foreach ($fields as $column => $value) {
        if (in_array($column, $manualFields, true)) {
            continue;
        }
        // An empty local note never wipes a note written on the web version.
        if ($column === 'notes' && !isset($fields['notes'])) {
            continue;
        }
        $updates[$column] = $value;
    }
    $updates['updated_at'] = $now;
    $sets = implode(', ', array_map(fn (string $c): string => "$c = ?", array_keys($updates)));
    q("UPDATE assets SET $sets WHERE id = ?", array_merge(array_values($updates), [$existing['id']]));
    return 'updated';
}

// ── Command results ──────────────────────────────────────────────────────────

function site_sync_apply_command_results(string $siteId, $results): int
{
    if (!is_array($results)) {
        return 0;
    }
    $updated = 0;
    $now = now_iso();
    foreach (array_slice(array_values($results), 0, 100) as $result) {
        if (!is_array($result)) {
            continue;
        }
        $id = is_string($result['id'] ?? null) ? trim($result['id']) : '';
        if ($id === '') {
            continue;
        }
        $ok = ($result['ok'] ?? false) === true;
        $message = is_string($result['message'] ?? null) ? mb_substr(trim($result['message']), 0, 1000) : '';
        $data = is_array($result['data'] ?? null) ? $result['data'] : [];
        $stmt = q(
            "UPDATE site_commands SET status = ?, result = ?, error = ?, completed_at = ? WHERE id = ? AND site_id = ? AND status IN ('delivered', 'running')",
            [
                $ok ? 'completed' : 'failed',
                json_enc(['message' => $message, 'data' => $data]),
                $ok ? null : ($message !== '' ? $message : 'Command failed.'),
                $now,
                $id,
                $siteId,
            ]
        );
        $updated += $stmt->rowCount();
    }
    return $updated;
}

// ── Site sync endpoints (called by the Node / portable site app) ─────────────

function handle_site_sync(): void
{
    $agent = site_sync_agent_from_request();
    $siteId = $agent['site_id'];
    $siteName = $agent['site_name'];
    $body = read_json_body();
    $assets = is_array($body['assets'] ?? null) ? array_slice(array_values($body['assets']), 0, SITE_SYNC_MAX_ASSETS) : [];
    $resultCount = site_sync_apply_command_results($siteId, $body['commandResults'] ?? []);
    $version = is_string($body['agentVersion'] ?? null) ? $body['agentVersion'] : null;
    $now = now_iso();
    $created = 0;
    $updated = 0;
    $skipped = 0;
    $commands = [];

    try {
        $pdo = db();
        $pdo->beginTransaction();
        foreach ($assets as $asset) {
            if (!is_array($asset)) {
                $skipped++;
                continue;
            }
            $outcome = site_sync_upsert_asset($siteId, $asset, $now);
            if ($outcome === 'created') {
                $created++;
            } elseif ($outcome === 'updated') {
                $updated++;
            } else {
                $skipped++;
            }
        }

        // Queued commands are delivered once, and only for the site that owns the key.
        $queued = db_all(
            "SELECT * FROM site_commands WHERE site_id = ? AND status = 'queued' ORDER BY created_at ASC LIMIT " . SITE_SYNC_MAX_COMMANDS,
            [$siteId]
        );
        foreach ($queued as $row) {
            $commands[] = [
                'id' => $row['id'],
                'type' => $row['command_type'],
                'payload' => json_dec($row['payload'] ?? null, []) ?: [],
                'createdAt' => $row['created_at'],
            ];
        }
        if ($commands) {
            $ids = array_column($queued, 'id');
            $marks = implode(', ', array_fill(0, count($ids), '?'));
            q(
                "UPDATE site_commands SET status = 'delivered', delivered_at = ? WHERE site_id = ? AND status = 'queued' AND id IN ($marks)",
                array_merge([$now, $siteId], $ids)
            );
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }

    $message = "Synced $created new, $updated updated asset" . ($updated === 1 ? '' : 's');
    if ($resultCount) {
        $message .= ", $resultCount command result" . ($resultCount === 1 ? '' : 's') . ' received';
    }
    $previous = site_sync_status($siteId) ?? [];
    $localSiteName = is_string($body['localSiteName'] ?? null) && trim($body['localSiteName']) !== ''
        ? mb_substr(trim($body['localSiteName']), 0, 80)
        : ($previous['localSiteName'] ?? null);
    $platform = is_string($body['platform'] ?? null) && trim($body['platform']) !== ''
        ? mb_substr($body['platform'], 0, 40)
        : ($previous['platform'] ?? null);
    write_setting(site_sync_status_key($siteId), [
        'lastSyncAt' => $now,
        'ok' => true,
        'message' => $message,
        'created' => $created,
        'updated' => $updated,
        'assetCount' => count($assets),
        'localSiteName' => $localSiteName,
        'platform' => $platform,
        'agentVersion' => $version ?? ($previous['agentVersion'] ?? null),
    ]);
    site_sync_touch($agent, $version);

    json_out([
        'site' => ['id' => $siteId, 'name' => $siteName],
        'serverTime' => $now,
        'created' => $created,
        'updated' => $updated,
        'skipped' => $skipped,
        'commands' => $commands,
    ]);
}

function handle_site_sync_results(): void
{
    $agent = site_sync_agent_from_request();
    $body = read_json_body();
    $updated = site_sync_apply_command_results($agent['site_id'], $body['commandResults'] ?? []);
    site_sync_touch($agent, is_string($body['agentVersion'] ?? null) ? $body['agentVersion'] : null);
    if ($updated > 0) {
        add_activity('system', 'Site command result', "{$agent['site_name']}: $updated command" . ($updated === 1 ? '' : 's') . ' finished');
    }
    json_out(['ok' => true, 'updated' => $updated]);
}

// ── Authenticated key management and command queue (Settings UI) ─────────────

function site_command_from_row(array $row): array
{
    $result = json_dec($row['result'] ?? null, null);
    return [
        'id' => $row['id'],
        'siteId' => $row['site_id'],
        'type' => $row['command_type'],
        'label' => SITE_SYNC_COMMAND_TYPES[$row['command_type']] ?? $row['command_type'],
        'payload' => json_dec($row['payload'] ?? null, []) ?: [],
        'status' => $row['status'],
        'createdAt' => $row['created_at'],
        'deliveredAt' => $row['delivered_at'] ?? null,
        'completedAt' => $row['completed_at'] ?? null,
        'result' => is_array($result) && is_string($result['message'] ?? null) ? $result['message'] : null,
        'error' => $row['error'] ?? null,
    ];
}

function remote_site_access_all(array $user): bool
{
    return in_array('users.manage', $user['permissions'] ?? [], true);
}

function remote_site_access_allowed(array $user, string $siteId): bool
{
    if (remote_site_access_all($user)) {
        return true;
    }
    $row = db_one('SELECT 1 AS ok FROM user_sites WHERE user_id = ? AND site_id = ?', [$user['id'], $siteId]);
    return $row !== null;
}

function require_remote_site_access(array $user, string $siteId): void
{
    if (!remote_site_access_allowed($user, $siteId)) {
        throw new HttpError(403, 'You do not have permission to manage this remote site.');
    }
}

function handle_agents_list(): void
{
    $user = require_any_permission(['users.manage', 'sites.manage']);
    $params = [];
    $where = '';
    if (!remote_site_access_all($user)) {
        $allowed = db_all('SELECT site_id FROM user_sites WHERE user_id = ?', [$user['id']]);
        $siteIds = array_map(static fn (array $r): string => (string) $r['site_id'], $allowed);
        if (!$siteIds) {
            json_out(['items' => []]);
            return;
        }
        $marks = implode(', ', array_fill(0, count($siteIds), '?'));
        $where = "WHERE s.id IN ($marks)";
        $params = $siteIds;
    }
    $rows = db_all(
        'SELECT s.id AS site_id, s.name AS site_name, sa.key_prefix, sa.last_seen_at, sa.agent_version, sa.last_ip, sa.last_error,
                (SELECT COUNT(*) FROM assets a WHERE a.site_id = s.id AND a.ip IS NOT NULL AND TRIM(a.ip) != "") AS assets_with_ip,
                (SELECT COUNT(*) FROM site_commands c WHERE c.site_id = s.id AND c.status = "queued") AS queued_count
         FROM sites s LEFT JOIN site_agents sa ON sa.site_id = s.id ' . $where . ' ORDER BY s.name ASC',
        $params
    );
    $rowSiteIds = array_map(static fn (array $r): string => (string) $r['site_id'], $rows);
    if (!$rowSiteIds) {
        json_out(['items' => []]);
        return;
    }
    $marks = implode(', ', array_fill(0, count($rowSiteIds), '?'));
    $commandRows = db_all("SELECT * FROM site_commands WHERE site_id IN ($marks) ORDER BY created_at DESC LIMIT 400", $rowSiteIds);
    $commandsBySite = [];
    foreach ($commandRows as $row) {
        $commandsBySite[$row['site_id']][] = site_command_from_row($row);
    }
    $items = array_map(function (array $r) use ($commandsBySite): array {
        $recent = array_slice($commandsBySite[$r['site_id']] ?? [], 0, 8);
        return [
            'siteId' => $r['site_id'],
            'siteName' => $r['site_name'],
            'keyPrefix' => $r['key_prefix'] ?? null,
            'hasKey' => $r['key_prefix'] !== null && $r['key_prefix'] !== '',
            'lastSeenAt' => $r['last_seen_at'] ?? null,
            'agentVersion' => $r['agent_version'] ?? null,
            'lastIp' => $r['last_ip'] ?? null,
            'lastError' => $r['last_error'] ?? null,
            'assetsWithIp' => (int) $r['assets_with_ip'],
            'queuedCount' => (int) $r['queued_count'],
            'syncStatus' => site_sync_status($r['site_id']),
            'recentCommands' => $recent,
        ];
    }, $rows);
    json_out(['items' => $items]);
}

function handle_site_agent_key_create(string $siteId): void
{
    $user = require_any_permission(['users.manage', 'sites.manage']);
    $site = db_one('SELECT * FROM sites WHERE id = ?', [$siteId]);
    if (!$site) {
        throw new HttpError(404, 'Site not found.');
    }
    require_remote_site_access($user, $siteId);
    $key = 'sk_' . bin2hex(random_bytes(24));
    $prefix = substr($key, 0, 12);
    $hash = hash('sha256', $key);
    $now = now_iso();
    q(
        'INSERT INTO site_agents (site_id, key_hash, key_prefix, created_at, updated_at) VALUES (?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE key_hash = VALUES(key_hash), key_prefix = VALUES(key_prefix), updated_at = VALUES(updated_at)',
        [$siteId, $hash, $prefix, $now, $now]
    );
    add_activity('system', 'Site sync key created', $site['name']);
    json_out(['siteId' => $site['id'], 'siteName' => $site['name'], 'key' => $key, 'keyPrefix' => $prefix], 201);
}

function handle_site_agent_key_delete(string $siteId): void
{
    $user = require_any_permission(['users.manage', 'sites.manage']);
    $site = db_one('SELECT * FROM sites WHERE id = ?', [$siteId]);
    if (!$site) {
        throw new HttpError(404, 'Site not found.');
    }
    require_remote_site_access($user, $siteId);
    q('DELETE FROM site_agents WHERE site_id = ?', [$siteId]);
    add_activity('system', 'Site sync key revoked', $site['name']);
    json_out(['ok' => true]);
}

function site_command_host($value, string $label): string
{
    $host = is_string($value) ? trim($value) : '';
    if ($host === '' || strlen($host) > 253) {
        throw new HttpError(400, "$label is required.");
    }
    if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
        if (!is_private_ipv4($host)) {
            throw new HttpError(400, "$label is limited to private networks (10/8, 172.16/12, 192.168/16), loopback and link-local addresses.");
        }
        return $host;
    }
    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
        throw new HttpError(400, "$label must be an IPv4 address or hostname.");
    }
    if (!is_valid_hostname($host)) {
        throw new HttpError(400, "Enter a valid $label.");
    }
    return $host;
}

function site_command_scan_target($value): string
{
    $target = is_string($value) ? trim($value) : '';
    if ($target === '' || strlen($target) > 253) {
        throw new HttpError(400, 'Target is required.');
    }
    if (preg_match('#^(\d{1,3}\.){3}\d{1,3}/\d{1,2}$#', $target) === 1) {
        [$ip, $bits] = explode('/', $target, 2);
        if (!is_private_ipv4($ip) || (int) $bits > 32) {
            throw new HttpError(400, 'Target is limited to private networks (10/8, 172.16/12, 192.168/16), loopback and link-local addresses.');
        }
        return $target;
    }
    if (preg_match('#^((\d{1,3}\.){3}\d{1,3})-((\d{1,3}\.){3}\d{1,3})$#', $target, $m) === 1) {
        if (!is_private_ipv4($m[1]) || !is_private_ipv4($m[4])) {
            throw new HttpError(400, 'Target is limited to private networks (10/8, 172.16/12, 192.168/16), loopback and link-local addresses.');
        }
        return $target;
    }
    return site_command_host($target, 'Target');
}

function handle_site_command_queue(): void
{
    $user = require_any_permission(['users.manage', 'sites.manage']);
    $body = read_json_body();
    $siteId = is_string($body['siteId'] ?? null) ? trim($body['siteId']) : '';
    $site = $siteId !== '' ? db_one('SELECT * FROM sites WHERE id = ?', [$siteId]) : null;
    if (!$site) {
        throw new HttpError(404, 'Site not found.');
    }
    require_remote_site_access($user, $siteId);
    $type = is_string($body['type'] ?? null) ? trim($body['type']) : '';
    if (!isset(SITE_SYNC_COMMAND_TYPES[$type])) {
        throw new HttpError(400, 'Choose a command type: check_status, ping, run_scan or update_app.');
    }
    $input = is_array($body['payload'] ?? null) ? $body['payload'] : [];
    $payload = [];
    if ($type === 'ping') {
        $payload = ['host' => site_command_host($input['host'] ?? null, 'Host')];
    } elseif ($type === 'run_scan') {
        $target = site_command_scan_target($input['target'] ?? null);
        $profile = is_string($input['profile'] ?? null) && in_array($input['profile'], SITE_SYNC_SCAN_PROFILES, true) ? $input['profile'] : 'custom';
        $payload = ['target' => $target, 'profile' => $profile];
        $protocols = is_array($input['protocols'] ?? null) ? array_values(array_intersect(SITE_SYNC_PROTOCOLS, array_filter($input['protocols'], 'is_string'))) : [];
        if ($protocols) {
            $payload['protocols'] = $protocols;
        }
    }

    $now = now_iso();
    $id = new_id('cmd');
    q(
        'INSERT INTO site_commands (id, site_id, command_type, payload, status, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
        [$id, $site['id'], $type, json_enc($payload), 'queued', $user['id'] ?? null, $now]
    );
    $label = SITE_SYNC_COMMAND_TYPES[$type];
    add_activity('system', 'Site command queued', "{$site['name']} · $label");
    $row = db_one('SELECT * FROM site_commands WHERE id = ?', [$id]);
    json_out(['command' => site_command_from_row($row)], 201);
}

function handle_site_command_delete(string $id): void
{
    $user = require_any_permission(['users.manage', 'sites.manage']);
    $row = db_one('SELECT * FROM site_commands WHERE id = ?', [$id]);
    if (!$row || $row['status'] !== 'queued') {
        throw new HttpError(404, 'Command not found or already delivered to the site app.');
    }
    require_remote_site_access($user, (string) $row['site_id']);
    q("DELETE FROM site_commands WHERE id = ? AND status = 'queued'", [$id]);
    json_out(['ok' => true]);
}
