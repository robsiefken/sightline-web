<?php
// Assets, findings and exports.

declare(strict_types=1);

const ASSET_TEXT_LIMITS = [
    'external_id' => 240, 'ip' => 120, 'mac' => 64, 'manufacturer' => 200, 'model' => 200, 'serial' => 200,
    'os' => 200, 'os_version' => 120, 'logged_on_user' => 200, 'firmware' => 200, 'location' => 120,
    'department' => 120, 'owner' => 120, 'subnet' => 64, 'vlan' => 64, 'gateway' => 120, 'cpu_model' => 200,
    'cloud_provider' => 80, 'cloud_region' => 80, 'cloud_account_id' => 200, 'instance_type' => 120,
];

const ASSET_CAMEL_TO_DB = [
    'externalId' => 'external_id', 'hostname' => 'hostname', 'ip' => 'ip', 'mac' => 'mac', 'type' => 'type',
    'manufacturer' => 'manufacturer', 'model' => 'model', 'serial' => 'serial', 'os' => 'os', 'osVersion' => 'os_version',
    'loggedOnUser' => 'logged_on_user', 'firmware' => 'firmware', 'status' => 'status', 'criticality' => 'criticality',
    'location' => 'location', 'department' => 'department', 'owner' => 'owner', 'subnet' => 'subnet', 'vlan' => 'vlan',
    'gateway' => 'gateway', 'uptimeHours' => 'uptime_hours', 'cpuModel' => 'cpu_model', 'cpuCores' => 'cpu_cores',
    'memoryGb' => 'memory_gb', 'diskGb' => 'disk_gb', 'notes' => 'notes', 'categoryId' => 'category_id',
    'siteId' => 'site_id', 'cloudProvider' => 'cloud_provider', 'cloudRegion' => 'cloud_region',
    'cloudAccountId' => 'cloud_account_id', 'instanceType' => 'instance_type',
];

const ASSET_FIELD_LABELS = [
    'externalId' => 'External ID', 'hostname' => 'Hostname', 'ip' => 'IP address', 'mac' => 'MAC address', 'type' => 'Type',
    'manufacturer' => 'Manufacturer', 'model' => 'Model', 'serial' => 'Serial', 'os' => 'OS', 'osVersion' => 'OS version',
    'loggedOnUser' => 'Logged-on user', 'firmware' => 'Firmware', 'status' => 'Status', 'criticality' => 'Criticality',
    'location' => 'Location', 'siteId' => 'Site', 'department' => 'Department', 'owner' => 'Assigned to', 'subnet' => 'Subnet',
    'vlan' => 'VLAN', 'gateway' => 'Gateway', 'uptimeHours' => 'Uptime hours', 'cpuModel' => 'CPU model', 'cpuCores' => 'CPU threads',
    'memoryGb' => 'Memory (GB)', 'memoryModules' => 'Memory modules', 'diskGb' => 'Storage (GB)', 'openPorts' => 'Open services',
    'tags' => 'Tags', 'notes' => 'Notes', 'cloudProvider' => 'Cloud provider', 'cloudRegion' => 'Cloud region',
    'cloudAccountId' => 'Cloud account ID', 'instanceType' => 'Instance type', 'categoryId' => 'Category',
];

function asset_select_sql(): string
{
    return 'SELECT a.*, s.name AS site_name FROM assets a LEFT JOIN sites s ON s.id = a.site_id';
}

function asset_from_row(array $row): array
{
    $json = fn (string $key, $default) => json_dec($row[$key] ?? null, $default);
    return [
        'id' => $row['id'],
        'externalId' => $row['external_id'] ?? null,
        'hostname' => $row['hostname'],
        'ip' => $row['ip'] ?? null,
        'ipConfigurations' => $json('ip_configurations', []),
        'mac' => $row['mac'] ?? null,
        'type' => $row['type'],
        'categoryId' => ($row['category_id'] ?? '') !== '' ? $row['category_id'] : default_category_id($row['type']),
        'manufacturer' => $row['manufacturer'] ?? null,
        'model' => $row['model'] ?? null,
        'serial' => $row['serial'] ?? null,
        'os' => $row['os'] ?? null,
        'osVersion' => $row['os_version'] ?? null,
        'firmware' => $row['firmware'] ?? null,
        'status' => $row['status'],
        'criticality' => $row['criticality'],
        'location' => $row['location'] ?? null,
        'siteId' => $row['site_id'] ?? null,
        'siteName' => $row['site_name'] ?? null,
        'department' => $row['department'] ?? null,
        'owner' => $row['owner'] ?? null,
        'subnet' => $row['subnet'] ?? null,
        'vlan' => $row['vlan'] ?? null,
        'gateway' => $row['gateway'] ?? null,
        'uptimeHours' => isset($row['uptime_hours']) ? (int) $row['uptime_hours'] : null,
        'loggedOnUser' => $row['logged_on_user'] ?? null,
        'pendingRestart' => $json('pending_restart', null),
        'installedApps' => $json('installed_apps', []),
        'cpuModel' => $row['cpu_model'] ?? null,
        'cpuCores' => isset($row['cpu_cores']) ? (int) $row['cpu_cores'] : null,
        'memoryGb' => isset($row['memory_gb']) ? (float) $row['memory_gb'] : null,
        'memoryModules' => $json('memory_modules', []),
        'shares' => $json('shares', []),
        'printers' => $json('printers', []),
        'printerHealth' => $json('printer_health', null),
        'lldpLinks' => asset_normalize_lldp_links($json('lldp_links', [])),
        'diskGb' => isset($row['disk_gb']) ? (float) $row['disk_gb'] : null,
        'openPorts' => asset_normalize_open_ports($json('open_ports', [])),
        'sources' => $json('sources', []),
        'tags' => $json('tags', []),
        'notes' => $row['notes'] ?? '',
        'cloudProvider' => $row['cloud_provider'] ?? null,
        'cloudRegion' => $row['cloud_region'] ?? null,
        'cloudAccountId' => $row['cloud_account_id'] ?? null,
        'instanceType' => $row['instance_type'] ?? null,
        'firstSeen' => $row['first_seen'],
        'lastSeen' => $row['last_seen'],
        'lastScanId' => $row['last_scan_id'] ?? null,
        'isDemo' => (bool) $row['is_demo'],
        'createdAt' => $row['created_at'],
        'updatedAt' => $row['updated_at'],
    ];
}

