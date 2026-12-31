<?php
// Site agent API (site-key auth) and site key management.

declare(strict_types=1);

function agent_site_from_request(): array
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

function agent_touch(array $agent, ?string $version = null, ?string $error = null): void
{
    $now = now_iso();
    if ($version !== null && trim($version) !== '') {
        q('UPDATE site_agents SET last_seen_at = ?, last_ip = ?, agent_version = ?, last_error = ?, updated_at = ? WHERE site_id = ?', [$now, request_ip(), mb_substr(trim($version), 0, 32), $error, $now, $agent['site_id']]);
    } else {
        q('UPDATE site_agents SET last_seen_at = ?, last_ip = ?, updated_at = ? WHERE site_id = ?', [$now, request_ip(), $now, $agent['site_id']]);
    }
}

function handle_agent_config(): void
{
    $agent = agent_site_from_request();
    agent_touch($agent);
    $assets = array_map(fn (array $r): array => [
        'id' => $r['id'], 'hostname' => $r['hostname'], 'ip' => $r['ip'], 'type' => $r['type'], 'status' => $r['status'],
    ], db_all("SELECT id, hostname, ip, type, status FROM assets WHERE site_id = ? AND is_demo = 0 AND ip IS NOT NULL AND TRIM(ip) != '' ORDER BY hostname ASC", [$agent['site_id']]));
    $lldpTargets = [];
    $saved = read_setting('agent_lldp_' . $agent['site_id']);
    if (is_array($saved)) {
        $lldpTargets = $saved;
    }
    json_out([
        'site' => ['id' => $agent['site_id'], 'name' => $agent['site_name']],
        'assets' => $assets,
        'lldpTargets' => $lldpTargets,
        'serverTime' => now_iso(),
    ]);
}

function handle_agent_heartbeat(): void
{
    $agent = agent_site_from_request();
    $body = read_json_body();
    agent_touch($agent, is_string($body['agentVersion'] ?? null) ? $body['agentVersion'] : null);
    json_out(['ok' => true]);
}

function agent_guess_manufacturer(?string $text): ?string
{
    $map = [
        '/tp-link|tplink|\bomada\b|\beap\d+|\btl-s[glsx]/i' => 'TP-Link',
        '/cisco|catalyst|nexus/i' => 'Cisco',
        '/aruba|hewlett[- ]packard|procurve|hpe/i' => 'HP',
        '/ubiquiti|unifi/i' => 'Ubiquiti',
        '/netgear/i' => 'Netgear',
        '/mikrotik|routeros/i' => 'MikroTik',
        '/sophos|sfos/i' => 'Sophos',
        '/juniper|junos/i' => 'Juniper Networks',
        '/huawei/i' => 'Huawei',
        '/linksys/i' => 'Linksys',
        '/dell/i' => 'Dell',
        '/zyxel/i' => 'Zyxel',
    ];
    $value = (string) $text;
    foreach ($map as $pattern => $name) {
        if (preg_match($pattern, $value) === 1) {
            return $name;
        }
    }
    return null;
}

function agent_neighbor_type(array $neighbor, ?string $systemDesc): string
{
    $caps = is_array($neighbor['capabilities'] ?? null) ? $neighbor['capabilities'] : [];
    if (in_array('WLAN access point', $caps, true)) {
        return 'access_point';
    }
    if (in_array('bridge', $caps, true)) {
        return 'switch';
    }
    if (in_array('router', $caps, true)) {
        return 'router';
    }
    $text = strtolower((string) $systemDesc . ' ' . (string) ($neighbor['systemName'] ?? ''));
    if (preg_match('/access point|eap\d+|omada|unifi ap/i', $text) === 1) {
        return 'access_point';
    }
    if (preg_match('/switch|catalyst|procurve|tl-s[glsx]/i', $text) === 1) {
        return 'switch';
    }
    if (preg_match('/router|fortigate|routeros|edge[- ]?router/i', $text) === 1) {
        return 'router';
    }
    return 'unknown';
}

