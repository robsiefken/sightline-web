<?php
// Overview, reports data and health endpoint.

declare(strict_types=1);

function classify_os_family(?string $os, ?string $cloudProvider): string
{
    if ($cloudProvider) {
        if (preg_match('/windows/i', $os ?? '') === 1) {
            return 'Windows';
        }
        if (preg_match('/ubuntu|debian|linux|amazon|red hat|centos|fedora/i', $os ?? '') === 1) {
            return 'Linux (cloud)';
        }
    }
    $value = $os ?? '';
    if (preg_match('/windows server/i', $value) === 1) {
        return 'Windows Server';
    }
    if (preg_match('/windows/i', $value) === 1) {
        return 'Windows';
    }
    if (preg_match('/ubuntu/i', $value) === 1) {
        return 'Ubuntu';
    }
    if (preg_match('/debian/i', $value) === 1) {
        return 'Debian';
    }
    if (preg_match('/macos|mac os/i', $value) === 1) {
        return 'macOS';
    }
    if (preg_match('/ios|ios xe|nx-os|arista eos|fortios|pan-os/i', $value) === 1) {
        return 'Network OS';
    }
    if (preg_match('/linux/i', $value) === 1) {
        return 'Linux';
    }
    if (preg_match('/synology|dsm|pure|firmware|embedded/i', $value) === 1) {
        return 'Appliance OS';
    }
    return 'Other / unknown';
}

function protocol_health(array $assets): array
{
    $countSource = fn (string $source): int => count(array_filter($assets, fn (array $a): bool => in_array($source, $a['sources'], true)));
    $creds = db_all('SELECT protocol, is_demo FROM credentials');
    $has = fn (string $protocol): bool => count(array_filter($creds, fn (array $c): bool => $c['protocol'] === $protocol && !(int) $c['is_demo'])) > 0;
    $cloudReady = count(array_filter(db_all('SELECT is_demo FROM cloud_accounts'), fn (array $c): bool => !(int) $c['is_demo'])) > 0;
    $lldpCount = $countSource('lldp');
    return [
        [
            'key' => 'snmp', 'label' => 'SNMP', 'assets' => $countSource('snmp'),
            'status' => 'needs_setup',
            'detail' => $has('snmp') ? 'SNMP profiles are stored, but live SNMP scans run from the Node app' : 'Live SNMP scans are not available on the PHP site. Use the Node app or portable app.',
        ],
        [
            'key' => 'lldp', 'label' => 'LLDP', 'assets' => $lldpCount,
            'status' => 'operational',
            'detail' => 'Reads LLDP-MIB on the site agent',
        ],
        [
            'key' => 'wmi', 'label' => 'WMI', 'assets' => $countSource('wmi'),
            'status' => 'needs_setup',
            'detail' => 'WMI probes are not available on the PHP site. Use the Node app or portable app.',
        ],
        [
            'key' => 'ssh', 'label' => 'SSH', 'assets' => $countSource('ssh'),
            'status' => 'needs_setup',
            'detail' => 'SSH probes are not available on the PHP site. Use the Node app or portable app.',
        ],
        [
            'key' => 'cloud', 'label' => 'Cloud APIs', 'assets' => $countSource('cloud'),
            'status' => $cloudReady ? 'operational' : 'needs_setup',
            'detail' => $cloudReady ? 'Cloud accounts are stored, but sync is not available on the PHP site' : 'Cloud sync is not available on the PHP site',
        ],
    ];
}