function asset_normalize_open_ports($ports): array
{
    if (!is_array($ports)) {
        return [];
    }
    $out = [];
    $seen = [];
    foreach ($ports as $p) {
        if (!is_array($p)) {
            continue;
        }
        $port = (int) ($p['port'] ?? 0);
        if ($port < 1 || $port > 65535) {
            continue;
        }
        $protocol = ($p['protocol'] ?? 'tcp') === 'udp' ? 'udp' : 'tcp';
        $service = str_field($p['service'] ?? '', 80);
        if ($service === '') {
            continue;
        }
        $key = $protocol . ':' . $port;
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $item = ['port' => $port, 'protocol' => $protocol, 'service' => $service];
        if (is_string($p['product'] ?? null) && trim($p['product']) !== '') {
            $item['product'] = str_field($p['product'], 160);
        }
        if (($p['exposed'] ?? null) === true) {
            $item['exposed'] = true;
        }
        $out[] = $item;
    }
    usort($out, fn (array $a, array $b): int => [$a['port'], $a['protocol']] <=> [$b['port'], $b['protocol']]);
    return $out;
}

function asset_normalize_lldp_links($links): array
{
    if (!is_array($links)) {
        return [];
    }
    $out = [];
    foreach ($links as $link) {
        if (!is_array($link)) {
            continue;
        }
        $local = str_field($link['localPort'] ?? '', 120);
        $neighbor = str_field($link['neighbor'] ?? '', 200);
        if ($local === '' || $neighbor === '') {
            continue;
        }
        $neighborPort = str_field($link['neighborPort'] ?? '', 120);
        $caps = [];
        if (is_array($link['capabilities'] ?? null)) {
            foreach ($link['capabilities'] as $cap) {
                if (is_string($cap) && trim($cap) !== '') {
                    $caps[] = trim($cap);
                }
            }
        }
        $entry = ['localPort' => $local, 'neighbor' => $neighbor, 'neighborPort' => $neighborPort !== '' ? $neighborPort : null, 'capabilities' => $caps];
        $found = false;
        foreach ($out as $i => $existing) {
            if ($existing['localPort'] === $local && $existing['neighbor'] === $neighbor && $existing['neighborPort'] === $entry['neighborPort']) {
                if (!$existing['capabilities'] && $caps) {
                    $out[$i]['capabilities'] = $caps;
                }
                $found = true;
                break;
            }
        }
        if (!$found) {
            $out[] = $entry;
        }
        if (count($out) >= 200) {
            break;
        }
    }
    return $out;
}

function asset_normalize_tags($tags): array
{
    if (!is_array($tags)) {
        return [];
    }
    $out = [];
    foreach ($tags as $tag) {
        if (!is_string($tag)) {
            continue;
        }
        $value = strtolower(mb_substr(trim($tag), 0, 32));
        if ($value !== '' && !in_array($value, $out, true)) {
            $out[] = $value;
        }
    }
    return array_slice($out, 0, 16);
}

function asset_normalize_memory_modules($modules): array
{
    if (!is_array($modules)) {
        return [];
    }
    $out = [];
    foreach ($modules as $module) {
        if (!is_array($module)) {
            continue;
        }
        $slot = str_field($module['slot'] ?? '', 120);
        if ($slot === '') {
            continue;
        }
        $out[] = [
            'slot' => $slot,
            'capacityGb' => is_numeric($module['capacityGb'] ?? null) ? (float) $module['capacityGb'] : null,
            'inUse' => (bool) ($module['inUse'] ?? false),
        ];
        if (count($out) >= 64) {
            break;
        }
    }
    return $out;
}

function insert_asset(array $fields): string
{
    $now = now_iso();
    $defaults = [
        'id' => new_id('ast'),
        'external_id' => null,
        'hostname' => 'unknown',
        'ip' => null,
        'ip_configurations' => '[]',
        'mac' => null,
        'type' => 'unknown',
        'manufacturer' => null,
        'model' => null,
        'serial' => null,
        'os' => null,
        'os_version' => null,
        'firmware' => null,
        'status' => 'online',
        'criticality' => 'medium',
        'location' => null,
        'site_id' => null,
        'department' => null,
        'owner' => null,
        'subnet' => null,
        'vlan' => null,
        'gateway' => null,
        'uptime_hours' => null,
        'logged_on_user' => null,
        'pending_restart' => null,
        'installed_apps' => '[]',
        'cpu_model' => null,
        'cpu_cores' => null,
        'memory_gb' => null,
        'memory_modules' => '[]',
        'shares' => '[]',
        'printers' => '[]',
        'printer_health' => null,
        'lldp_links' => '[]',
        'category_id' => default_category_id($fields['type'] ?? 'unknown'),
        'disk_gb' => null,
        'open_ports' => '[]',
        'sources' => '[]',
        'tags' => '[]',
        'notes' => '',
        'manual_fields' => '[]',
        'pending_changes' => '{}',
        'cloud_provider' => null,
        'cloud_region' => null,
        'cloud_account_id' => null,
        'instance_type' => null,
        'device_image' => null,
        'first_seen' => $now,
        'last_seen' => $now,
        'last_scan_id' => null,
        'is_demo' => 0,
        'created_at' => $now,
        'updated_at' => $now,
    ];
    $data = array_merge($defaults, $fields);
    if (!isset($fields['category_id'])) {
        $data['category_id'] = default_category_id($data['type']);
    }
    $cols = array_keys($data);
    $sql = 'INSERT INTO assets (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')';
    q($sql, array_values($data));
    return $data['id'];
}

function get_asset_row(string $id): ?array
{
    return db_one(asset_select_sql() . ' WHERE a.id = ?', [$id]);
}

function get_asset(string $id): ?array
{
    $row = get_asset_row($id);
    return $row ? asset_from_row($row) : null;
}

function asset_manual_state_from_row(array $row): array
{
    $fields = json_dec($row['manual_fields'] ?? null, []);
    $pending = json_dec($row['pending_changes'] ?? null, []);
    if (!is_array($fields)) {
        $fields = [];
    }
    if (is_array($pending) && array_is_list($pending)) {
        $pending = array_values($pending);
    } elseif (is_array($pending)) {
        $pending = array_values($pending);
    } else {
        $pending = [];
    }
    return ['manualFields' => array_values($fields), 'pendingChanges' => $pending];
}

function asset_manual_state(string $id): array
{
    return asset_manual_state_from_row(get_asset_row($id) ?? []);
}