function agent_find_neighbor_asset(array $neighbor, ?string $localId): ?array
{
    $systemName = trim((string) ($neighbor['systemName'] ?? ''));
    if ($systemName !== '') {
        $row = db_one('SELECT * FROM assets WHERE hostname = ? AND id != ? ORDER BY created_at ASC LIMIT 1', [$systemName, $localId ?? '']);
        if ($row) {
            return $row;
        }
    }
    $chassis = trim((string) ($neighbor['chassisId'] ?? ''));
    if (preg_match('/^([0-9a-f]{2}:){5}[0-9a-f]{2}$/i', $chassis) === 1) {
        $row = db_one('SELECT * FROM assets WHERE mac = ? ORDER BY created_at ASC LIMIT 1', [strtoupper($chassis)]);
        if ($row) {
            return $row;
        }
    }
    foreach (is_array($neighbor['managementAddresses'] ?? null) ? $neighbor['managementAddresses'] : [] as $address) {
        if (is_string($address) && filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && $address !== '0.0.0.0') {
            $row = db_one('SELECT * FROM assets WHERE ip = ? ORDER BY created_at ASC LIMIT 1', [$address]);
            if ($row) {
                return $row;
            }
        }
    }
    return null;
}

function agent_merge_links(array $existing, array $incoming): array
{
    $out = asset_normalize_lldp_links($existing);
    foreach (asset_normalize_lldp_links($incoming) as $link) {
        $found = false;
        foreach ($out as $i => $item) {
            if ($item['localPort'] === $link['localPort'] && $item['neighbor'] === $link['neighbor'] && $item['neighborPort'] === $link['neighborPort']) {
                if (!$item['capabilities'] && $link['capabilities']) {
                    $out[$i]['capabilities'] = $link['capabilities'];
                }
                $found = true;
                break;
            }
        }
        if (!$found) {
            $out[] = $link;
        }
    }
    return array_slice($out, 0, 200);
}

function agent_append_lldp_notes(string $notes, array $links): string
{
    $lines = preg_split('/\r?\n/', $notes) ?: [];
    foreach ($links as $link) {
        $peerPort = $link['neighborPort'] ? " ({$link['neighborPort']})" : '';
        $caps = $link['capabilities'] ? ' · ' . implode(', ', $link['capabilities']) : '';
        $line = 'LLDP: ' . $link['localPort'] . ' → ' . $link['neighbor'] . $peerPort . $caps;
        if (!in_array($line, $lines, true)) {
            $lines[] = $line;
        }
    }
    $text = trim(implode("\n", array_filter($lines, fn ($l): bool => trim((string) $l) !== '')));
    return mb_substr($text, 0, 8000);
}