function get_overview_data(): array
{
    $assets = array_map('asset_from_row', db_all(asset_select_sql()));
    $scans = list_scans(6);
    $findings = list_findings(['status' => 'open']);
    $printerHealthFindings = array_values(array_filter($findings, fn (array $f): bool => $f['category'] === 'Printer health'));
    $weekAgo = time() - 7 * 24 * 3600;

    $countBy = function (array $items): array {
        $acc = [];
        foreach ($items as $key) {
            $acc[$key] = ($acc[$key] ?? 0) + 1;
        }
        return $acc;
    };
    $typeCounts = $countBy(array_map(fn (array $a): string => $a['type'], $assets));
    $statusCounts = $countBy(array_map(fn (array $a): string => $a['status'], $assets));
    $sourceCounts = $countBy(array_merge(...array_map(fn (array $a): array => $a['sources'] ?: [], $assets) ?: [[]]));
    $severityCounts = $countBy(array_map(fn (array $f): string => $f['severity'], $findings));

    $locationMap = [];
    foreach ($assets as $asset) {
        $location = $asset['location'] ?: 'Unassigned';
        if (!isset($locationMap[$location])) {
            $locationMap[$location] = ['location' => $location, 'count' => 0, 'online' => 0];
        }
        $locationMap[$location]['count']++;
        if ($asset['status'] === 'online') {
            $locationMap[$location]['online']++;
        }
    }

    $siteMap = [];
    foreach (db_all('SELECT id, name FROM sites') as $site) {
        $siteMap[$site['id']] = ['id' => $site['id'], 'name' => $site['name'], 'count' => 0, 'online' => 0];
    }
    $unassigned = ['id' => null, 'name' => 'Unassigned', 'count' => 0, 'online' => 0];
    foreach ($assets as $asset) {
        $online = $asset['status'] === 'online' ? 1 : 0;
        if ($asset['siteId']) {
            if (!isset($siteMap[$asset['siteId']])) {
                $siteMap[$asset['siteId']] = ['id' => $asset['siteId'], 'name' => $asset['siteName'] ?? 'Unknown site', 'count' => 0, 'online' => 0];
            }
            $siteMap[$asset['siteId']]['count']++;
            $siteMap[$asset['siteId']]['online'] += $online;
        } else {
            $unassigned['count']++;
            $unassigned['online'] += $online;
        }
    }
    $siteDistribution = array_values($siteMap);
    if ($unassigned['count'] > 0) {
        $siteDistribution[] = $unassigned;
    }
    usort($siteDistribution, function (array $a, array $b): int {
        if ($b['count'] !== $a['count']) {
            return $b['count'] <=> $a['count'];
        }
        if ($a['id'] === null) {
            return 1;
        }
        if ($b['id'] === null) {
            return -1;
        }
        return strcasecmp($a['name'], $b['name']);
    });

    $osCounts = [];
    foreach ($assets as $asset) {
        $family = classify_os_family($asset['os'], $asset['cloudProvider']);
        $osCounts[$family] = ($osCounts[$family] ?? 0) + 1;
    }
    $osFamilies = [];
    foreach ($osCounts as $name => $count) {
        $osFamilies[] = ['name' => $name, 'count' => $count];
    }
    usort($osFamilies, fn (array $a, array $b): int => $b['count'] <=> $a['count']);

    $lastScan = $scans[0] ?? null;
    $managed = count(array_filter($assets, function (array $a): bool {
        foreach ($a['sources'] as $s) {
            if ($s !== 'network') {
                return true;
            }
        }
        return false;
    }));
    $total = count($assets);

    $deviceTypes = db_all('SELECT `key`, label FROM device_types ORDER BY sort_order ASC, label ASC');
    $knownKeys = array_map(fn (array $t): string => $t['key'], $deviceTypes);
    $typeDistribution = [];
    foreach ($deviceTypes as $dt) {
        if (!empty($typeCounts[$dt['key']])) {
            $typeDistribution[] = ['key' => $dt['key'], 'label' => $dt['label'], 'count' => $typeCounts[$dt['key']]];
        }
    }
    foreach ($typeCounts as $key => $count) {
        if (!in_array($key, $knownKeys, true)) {
            $typeDistribution[] = ['key' => $key, 'label' => type_labels()[$key] ?? $key, 'count' => $count];
        }
    }

    $sourceLabels = ['snmp' => 'SNMP', 'lldp' => 'LLDP', 'ssh' => 'SSH', 'wmi' => 'WMI', 'cloud' => 'Cloud APIs', 'network' => 'Network probe', 'manual' => 'Manual'];
    $sourceDistribution = [];
    foreach ($sourceLabels as $key => $label) {
        if (!empty($sourceCounts[$key])) {
            $sourceDistribution[] = ['key' => $key, 'label' => $label, 'count' => $sourceCounts[$key]];
        }
    }

    $locationDistribution = array_values($locationMap);
    usort($locationDistribution, fn (array $a, array $b): int => $b['count'] <=> $a['count']);

    $recentAssets = $assets;
    usort($recentAssets, fn (array $a, array $b): int => strcmp($b['firstSeen'], $a['firstSeen']));
    $recentAssets = array_slice($recentAssets, 0, 5);

    $attention = array_map(fn (array $f): array => [
        'id' => $f['id'],
        'title' => $f['title'],
        'detail' => $f['assetHostname'] ? "{$f['assetHostname']} · {$f['category']}" : $f['category'],
        'severity' => $f['severity'],
        'assetId' => $f['assetId'],
        'createdAt' => $f['detectedAt'],
    ], array_slice($findings, 0, 5));

    $protocolHealth = protocol_health($assets);

    return [
        'stats' => [
            'totalAssets' => $total,
            'online' => $statusCounts['online'] ?? 0,
            'offline' => $statusCounts['offline'] ?? 0,
            'warning' => $statusCounts['warning'] ?? 0,
            'unknown' => $statusCounts['unknown'] ?? 0,
            'discoveredThisWeek' => count(array_filter($assets, fn (array $a): bool => strtotime($a['firstSeen']) > $weekAgo)),
            'openFindings' => count($findings),
            'criticalFindings' => $severityCounts['critical'] ?? 0,
            'sources' => count($protocolHealth),
            'coveragePercent' => $total ? (int) round(($managed / $total) * 100) : 0,
            'lastScanAt' => $lastScan['completedAt'] ?? $lastScan['startedAt'] ?? null,
            'lastScanName' => $lastScan['name'] ?? null,
            'lastScanStatus' => $lastScan['status'] ?? null,
        ],
        'typeDistribution' => $typeDistribution,
        'sourceDistribution' => $sourceDistribution,
        'printerHealthFindings' => $printerHealthFindings,
        'statusDistribution' => array_map(fn (string $k): array => ['key' => $k, 'label' => ucfirst($k), 'count' => $statusCounts[$k] ?? 0], statuses()),
        'locationDistribution' => $locationDistribution,
        'siteDistribution' => $siteDistribution,
        'severityDistribution' => array_map(fn (string $k): array => ['key' => $k, 'label' => ucfirst($k), 'count' => $severityCounts[$k] ?? 0], severities()),
        'osFamilies' => $osFamilies,
        'recentAssets' => $recentAssets,
        'recentScans' => $scans,
        'recentActivity' => list_activity(12),
        'protocolHealth' => $protocolHealth,
        'attention' => $attention,
    ];
}