function actor_name(array $user): string
{
    $name = trim((string) ($user['displayName'] ?? ''));
    return $name !== '' ? $name : (string) ($user['username'] ?? 'Unknown user');
}

function describe_activity_value($value): string
{
    if ($value === null || $value === '') {
        return 'empty';
    }
    return json_enc($value);
}

function describe_asset_changes(array $changed, array $before, array $after): string
{
    $parts = [];
    foreach ($changed as $field) {
        if ($field === 'siteId') {
            $parts[] = 'Site: ' . describe_activity_value($before['siteName'] ?? null) . ' → ' . describe_activity_value($after['siteName'] ?? null);
        } elseif ($field === 'categoryId') {
            $name = function ($id) {
                if (!is_string($id) || $id === '') {
                    return null;
                }
                $cat = get_category($id);
                return $cat['name'] ?? $id;
            };
            $parts[] = 'Category: ' . describe_activity_value($name($before['categoryId'] ?? null)) . ' → ' . describe_activity_value($name($after['categoryId'] ?? null));
        } else {
            $parts[] = (ASSET_FIELD_LABELS[$field] ?? $field) . ': ' . describe_activity_value($before[$field] ?? null) . ' → ' . describe_activity_value($after[$field] ?? null);
        }
    }
    return implode('; ', $parts);
}

function with_activity_actor(string $detail, array $user, string $action = 'Edited by'): string
{
    $actor = actor_name($user);
    return $detail !== '' ? "$detail · $action $actor" : "$action $actor";
}

// ── List query ──────────────────────────────────────────────────────────────

function asset_list_query(array $query): array
{
    $where = [];
    $params = [];
    $page = max(1, (int) ($query['page'] ?? 1));
    $pageSize = min(10000, max(1, (int) ($query['pageSize'] ?? 25)));

    $search = trim((string) ($query['search'] ?? ''));
    if ($search !== '') {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%';
        $where[] = "(a.hostname LIKE ? OR IFNULL(a.ip,'') LIKE ? OR IFNULL(a.mac,'') LIKE ? OR IFNULL(a.manufacturer,'') LIKE ?
            OR IFNULL(a.model,'') LIKE ? OR IFNULL(a.os,'') LIKE ? OR IFNULL(a.serial,'') LIKE ? OR IFNULL(a.location,'') LIKE ?
            OR IFNULL(a.owner,'') LIKE ? OR a.tags LIKE ? OR a.installed_apps LIKE ? OR a.ip_configurations LIKE ?
            OR a.notes LIKE ? OR EXISTS (SELECT 1 FROM sites WHERE sites.id = a.site_id AND sites.name LIKE ?))";
        for ($i = 0; $i < 14; $i++) {
            $params[] = $like;
        }
    }
    $category = trim((string) ($query['category'] ?? ''));
    if ($category !== '' && $category !== 'all') {
        if (get_category($category)) {
            $where[] = 'a.category_id = ?';
            $params[] = $category;
        } elseif (is_known_asset_type($category)) {
            $where[] = 'a.type = ?';
            $params[] = $category;
        } else {
            $where[] = 'a.category_id = ?';
            $params[] = $category;
        }
    }
    $type = trim((string) ($query['type'] ?? ''));
    if ($type !== '' && $type !== 'all') {
        $types = array_values(array_filter(array_map('trim', explode(',', $type))));
        if ($types) {
            $where[] = 'a.type IN (' . implode(',', array_fill(0, count($types), '?')) . ')';
            array_push($params, ...$types);
        }
    }
    $status = (string) ($query['status'] ?? '');
    if ($status !== '' && $status !== 'all' && in_array($status, statuses(), true)) {
        $where[] = 'a.status = ?';
        $params[] = $status;
    }
    $criticality = (string) ($query['criticality'] ?? '');
    if ($criticality !== '' && $criticality !== 'all' && in_array($criticality, criticalities(), true)) {
        $where[] = 'a.criticality = ?';
        $params[] = $criticality;
    }
    $source = (string) ($query['source'] ?? '');
    if ($source !== '' && $source !== 'all') {
        $source = preg_replace('/[^a-z_]/', '', $source);
        $where[] = 'a.sources LIKE ?';
        $params[] = '%"' . $source . '"%';
    }
    $location = (string) ($query['location'] ?? '');
    if ($location !== '' && $location !== 'all') {
        $where[] = 'a.location = ?';
        $params[] = $location;
    }
    $department = trim((string) ($query['department'] ?? ''));
    if ($department !== '' && $department !== 'all') {
        if (strtolower($department) === 'unassigned') {
            $where[] = "(a.department IS NULL OR TRIM(a.department) = '' OR a.department = 'Unassigned')";
        } else {
            $where[] = 'LOWER(a.department) = LOWER(?)';
            $params[] = $department;
        }
    }
    $manufacturer = trim((string) ($query['manufacturer'] ?? ''));
    if ($manufacturer !== '' && $manufacturer !== 'all') {
        if (strtolower($manufacturer) === 'unassigned') {
            $where[] = "(a.manufacturer IS NULL OR TRIM(a.manufacturer) = '' OR a.manufacturer = 'Unassigned')";
        } else {
            $where[] = 'LOWER(a.manufacturer) = LOWER(?)';
            $params[] = $manufacturer;
        }
    }
    $site = trim((string) ($query['site'] ?? ''));
    if ($site !== '' && $site !== 'all') {
        if ($site === 'unassigned') {
            $where[] = 'a.site_id IS NULL';
        } else {
            $where[] = 'a.site_id = ?';
            $params[] = $site;
        }
    }
    $restart = strtolower(trim((string) ($query['restart'] ?? '')));
    if ($restart === 'pending' || $restart === 'yes') {
        $where[] = "a.pending_restart IS NOT NULL AND JSON_VALID(a.pending_restart) AND JSON_EXTRACT(a.pending_restart, '$.pending') = true";
    } elseif ($restart === 'required' || $restart === 'optional') {
        $where[] = "a.pending_restart IS NOT NULL AND JSON_VALID(a.pending_restart) AND JSON_EXTRACT(a.pending_restart, '$.pending') = true AND JSON_UNQUOTE(JSON_EXTRACT(a.pending_restart, '$.level')) = ?";
        $params[] = $restart;
    } elseif ($restart === 'none' || $restart === 'no') {
        $where[] = "(a.pending_restart IS NULL OR NOT JSON_VALID(a.pending_restart) OR IFNULL(JSON_EXTRACT(a.pending_restart, '$.pending'), false) = false)";
    }

    $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
    $total = (int) (db_one("SELECT COUNT(*) AS c FROM assets a$whereSql", $params)['c'] ?? 0);

    $sortMap = [
        'hostname' => 'a.hostname',
        'site' => "CASE WHEN a.site_id IS NULL THEN 1 ELSE 0 END, IFNULL(s.name, '')",
        'ip' => 'a.ip',
        'type' => 'a.type',
        'status' => 'a.status',
        'criticality' => "CASE a.criticality WHEN 'critical' THEN 1 WHEN 'high' THEN 2 WHEN 'medium' THEN 3 ELSE 4 END",
        'lastSeen' => 'a.last_seen',
        'firstSeen' => 'a.first_seen',
        'manufacturer' => "IFNULL(a.manufacturer, '')",
        'risk' => "(SELECT COUNT(*) FROM findings f WHERE f.asset_id = a.id AND f.status = 'open' AND f.severity = 'critical') DESC, (SELECT COUNT(*) FROM findings f WHERE f.asset_id = a.id AND f.status = 'open')",
    ];
    $sortKey = (string) ($query['sort'] ?? 'hostname');
    $sortSql = $sortMap[$sortKey] ?? $sortMap['hostname'];
    $orderSql = strtolower((string) ($query['order'] ?? '')) === 'desc' ? 'DESC' : 'ASC';
    $effectiveOrder = ($query['sort'] ?? 'hostname') !== 'hostname' && $sortKey !== 'ip'
        ? (strtolower((string) ($query['order'] ?? '')) === 'asc' ? 'ASC' : 'DESC')
        : $orderSql;

    $sql = asset_select_sql() . $whereSql . " ORDER BY $sortSql $effectiveOrder, a.hostname ASC LIMIT ? OFFSET ?";
    $listParams = array_merge($params, [$pageSize, ($page - 1) * $pageSize]);
    $rows = db_all($sql, $listParams);
    return [
        'items' => array_map('asset_from_row', $rows),
        'total' => $total,
        'page' => $page,
        'pageSize' => $pageSize,
        'pages' => max(1, (int) ceil($total / $pageSize)),
    ];
}