function handle_agent_results(): void
{
    $agent = agent_site_from_request();
    $body = read_json_body();
    $agentVersion = is_string($body['agentVersion'] ?? null) ? $body['agentVersion'] : null;
    $now = now_iso();
    $checks = is_array($body['checks'] ?? null) ? $body['checks'] : [];
    $lldp = is_array($body['lldp'] ?? null) ? $body['lldp'] : [];
    $updatedChecks = 0;
    $lldpLinks = 0;
    $neighborsAdded = 0;

    db()->beginTransaction();
    try {
        // Status checks from the site network.
        foreach ($checks as $check) {
            if (!is_array($check)) {
                continue;
            }
            $row = null;
            $assetId = is_string($check['assetId'] ?? null) ? $check['assetId'] : null;
            if ($assetId) {
                $row = get_asset_row($assetId);
            }
            $ip = str_field($check['ip'] ?? '', 120);
            if (!$row && $ip !== '') {
                $row = db_one(asset_select_sql() . ' WHERE a.ip = ? AND a.site_id = ? ORDER BY a.created_at ASC LIMIT 1', [$ip, $agent['site_id']]);
                if (!$row) {
                    $row = db_one(asset_select_sql() . ' WHERE a.ip = ? ORDER BY a.created_at ASC LIMIT 1', [$ip]);
                }
            }
            if (!$row || (int) $row['is_demo']) {
                continue;
            }
            $reachable = $check['reachable'] ?? null;
            if ($reachable !== true && $reachable !== false) {
                continue;
            }
            $targetStatus = $reachable ? 'online' : 'offline';
            if ($targetStatus === $row['status']) {
                continue;
            }
            $manual = asset_manual_state_from_row($row);
            $pending = [];
            foreach ($manual['pendingChanges'] as $change) {
                if (is_array($change) && isset($change['field'])) {
                    $pending[$change['field']] = $change;
                }
            }
            $checkedAt = is_string($check['checkedAt'] ?? null) && $check['checkedAt'] !== '' ? $check['checkedAt'] : $now;
            if (in_array('status', $manual['manualFields'], true)) {
                $pending['status'] = [
                    'field' => 'status',
                    'currentValue' => $row['status'],
                    'scannedValue' => $targetStatus,
                    'source' => 'network',
                    'scanId' => null,
                    'detectedAt' => $checkedAt,
                ];
                q('UPDATE assets SET pending_changes = ?, updated_at = ? WHERE id = ?', [json_enc($pending), $now, $row['id']]);
            } else {
                unset($pending['status']);
                q(
                    'UPDATE assets SET status = ?, last_seen = ?, pending_changes = ?, updated_at = ? WHERE id = ?',
                    [$targetStatus, $checkedAt, $pending ? json_enc($pending) : '{}', $now, $row['id']]
                );
            }
            $updatedChecks++;
        }

        // LLDP links and neighbor assets from the site network.
        foreach ($lldp as $report) {
            if (!is_array($report)) {
                continue;
            }
            $host = str_field($report['host'] ?? '', 120);
            $neighbors = is_array($report['neighbors'] ?? null) ? $report['neighbors'] : [];
            $links = is_array($report['links'] ?? null) ? $report['links'] : [];
            if (!$links && $neighbors) {
                foreach ($neighbors as $neighbor) {
                    if (!is_array($neighbor)) {
                        continue;
                    }
                    $localPort = (string) (($neighbor['localPort'] ?? null) ?: ('port ' . ($neighbor['localPortNum'] ?? '?')));
                    $neighborName = (string) (($neighbor['systemName'] ?? null) ?: ($neighbor['chassisId'] ?? 'unknown neighbour'));
                    $links[] = [
                        'localPort' => $localPort,
                        'neighbor' => $neighborName,
                        'neighborPort' => $neighbor['portId'] ?? null,
                        'capabilities' => is_array($neighbor['capabilities'] ?? null) ? $neighbor['capabilities'] : [],
                    ];
                }
            }
            $links = asset_normalize_lldp_links($links);
            if (!$links && !$neighbors) {
                continue;
            }
            $localRow = $host !== '' ? db_one(asset_select_sql() . ' WHERE a.ip = ? AND a.site_id = ? ORDER BY a.created_at ASC LIMIT 1', [$host, $agent['site_id']]) : null;
            if (!$localRow && $host !== '') {
                $localRow = db_one(asset_select_sql() . ' WHERE a.ip = ? ORDER BY a.created_at ASC LIMIT 1', [$host]);
            }
            if (!$localRow) {
                continue;
            }
            $localId = $localRow['id'];
            $localName = $localRow['hostname'];
            $existingLinks = json_dec($localRow['lldp_links'], []);
            $merged = agent_merge_links(is_array($existingLinks) ? $existingLinks : [], $links);
            $sources = json_dec($localRow['sources'], []);
            if (!is_array($sources)) {
                $sources = [];
            }
            if (!in_array('lldp', $sources, true)) {
                $sources[] = 'lldp';
            }
            $notes = agent_append_lldp_notes((string) ($localRow['notes'] ?? ''), $links);
            q(
                'UPDATE assets SET lldp_links = ?, notes = ?, sources = ?, last_seen = ?, updated_at = ? WHERE id = ?',
                [json_enc($merged), $notes, json_enc($sources), $now, $now, $localId]
            );
            $lldpLinks += count($links);

            // Create or update each neighbor asset and add the return link.
            $localPortByNeighbor = [];
            foreach ($links as $link) {
                $localPortByNeighbor[$link['neighbor']] = ['localPort' => $link['localPort'], 'capabilities' => $link['capabilities']];
            }
            foreach ($neighbors as $neighbor) {
                if (!is_array($neighbor)) {
                    continue;
                }
                $systemName = trim((string) ($neighbor['systemName'] ?? ''));
                $chassis = trim((string) ($neighbor['chassisId'] ?? ''));
                $name = $systemName !== '' ? $systemName : ($chassis !== '' ? $chassis : 'unknown neighbour');
                $neighborRow = agent_find_neighbor_asset($neighbor, $localId);
                $mgmtIp = null;
                foreach (is_array($neighbor['managementAddresses'] ?? null) ? $neighbor['managementAddresses'] : [] as $address) {
                    if (is_string($address) && filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && $address !== '0.0.0.0') {
                        $mgmtIp = $address;
                        break;
                    }
                }
                $mac = preg_match('/^([0-9a-f]{2}:){5}[0-9a-f]{2}$/i', $chassis) === 1 ? strtoupper($chassis) : null;
                $systemDesc = is_string($neighbor['systemDesc'] ?? null) ? $neighbor['systemDesc'] : null;
                $type = agent_neighbor_type($neighbor, $systemDesc);
                $manufacturer = agent_guess_manufacturer($systemDesc);
                if (!$neighborRow) {
                    $neighborId = insert_asset([
                        'hostname' => mb_substr($name, 0, 255),
                        'ip' => $mgmtIp,
                        'mac' => $mac,
                        'type' => $type,
                        'manufacturer' => $manufacturer,
                        'model' => null,
                        'os' => null,
                        'status' => 'online',
                        'criticality' => in_array($type, ['switch', 'router', 'access_point'], true) ? 'high' : 'medium',
                        'site_id' => $localRow['site_id'],
                        'sources' => json_enc(['lldp']),
                        'tags' => json_enc(['lldp']),
                        'notes' => 'LLDP neighbor of ' . $localName . '.',
                        'is_demo' => 0,
                        'last_seen' => $now,
                        'updated_at' => $now,
                    ]);
                    $neighborRow = get_asset_row($neighborId);
                    $neighborsAdded++;
                } else {
                    $nSources = json_dec($neighborRow['sources'], []);
                    if (!is_array($nSources)) {
                        $nSources = [];
                    }
                    if (!in_array('lldp', $nSources, true)) {
                        $nSources[] = 'lldp';
                    }
                    $updates = ['sources' => json_enc($nSources), 'last_seen' => $now, 'updated_at' => $now];
                    if ($type !== 'unknown' && $neighborRow['type'] === 'unknown') {
                        $updates['type'] = $type;
                        if (!$neighborRow['category_id'] || $neighborRow['category_id'] === 'unclassified') {
                            $updates['category_id'] = default_category_id($type);
                        }
                    }
                    if ($mgmtIp !== null && empty($neighborRow['ip'])) {
                        $updates['ip'] = $mgmtIp;
                    }
                    if ($mac !== null && empty($neighborRow['mac'])) {
                        $updates['mac'] = $mac;
                    }
                    if ($manufacturer !== null && empty($neighborRow['manufacturer'])) {
                        $updates['manufacturer'] = $manufacturer;
                    }
                    $sets = implode(', ', array_map(fn (string $c): string => "$c = ?", array_keys($updates)));
                    q("UPDATE assets SET $sets WHERE id = ?", array_merge(array_values($updates), [$neighborRow['id']]));
                }
                // Add the return link on the neighbor asset.
                $neighborId = $neighborRow['id'];
                $currentNeighbor = get_asset_row($neighborId);
                $reverse = [];
                $neighborName = $name;
                foreach ($links as $link) {
                    if ($link['neighbor'] === $neighborName || $link['neighbor'] === $localName) {
                        $reverse[] = [
                            'localPort' => (string) (($neighbor['portId'] ?? null) ?: ($neighbor['portDesc'] ?? null) ?: 'uplink'),
                            'neighbor' => $localName,
                            'neighborPort' => $link['localPort'],
                            'capabilities' => [],
                        ];
                        break;
                    }
                }
                if ($reverse) {
                    $nLinks = json_dec($currentNeighbor['lldp_links'], []);
                    $mergedNeighbor = agent_merge_links(is_array($nLinks) ? $nLinks : [], $reverse);
                    $nNotes = agent_append_lldp_notes((string) ($currentNeighbor['notes'] ?? ''), $reverse);
                    q('UPDATE assets SET lldp_links = ?, notes = ?, updated_at = ? WHERE id = ?', [json_enc($mergedNeighbor), $nNotes, $now, $neighborId]);
                }
            }
        }

        $reportDetail = "Site {$agent['site_name']}: $updatedChecks status updates, $lldpLinks LLDP links, $neighborsAdded new neighbors";
        add_activity('discovery', 'Site agent report', $reportDetail);
        agent_touch($agent, $agentVersion);
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
        throw $e;
    }

    json_out(['ok' => true, 'updatedChecks' => $updatedChecks, 'lldpLinks' => $lldpLinks, 'neighborsAdded' => $neighborsAdded]);
}