function handle_overview(): void
{
    require_permission('inventory.view');
    json_out(get_overview_data());
}

function data_counts(): array
{
    $count = fn (string $table): int => (int) (db_one("SELECT COUNT(*) AS c FROM $table")['c'] ?? 0);
    return [
        'assets' => $count('assets'),
        'scans' => $count('scans'),
        'credentials' => $count('credentials'),
        'cloudAccounts' => $count('cloud_accounts'),
        'schedules' => $count('schedules'),
        'findings' => $count('findings'),
        'activity' => $count('activity'),
    ];
}

function handle_health(): void
{
    $user = current_user();
    if (!$user) {
        json_out(['ok' => true, 'name' => SIGHTLINE_APP_NAME, 'time' => now_iso()]);
    }
    $assets = array_map('asset_from_row', db_all(asset_select_sql()));
    $openFindings = list_findings(['status' => 'open']);
    $activeScans = (int) (db_one("SELECT COUNT(*) AS c FROM scans WHERE status IN ('running','queued')")['c'] ?? 0);
    json_out([
        'ok' => true,
        'name' => SIGHTLINE_APP_NAME,
        'counts' => data_counts(),
        'openFindings' => count($openFindings),
        'criticalFindings' => count(array_filter($openFindings, fn (array $f): bool => $f['severity'] === 'critical')),
        'activeScans' => $activeScans,
        'protocolHealth' => protocol_health($assets),
        'time' => now_iso(),
    ]);
}