// ── Asset handlers ──────────────────────────────────────────────────────────

function handle_assets_meta(): void
{
    require_permission('inventory.view');
    $locations = array_map(fn (array $r): string => $r['location'], db_all("SELECT DISTINCT location FROM assets WHERE location IS NOT NULL AND location != '' ORDER BY location"));
    $types = array_map(fn (array $r): array => ['type' => $r['type'], 'count' => (int) $r['count']], db_all('SELECT type, COUNT(*) AS count FROM assets GROUP BY type'));
    $sites = array_map(fn (array $r): array => ['id' => $r['id'], 'name' => $r['name']], db_all('SELECT id, name FROM sites ORDER BY name ASC'));
    $people = array_map(fn (array $r): string => $r['name'], db_all('SELECT name FROM people ORDER BY name ASC'));

    $merge = function (array $primary, string $column): array {
        $names = [];
        foreach (array_merge($primary, array_map(fn (array $r): string => (string) ($r['v'] ?? ''), db_all("SELECT DISTINCT $column AS v FROM assets WHERE $column IS NOT NULL AND TRIM($column) != ''"))) as $raw) {
            $name = trim((string) $raw);
            $lower = strtolower($name);
            if ($name !== '' && $lower !== 'unassigned' && !isset($names[$lower])) {
                $names[$lower] = $name;
            }
        }
        $values = array_values($names);
        usort($values, fn (string $a, string $b): int => strcasecmp($a, $b));
        return $values;
    };

    $departments = $merge(array_map(fn (array $r): string => $r['name'], db_all('SELECT name FROM departments')), 'department');
    $manufacturers = $merge(array_map(fn (array $r): string => $r['name'], db_all('SELECT name FROM manufacturers')), 'manufacturer');
    $deviceTypes = array_map(fn (array $r): array => ['key' => $r['key'], 'label' => $r['label']], db_all('SELECT `key`, label FROM device_types ORDER BY sort_order ASC, label ASC'));
    $categories = array_map(fn (array $r): array => ['id' => $r['id'], 'name' => $r['name']], db_all('SELECT id, name FROM categories ORDER BY sort_order ASC, name ASC'));
    json_out(compact('locations', 'types', 'sites', 'people', 'departments', 'manufacturers', 'deviceTypes', 'categories'));
}

function handle_assets_list(): void
{
    require_permission('inventory.view');
    json_out(asset_list_query($_GET));
}

function handle_asset_get(string $id): void
{
    require_permission('inventory.view');
    $row = get_asset_row($id);
    if (!$row) {
        throw new HttpError(404, 'Asset not found.');
    }
    $asset = asset_from_row($row);
    $findings = list_findings(['assetId' => $id]);
    $activity = array_values(array_filter(list_activity(200), fn (array $a): bool => $a['assetId'] === $id));
    $activity = array_slice($activity, 0, 10);
    $lastScan = $asset['lastScanId'] ? get_scan($asset['lastScanId']) : null;
    $manual = asset_manual_state_from_row($row);
    json_out([
        'asset' => $asset,
        'findings' => $findings,
        'activity' => $activity,
        'lastScan' => $lastScan,
        'sshTerminalAvailable' => false,
        'sshTerminalIdleTimeoutMs' => 300000,
        'windowsCommandAvailable' => false,
        'manualFields' => $manual['manualFields'],
        'pendingChanges' => $manual['pendingChanges'],
    ]);
}

function asset_read_admin_text_fields(array $body, array &$target, string $errorPrefix = 'Invalid '): void
{
    foreach (ASSET_TEXT_LIMITS as $column => $limit) {
        $key = array_search($column, ASSET_CAMEL_TO_DB, true);
        if ($key === false || !array_key_exists($key, $body)) {
            continue;
        }
        $value = $body[$key];
        if ($value !== null && !is_string($value)) {
            throw new HttpError(400, $errorPrefix . $key . '.');
        }
        $target[$key] = $value === null ? null : (str_field($value, $limit) !== '' ? str_field($value, $limit) : null);
    }
}