// ── Authenticated key management (Settings UI) ──────────────────────────────

function handle_agents_list(): void
{
    require_permission('users.manage');
    $rows = db_all(
        'SELECT s.id AS site_id, s.name AS site_name, sa.key_prefix, sa.last_seen_at, sa.agent_version, sa.last_ip, sa.last_error,
                (SELECT COUNT(*) FROM assets a WHERE a.site_id = s.id AND a.is_demo = 0 AND a.ip IS NOT NULL AND TRIM(a.ip) != "") AS assets_with_ip
         FROM sites s LEFT JOIN site_agents sa ON sa.site_id = s.id
         ORDER BY s.name ASC'
    );
    $items = array_map(fn (array $r): array => [
        'siteId' => $r['site_id'],
        'siteName' => $r['site_name'],
        'keyPrefix' => $r['key_prefix'] ?? null,
        'hasKey' => $r['key_prefix'] !== null && $r['key_prefix'] !== '',
        'lastSeenAt' => $r['last_seen_at'] ?? null,
        'agentVersion' => $r['agent_version'] ?? null,
        'lastIp' => $r['last_ip'] ?? null,
        'lastError' => $r['last_error'] ?? null,
        'assetsWithIp' => (int) $r['assets_with_ip'],
    ], $rows);
    json_out(['items' => $items]);
}