function handle_asset_create(): void
{
    $user = require_permission('inventory.manage');
    $body = read_json_body();
    if (!isset($body['hostname']) || $body['hostname'] === null) {
        throw new HttpError(400, 'Hostname is required.');
    }
    if (!is_string($body['hostname'])) {
        throw new HttpError(400, 'Hostname must be text.');
    }
    $hostname = str_field($body['hostname'], 255);
    if ($hostname === '') {
        throw new HttpError(400, 'Hostname is required.');
    }
    $type = $body['type'] ?? 'unknown';
    if (!is_string($type) || !is_known_asset_type($type)) {
        throw new HttpError(400, 'Invalid asset type.');
    }
    $status = $body['status'] ?? 'unknown';
    if (!in_array($status, statuses(), true)) {
        throw new HttpError(400, 'Invalid status.');
    }
    $criticality = $body['criticality'] ?? 'medium';
    if (!in_array($criticality, criticalities(), true)) {
        throw new HttpError(400, 'Invalid criticality.');
    }
    $fields = [
        'hostname' => $hostname, 'type' => $type, 'status' => $status, 'criticality' => $criticality,
        'category_id' => default_category_id($type),
    ];
    if (array_key_exists('categoryId', $body) && $body['categoryId'] !== null && $body['categoryId'] !== '') {
        if (!is_string($body['categoryId']) || !get_category($body['categoryId'])) {
            throw new HttpError(400, 'Choose a valid category.');
        }
        $fields['category_id'] = $body['categoryId'];
    }
    $textValues = [];
    asset_read_admin_text_fields($body, $textValues);
    foreach ($textValues as $key => $value) {
        if ($value !== null) {
            $fields[ASSET_CAMEL_TO_DB[$key]] = $value;
        }
    }
    if (array_key_exists('siteId', $body)) {
        if ($body['siteId'] !== null && !is_string($body['siteId'])) {
            throw new HttpError(400, 'Choose a valid site.');
        }
        $siteId = $body['siteId'] === null ? null : (str_field($body['siteId'], 80) ?: null);
        if ($siteId && !db_one('SELECT id FROM sites WHERE id = ?', [$siteId])) {
            throw new HttpError(400, 'Choose a valid site.');
        }
        $fields['site_id'] = $siteId;
    }
    foreach ([['uptimeHours', 'uptime_hours', 'uptime hours', true], ['cpuCores', 'cpu_cores', 'CPU threads', true], ['memoryGb', 'memory_gb', 'memory', false], ['diskGb', 'disk_gb', 'storage', false]] as [$key, $column, $label, $integer]) {
        if (!array_key_exists($key, $body)) {
            continue;
        }
        $value = $body[$key];
        if ($value === null || $value === '') {
            continue;
        }
        if (!is_numeric($value) || $value < 0 || ($integer && (float) $value != (int) $value)) {
            throw new HttpError(400, 'Invalid ' . $label . '.');
        }
        $fields[$column] = $integer ? (int) $value : (float) $value;
    }
    if (array_key_exists('notes', $body)) {
        if (!is_string($body['notes'])) {
            throw new HttpError(400, 'Notes must be text.');
        }
        $fields['notes'] = mb_substr($body['notes'], 0, 4000);
    }
    if (array_key_exists('tags', $body)) {
        if (!is_array($body['tags']) || array_filter($body['tags'], fn ($t): bool => !is_string($t))) {
            throw new HttpError(400, 'Tags must be a list of text values.');
        }
        $fields['tags'] = json_enc(asset_normalize_tags($body['tags']));
    }
    $id = insert_asset($fields);
    $asset = get_asset($id);
    add_activity('asset', $asset['hostname'] . ' added manually', with_activity_actor('Manually entered asset', $user, 'Added by'), $id);
    json_out(['asset' => $asset], 201);
}

function handle_assets_bulk_patch(): void
{
    $user = require_permission('inventory.manage');
    $body = read_json_body();
    $rawIds = $body['assetIds'] ?? null;
    if (!is_array($rawIds) || array_filter($rawIds, fn ($v): bool => !is_string($v) || trim($v) === '')) {
        throw new HttpError(400, 'Choose at least one valid asset.');
    }
    $assetIds = array_values(array_unique(array_map(fn ($v): string => trim($v), $rawIds)));
    if (!$assetIds) {
        throw new HttpError(400, 'Select at least one asset.');
    }
    if (count($assetIds) > 500) {
        throw new HttpError(400, 'Select 500 assets or fewer.');
    }
    if (!array_key_exists('siteId', $body) || ($body['siteId'] !== null && !is_string($body['siteId']))) {
        throw new HttpError(400, 'Choose a valid site, or null to set assets to Unassigned.');
    }
    $siteId = is_string($body['siteId']) ? trim($body['siteId']) : '';
    $site = $siteId !== '' ? db_one('SELECT * FROM sites WHERE id = ?', [$siteId]) : null;
    if ($body['siteId'] !== null && !$site) {
        throw new HttpError(400, 'Choose a valid site, or null to set assets to Unassigned.');
    }
    $targetSiteId = $site['id'] ?? null;
    $assets = [];
    foreach ($assetIds as $id) {
        $asset = get_asset($id);
        if (!$asset) {
            throw new HttpError(404, 'Asset not found.');
        }
        $assets[] = $asset;
    }
    $updated = 0;
    foreach ($assets as $existing) {
        if (($existing['siteId'] ?? null) === $targetSiteId) {
            continue;
        }
        $updated++;
        q('UPDATE assets SET site_id = ?, updated_at = ? WHERE id = ?', [$targetSiteId, now_iso(), $existing['id']]);
        $next = get_asset($existing['id']);
        add_activity('asset', $existing['hostname'] . ' updated', with_activity_actor(describe_asset_changes(['siteId'], $existing, $next), $user), $existing['id']);
    }
    json_out(['ok' => true, 'updated' => $updated, 'site' => $site ? ['id' => $site['id'], 'name' => $site['name']] : null]);
}

function handle_asset_patch(string $id): void
{
    $user = require_permission('inventory.manage');
    $existing = get_asset($id);
    if (!$existing) {
        throw new HttpError(404, 'Asset not found.');
    }
    $body = read_json_body();
    $isAdmin = in_array('users.manage', $user['permissions'], true);
    $basicFields = ['type', 'categoryId', 'criticality', 'status', 'owner', 'location', 'siteId', 'department', 'notes', 'tags'];
    if (!$isAdmin) {
        foreach (array_keys($body) as $key) {
            if (!in_array($key, $basicFields, true)) {
                throw new HttpError(403, 'Only administrators can edit these asset fields.');
            }
        }
    }
    $updates = [];
    $changedFields = [];
    if (array_key_exists('hostname', $body)) {
        if (!is_string($body['hostname'])) {
            throw new HttpError(400, 'Hostname must be text.');
        }
        $hostname = str_field($body['hostname'], 255);
        if ($hostname === '') {
            throw new HttpError(400, 'Hostname is required.');
        }
        $updates['hostname'] = $hostname;
        $changedFields[] = 'hostname';
    }
    if (array_key_exists('type', $body)) {
        if (!is_string($body['type']) || !is_known_asset_type($body['type'])) {
            throw new HttpError(400, 'Invalid asset type.');
        }
        $updates['type'] = $body['type'];
        $changedFields[] = 'type';
    }
    if (array_key_exists('categoryId', $body)) {
        if (!is_string($body['categoryId']) || !get_category($body['categoryId'])) {
            throw new HttpError(400, 'Choose a valid category.');
        }
        $updates['category_id'] = $body['categoryId'];
        $changedFields[] = 'categoryId';
    }
    if (array_key_exists('criticality', $body)) {
        if (!in_array($body['criticality'], criticalities(), true)) {
            throw new HttpError(400, 'Invalid criticality.');
        }
        $updates['criticality'] = $body['criticality'];
        $changedFields[] = 'criticality';
    }
    if (array_key_exists('status', $body)) {
        if (!in_array($body['status'], statuses(), true)) {
            throw new HttpError(400, 'Invalid status.');
        }
        $updates['status'] = $body['status'];
        $changedFields[] = 'status';
    }
    $textValues = [];
    asset_read_admin_text_fields($body, $textValues);
    foreach ($textValues as $key => $value) {
        $updates[ASSET_CAMEL_TO_DB[$key]] = $value;
        $changedFields[] = $key;
    }
    if (array_key_exists('siteId', $body)) {
        if ($body['siteId'] !== null && !is_string($body['siteId'])) {
            throw new HttpError(400, 'Choose a valid site.');
        }
        $siteId = $body['siteId'] === null ? null : (str_field($body['siteId'], 80) ?: null);
        if ($siteId && !db_one('SELECT id FROM sites WHERE id = ?', [$siteId])) {
            throw new HttpError(400, 'Choose a valid site.');
        }
        $updates['site_id'] = $siteId;
        $changedFields[] = 'siteId';
    }
    foreach ([['uptimeHours', 'uptime_hours', 'uptime hours', true], ['cpuCores', 'cpu_cores', 'CPU threads', true], ['memoryGb', 'memory_gb', 'memory', false], ['diskGb', 'disk_gb', 'storage', false]] as [$key, $column, $label, $integer]) {
        if (!array_key_exists($key, $body)) {
            continue;
        }
        $value = $body[$key];
        if ($value === null) {
            $updates[$column] = null;
            $changedFields[] = $key;
            continue;
        }
        if (!is_numeric($value) || $value < 0 || ($integer && (float) $value != (int) $value)) {
            throw new HttpError(400, 'Invalid ' . $label . '.');
        }
        $updates[$column] = $integer ? (int) $value : (float) $value;
        $changedFields[] = $key;
    }
    if (array_key_exists('notes', $body)) {
        if (!is_string($body['notes'])) {
            throw new HttpError(400, 'Notes must be text.');
        }
        $updates['notes'] = mb_substr($body['notes'], 0, 4000);
        $changedFields[] = 'notes';
    }
    if (array_key_exists('openPorts', $body)) {
        if (!is_array($body['openPorts'])) {
            throw new HttpError(400, 'Open services must be a list.');
        }
        $ports = asset_normalize_open_ports($body['openPorts']);
        $updates['open_ports'] = json_enc($ports);
        $changedFields[] = 'openPorts';
    }
    if (array_key_exists('memoryModules', $body)) {
        if (!is_array($body['memoryModules'])) {
            throw new HttpError(400, 'Memory modules must be a list.');
        }
        $updates['memory_modules'] = json_enc(asset_normalize_memory_modules($body['memoryModules']));
        $changedFields[] = 'memoryModules';
    }
    if (array_key_exists('tags', $body)) {
        if (!is_array($body['tags']) || array_filter($body['tags'], fn ($t): bool => !is_string($t))) {
            throw new HttpError(400, 'Tags must be a list of text values.');
        }
        $updates['tags'] = json_enc(asset_normalize_tags($body['tags']));
        $changedFields[] = 'tags';
    }
    if ($updates) {
        $updates['updated_at'] = now_iso();
        $sets = implode(', ', array_map(fn (string $c): string => "$c = ?", array_keys($updates)));
        q("UPDATE assets SET $sets WHERE id = ?", array_merge(array_values($updates), [$id]));
    }
    $before = $existing;
    $updated = get_asset($id);
    $changed = [];
    foreach (array_unique($changedFields) as $field) {
        if (json_enc($before[$field] ?? null) !== json_enc($updated[$field] ?? null)) {
            $changed[] = $field;
        }
    }
    // Remember manual values so later scans do not overwrite them.
    $row = get_asset_row($id);
    $manual = asset_manual_state_from_row($row);
    $manualFields = $manual['manualFields'];
    foreach (array_keys($body) as $key) {
        if (in_array($key, ['openPorts', 'memoryModules'], true) || isset(ASSET_CAMEL_TO_DB[$key])) {
            if (!in_array($key, $manualFields, true)) {
                $manualFields[] = $key;
            }
        }
    }
    $pendingMap = [];
    foreach ($manual['pendingChanges'] as $change) {
        if (is_array($change) && isset($change['field']) && !in_array($change['field'], array_keys($body), true)) {
            $pendingMap[$change['field']] = $change;
        }
    }
    q('UPDATE assets SET manual_fields = ?, pending_changes = ? WHERE id = ?', [json_enc(array_values($manualFields)), $pendingMap ? json_enc($pendingMap) : '{}', $id]);
    if ($changed) {
        add_activity('asset', $before['hostname'] . ' updated', with_activity_actor(describe_asset_changes($changed, $before, $updated), $user), $id);
    }
    json_out(['asset' => $updated] + asset_manual_state($id));
}