function handle_site_agent_key_create(string $siteId): void
{
    require_permission('users.manage');
    $site = db_one('SELECT * FROM sites WHERE id = ?', [$siteId]);
    if (!$site) {
        throw new HttpError(404, 'Site not found.');
    }
    $key = 'sk_' . bin2hex(random_bytes(24));
    $prefix = substr($key, 0, 12);
    $hash = hash('sha256', $key);
    $now = now_iso();
    q(
        'INSERT INTO site_agents (site_id, key_hash, key_prefix, created_at, updated_at) VALUES (?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE key_hash = VALUES(key_hash), key_prefix = VALUES(key_prefix), updated_at = VALUES(updated_at)',
        [$siteId, $hash, $prefix, $now, $now]
    );
    add_activity('system', 'Site agent key created', $site['name']);
    json_out(['siteId' => $site['id'], 'siteName' => $site['name'], 'key' => $key, 'keyPrefix' => $prefix], 201);
}

function handle_site_agent_key_delete(string $siteId): void
{
    require_permission('users.manage');
    $site = db_one('SELECT * FROM sites WHERE id = ?', [$siteId]);
    if (!$site) {
        throw new HttpError(404, 'Site not found.');
    }
    q('DELETE FROM site_agents WHERE site_id = ?', [$siteId]);
    add_activity('system', 'Site agent key revoked', $site['name']);
    json_out(['ok' => true]);
}