function handle_asset_pending_change(string $id, string $field, string $action): void
{
    $user = require_permission('inventory.manage');
    $row = get_asset_row($id);
    if (!$row) {
        throw new HttpError(404, 'Asset not found.');
    }
    if ($action !== 'accept' && $action !== 'dismiss') {
        throw new HttpError(400, 'Action must be accept or dismiss.');
    }
    $state = asset_manual_state_from_row($row);
    $pending = $state['pendingChanges'];
    $match = null;
    foreach ($pending as $change) {
        if (is_array($change) && ($change['field'] ?? null) === $field) {
            $match = $change;
            break;
        }
    }
    if (!$match) {
        throw new HttpError(404, 'Pending scan change not found.');
    }
    if ($action === 'accept') {
        $dbColumn = ASSET_CAMEL_TO_DB[$field] ?? null;
        $value = $match['scannedValue'] ?? null;
        if ($dbColumn) {
            if (in_array($field, ['categories', 'categoryId'], true) && is_string($value) && get_category($value)) {
                q('UPDATE assets SET category_id = ?, updated_at = ? WHERE id = ?', [$value, now_iso(), $id]);
            } elseif ($field === 'siteId') {
                q('UPDATE assets SET site_id = ?, updated_at = ? WHERE id = ?', [$value, now_iso(), $id]);
            } elseif (in_array($field, ['tags', 'openPorts', 'memoryModules'], true)) {
                $col = $field === 'openPorts' ? 'open_ports' : ($field === 'memoryModules' ? 'memory_modules' : 'tags');
                q("UPDATE assets SET $col = ?, updated_at = ? WHERE id = ?", [json_enc($value), now_iso(), $id]);
            } else {
                q("UPDATE assets SET $dbColumn = ?, updated_at = ? WHERE id = ?", [$value, now_iso(), $id]);
            }
        }
        $detail = $match
            ? (ASSET_FIELD_LABELS[$field] ?? $field) . ': ' . describe_activity_value($match['currentValue'] ?? null) . ' → ' . describe_activity_value($match['scannedValue'] ?? null)
            : "Applied scanned value for $field";
        $asset = get_asset($id);
        add_activity('asset', $asset['hostname'] . ' scan change applied', with_activity_actor($detail, $user), $id);
    } else {
        $asset = get_asset($id);
        add_activity('asset', $asset['hostname'] . ' manual value kept', with_activity_actor("Kept manual value for $field", $user), $id);
    }
    $remaining = [];
    foreach ($pending as $change) {
        if (is_array($change) && ($change['field'] ?? null) !== $field) {
            $remaining[$change['field']] = $change;
        }
    }
    $manualFields = $state['manualFields'];
    if ($action === 'accept' && !in_array($field, $manualFields, true)) {
        $manualFields[] = $field;
    }
    q('UPDATE assets SET manual_fields = ?, pending_changes = ?, updated_at = ? WHERE id = ?', [json_enc(array_values($manualFields)), $remaining ? json_enc($remaining) : '{}', now_iso(), $id]);
    json_out(['asset' => get_asset($id)] + asset_manual_state($id));
}

function handle_asset_delete(string $id): void
{
    $user = require_permission('inventory.manage');
    $existing = get_asset($id);
    if (!$existing) {
        throw new HttpError(404, 'Asset not found.');
    }
    q('DELETE FROM assets WHERE id = ?', [$id]);
    add_activity('asset', $existing['hostname'] . ' removed', with_activity_actor('Asset record deleted from inventory' . ($existing['ip'] ? " ({$existing['ip']})" : ''), $user, 'Removed by'));
    json_out(['ok' => true]);
}

function handle_asset_check_status(string $id): void
{
    $user = require_permission('inventory.manage');
    $row = get_asset_row($id);
    if (!$row) {
        throw new HttpError(404, 'Asset not found.');
    }
    $asset = asset_from_row($row);
    if ($asset['isDemo']) {
        json_out(['asset' => null, 'checked' => false, 'reachable' => null, 'replyMs' => null, 'reason' => 'demo'] + asset_manual_state_from_row($row));
    }
    if (!$asset['ip']) {
        json_out(['asset' => null, 'checked' => false, 'reachable' => null, 'replyMs' => null, 'reason' => 'no-ip'] + asset_manual_state_from_row($row));
    }
    json_out([
        'asset' => $asset,
        'checked' => false,
        'reachable' => null,
        'replyMs' => null,
        'error' => 'Status checks run from the Node app or portable app at the site. Open Settings → Remote sites here and queue a Check status command for this site, or run the check in the site app.',
    ] + asset_manual_state_from_row($row));
}

function handle_asset_not_available(string $what): void
{
    require_permission('inventory.manage');
    throw new HttpError(501, "$what is not available on the PHP site. Use the Node app or portable app for this action.");
}

// ── Findings ────────────────────────────────────────────────────────────────

function finding_from_row(array $row): array
{
    return [
        'id' => $row['id'],
        'assetId' => $row['asset_id'],
        'assetHostname' => $row['asset_hostname'] ?? null,
        'assetIp' => $row['asset_ip'] ?? null,
        'assetType' => $row['asset_type'] ?? null,
        'title' => $row['title'],
        'description' => $row['description'],
        'severity' => $row['severity'],
        'category' => $row['category'],
        'remediation' => $row['remediation'],
        'status' => $row['status'],
        'detectedAt' => $row['detected_at'],
        'resolvedAt' => $row['resolved_at'] ?? null,
    ];
}

function list_findings(array $opts = []): array
{
    $where = [];
    $params = [];
    $status = $opts['status'] ?? null;
    if ($status && $status !== 'all') {
        $where[] = 'f.status = ?';
        $params[] = $status;
    }
    $severity = $opts['severity'] ?? null;
    if ($severity && $severity !== 'all' && in_array($severity, severities(), true)) {
        $where[] = 'f.severity = ?';
        $params[] = $severity;
    }
    if (!empty($opts['assetId'])) {
        $where[] = 'f.asset_id = ?';
        $params[] = $opts['assetId'];
    }
    $category = $opts['category'] ?? null;
    if ($category && $category !== 'all') {
        $where[] = 'f.category = ?';
        $params[] = $category;
    }
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
    $rows = db_all(
        "SELECT f.*, a.hostname AS asset_hostname, a.ip AS asset_ip, a.type AS asset_type
         FROM findings f JOIN assets a ON a.id = f.asset_id
         $whereSql
         ORDER BY CASE f.severity WHEN 'critical' THEN 1 WHEN 'high' THEN 2 WHEN 'medium' THEN 3 ELSE 4 END, f.detected_at DESC",
        $params
    );
    return array_map('finding_from_row', $rows);
}

function get_finding(string $id): ?array
{
    $row = db_one(
        'SELECT f.*, a.hostname AS asset_hostname, a.ip AS asset_ip, a.type AS asset_type FROM findings f JOIN assets a ON a.id = f.asset_id WHERE f.id = ?',
        [$id]
    );
    return $row ? finding_from_row($row) : null;
}

function handle_findings_list(): void
{
    require_any_permission(['inventory.view', 'findings.manage']);
    $status = str_field($_GET['status'] ?? 'all', 20) ?: 'all';
    $severity = str_field($_GET['severity'] ?? 'all', 20) ?: 'all';
    $category = str_field($_GET['category'] ?? 'all', 80) ?: 'all';
    $assetId = str_field($_GET['assetId'] ?? '', 60) ?: null;
    $items = list_findings(['status' => $status, 'severity' => $severity, 'category' => $category, 'assetId' => $assetId]);
    $all = list_findings([]);
    $countBy = fn (string $s): int => count(array_filter($all, fn (array $f): bool => $f['status'] === 'open' && $f['severity'] === $s));
    $categories = array_values(array_unique(array_map(fn (array $f): string => $f['category'], $all)));
    sort($categories);
    json_out([
        'items' => $items,
        'total' => count($items),
        'summary' => [
            'open' => count(array_filter($all, fn (array $f): bool => $f['status'] === 'open')),
            'resolved' => count(array_filter($all, fn (array $f): bool => $f['status'] === 'resolved')),
            'critical' => $countBy('critical'), 'high' => $countBy('high'), 'medium' => $countBy('medium'), 'low' => $countBy('low'),
        ],
        'categories' => $categories,
    ]);
}

function handle_finding_patch(string $id): void
{
    require_permission('findings.manage');
    $status = str_field(read_json_body()['status'] ?? '', 20);
    if ($status !== 'open' && $status !== 'resolved') {
        throw new HttpError(400, 'Status must be "open" or "resolved".');
    }
    $existing = get_finding($id);
    if (!$existing) {
        throw new HttpError(404, 'Finding not found.');
    }
    $now = now_iso();
    if ($status === 'resolved') {
        q('UPDATE findings SET status = ?, resolved_at = ? WHERE id = ?', [$status, $now, $id]);
    } else {
        q('UPDATE findings SET status = ?, resolved_at = NULL WHERE id = ?', [$status, $id]);
    }
    $updated = get_finding($id);
    add_activity('finding', ($status === 'resolved' ? 'Resolved: ' : 'Reopened: ') . $existing['title'], $existing['assetHostname'] ? "{$existing['assetHostname']} · {$existing['category']}" : $existing['category'], $existing['assetId']);
    json_out(['finding' => $updated]);
}

// ── Exports ─────────────────────────────────────────────────────────────────

function export_query(array $query): array
{
    $q = [];
    foreach (['search', 'category', 'type', 'status', 'source', 'location', 'department', 'manufacturer', 'site', 'criticality', 'restart', 'sort', 'order'] as $key) {
        if (isset($query[$key]) && is_string($query[$key]) && trim($query[$key]) !== '') {
            $q[$key] = trim($query[$key]);
        }
    }
    $q['pageSize'] = 100000;
    $q['page'] = 1;
    return $q;
}

function csv_cell($value): string
{
    $s = $value === null ? '' : (string) $value;
    return preg_match('/[",\n\r]/', $s) === 1 ? '"' . str_replace('"', '""', $s) . '"' : $s;
}

function handle_export_csv(): void
{
    require_permission('inventory.view');
    $result = asset_list_query(export_query($_GET));
    $headers = [
        'Asset ID', 'Hostname', 'IP address', 'MAC address', 'Type', 'Manufacturer', 'Model', 'Serial', 'OS', 'OS version',
        'Logged-on user', 'Installed apps', 'Firmware', 'Status', 'Criticality', 'Location', 'Site', 'Department', 'Assigned to', 'Subnet', 'VLAN', 'Gateway', 'Sources',
        'Open ports', 'Tags', 'Cloud provider', 'Cloud region', 'Instance type', 'First seen', 'Last seen', 'Notes',
    ];
    $labels = type_labels();
    $rows = [array_map('csv_cell', $headers)];
    foreach ($result['items'] as $a) {
        $apps = array_map(fn (array $app): string => trim($app['name'] . (!empty($app['version']) ? ' ' . $app['version'] : '')), $a['installedApps'] ?? []);
        $ports = array_map(fn (array $p): string => $p['port'] . '/' . $p['protocol'] . ' ' . $p['service'], $a['openPorts'] ?? []);
        $notes = preg_replace('/\s+/', ' ', (string) $a['notes']) ?? '';
        $rows[] = array_map('csv_cell', [
            $a['id'], $a['hostname'], $a['ip'], $a['mac'], $labels[$a['type']] ?? $a['type'], $a['manufacturer'], $a['model'], $a['serial'], $a['os'], $a['osVersion'],
            $a['loggedOnUser'], implode('; ', $apps), $a['firmware'], $a['status'], $a['criticality'], $a['location'], $a['siteName'] ?? '', $a['department'], $a['owner'], $a['subnet'], $a['vlan'], $a['gateway'], implode('; ', $a['sources']),
            implode('; ', $ports), implode('; ', $a['tags']), $a['cloudProvider'], $a['cloudRegion'], $a['instanceType'], $a['firstSeen'], $a['lastSeen'], $notes,
        ]);
    }
    $csv = implode("\r\n", array_map(fn (array $r): string => implode(',', $r), $rows));
    $date = gmdate('Y-m-d');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="sightline-inventory-' . $date . '.csv"');
    header('X-Total-Count: ' . $result['total']);
    header('Cache-Control: no-store');
    echo "\xEF\xBB\xBF" . $csv . "\r\n";
    exit;
}

function handle_export_json(): void
{
    require_permission('inventory.view');
    $result = asset_list_query(export_query($_GET));
    $date = gmdate('Y-m-d');
    header('Content-Disposition: attachment; filename="sightline-inventory-' . $date . '.json"');
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_enc([
        'exportedAt' => now_iso(),
        'generator' => 'Sightline agentless inventory',
        'count' => $result['total'],
        'assets' => array_map(fn (array $a): array => array_merge($a, ['siteName' => $a['siteName'] ?? '']), $result['items']),
    ]);
    exit;
}
