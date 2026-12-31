<?php
// Website monitors and alerts.

declare(strict_types=1);

const CERTIFICATE_WARNING_WINDOW_SECONDS = 30 * 24 * 3600;

function normalize_website_url($value): string
{
    $raw = trim((string) $value);
    if ($raw === '') {
        throw new HttpError(400, 'Enter a website URL.');
    }
    if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $raw) !== 1) {
        $raw = 'https://' . $raw;
    }
    $parts = parse_url($raw);
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $host = (string) ($parts['host'] ?? '');
    if (!in_array($scheme, ['http', 'https'], true) || $host === '' || preg_match('/\s/', $raw) === 1) {
        throw new HttpError(400, 'Enter a valid website URL, for example https://example.com.');
    }
    if (!is_valid_hostname($host) && filter_var($host, FILTER_VALIDATE_IP) === false) {
        throw new HttpError(400, 'Enter a valid website URL, for example https://example.com.');
    }
    return $raw;
}

function website_check_from_row(array $row): array
{
    return [
        'id' => $row['id'],
        'monitorId' => $row['monitor_id'],
        'checkedAt' => $row['checked_at'],
        'up' => (bool) $row['up'],
        'httpStatus' => isset($row['http_status']) ? (int) $row['http_status'] : null,
        'responseMs' => isset($row['response_ms']) ? (int) $row['response_ms'] : null,
        'error' => $row['error'] ?? null,
        'certExpiresAt' => $row['cert_expires_at'] ?? null,
    ];
}

function website_monitor_from_row(array $row, bool $withChecks = true): array
{
    $checks24h = [];
    $recent = [];
    if ($withChecks) {
        $since = gmdate('Y-m-d\TH:i:s', time() - 86400) . '.000Z';
        $rows = db_all('SELECT * FROM website_checks WHERE monitor_id = ? AND checked_at >= ? ORDER BY checked_at DESC', [$row['id'], $since]);
        $checks24h = array_map('website_check_from_row', $rows);
        $recentRows = db_all('SELECT * FROM website_checks WHERE monitor_id = ? ORDER BY checked_at DESC LIMIT 30', [$row['id']]);
        $recent = array_map('website_check_from_row', $recentRows);
    }
    $checksCount = count($checks24h);
    $uptime = $checksCount > 0 ? (int) round((count(array_filter($checks24h, fn (array $c): bool => $c['up'])) / $checksCount) * 100) : null;
    $lastUp = $row['last_up'];
    $status = $lastUp === null ? 'pending' : ((int) $lastUp === 1 ? 'up' : 'down');
    return [
        'id' => $row['id'],
        'name' => $row['name'],
        'url' => $row['url'],
        'frequencyMinutes' => (int) $row['frequency_minutes'],
        'enabled' => (bool) $row['enabled'],
        'status' => $status,
        'lastCheckedAt' => $row['last_checked_at'] ?? null,
        'nextCheckAt' => $row['next_check_at'] ?? null,
        'lastHttpStatus' => isset($row['last_http_status']) ? (int) $row['last_http_status'] : null,
        'lastResponseMs' => isset($row['last_response_ms']) ? (int) $row['last_response_ms'] : null,
        'lastError' => $row['last_error'] ?? null,
        'lastCertExpiresAt' => $row['last_cert_expires_at'] ?? null,
        'uptime24h' => $uptime,
        'checks24h' => $checksCount,
        'recentChecks' => $recent,
        'createdAt' => $row['created_at'],
        'updatedAt' => $row['updated_at'],
    ];
}

function get_website_monitor(string $id): ?array
{
    $row = db_one('SELECT * FROM website_monitors WHERE id = ?', [$id]);
    return $row ? website_monitor_from_row($row) : null;
}

function add_website_alert(string $monitorId, string $kind, string $name, string $url, string $detail): array
{
    $id = new_id('wal');
    q(
        'INSERT INTO website_alerts (id, monitor_id, kind, name, url, detail, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
        [$id, $monitorId, $kind, $name, $url, $detail, now_iso()]
    );
    return ['id' => $id, 'monitorId' => $monitorId, 'kind' => $kind, 'name' => $name, 'url' => $url, 'detail' => $detail, 'createdAt' => now_iso()];
}

/**
 * Run one HTTP check for a monitor. Marks it up for HTTP 200-399.
 * Returns [monitor, alert|null].
 */
function run_website_check(string $monitorId): array
{
    $row = db_one('SELECT * FROM website_monitors WHERE id = ?', [$monitorId]);
    if (!$row) {
        throw new HttpError(404, 'Website monitor not found.');
    }
    $started = microtime(true);
    $ch = curl_init($row['url']);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_USERAGENT => 'Sightline-WebsiteMonitor/1.0',
        CURLOPT_HTTPHEADER => ['Cache-Control: no-cache'],
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_CERTINFO => true,
    ]);
    $body = curl_exec($ch);
    $errno = curl_errno($ch);
    $errorMsg = $errno ? curl_error($ch) : '';
    $httpStatus = $errno ? null : (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $responseMs = (int) round((microtime(true) - $started) * 1000);
    $certExpires = null;
    if (str_starts_with(strtolower($row['url']), 'https://')) {
        $certInfo = curl_getinfo($ch, CURLINFO_CERTINFO);
        if (is_array($certInfo) && isset($certInfo[0]) && is_array($certInfo[0])) {
            foreach ($certInfo[0] as $entry) {
                if (is_array($entry) && isset($entry['Expire date'])) {
                    $ts = strtotime((string) $entry['Expire date']);
                    if ($ts !== false) {
                        $certExpires = gmdate('Y-m-d\TH:i:s', $ts) . '.000Z';
                    }
                    break;
                }
            }
        }
    }
    curl_close($ch);

    $up = $errno === 0 && $httpStatus !== null && $httpStatus >= 200 && $httpStatus < 400;
    $error = null;
    if (!$up) {
        if ($errno) {
            $error = $errorMsg !== '' ? $errorMsg : 'Could not connect to the URL.';
        } else {
            $error = 'The URL returned HTTP ' . $httpStatus . '.';
        }
    }
    $checkedAt = now_iso();
    q('INSERT INTO website_checks (id, monitor_id, checked_at, up, http_status, response_ms, error, cert_expires_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [
        new_id('wchk'), $monitorId, $checkedAt, $up ? 1 : 0, $httpStatus, $responseMs, $error, $certExpires,
    ]);
    $nextCheck = gmdate('Y-m-d\TH:i:s', time() + ((int) $row['frequency_minutes']) * 60) . '.000Z';
    q(
        'UPDATE website_monitors SET last_checked_at = ?, next_check_at = ?, last_up = ?, last_http_status = ?, last_response_ms = ?, last_error = ?, last_cert_expires_at = ?, updated_at = ? WHERE id = ?',
        [$checkedAt, $nextCheck, $up ? 1 : 0, $httpStatus, $responseMs, $error, $certExpires, $checkedAt, $monitorId]
    );

    $previous = $row['last_up'] === null ? null : (int) $row['last_up'];
    $alert = null;
    if ($up && $previous === 0) {
        $detail = "The website is up again (HTTP $httpStatus).";
        $alert = add_website_alert($monitorId, 'recovered', $row['name'], $row['url'], $detail);
        add_activity('system', "Website recovered: {$row['name']}", "{$row['url']} · $detail");
    } elseif (!$up && $previous !== 0) {
        $detail = $error ?? 'The website is down.';
        $alert = add_website_alert($monitorId, 'down', $row['name'], $row['url'], $detail);
        add_activity('system', "Website down: {$row['name']}", "{$row['url']} · $detail");
    }
    // Keep check history bounded.
    q('DELETE FROM website_checks WHERE monitor_id = ? AND id NOT IN (SELECT id FROM (SELECT id FROM website_checks WHERE monitor_id = ? ORDER BY checked_at DESC LIMIT 500) keep)', [$monitorId, $monitorId]);

    return [website_monitor_from_row(db_one('SELECT * FROM website_monitors WHERE id = ?', [$monitorId])), $alert];
}

function handle_monitors_list(): void
{
    require_permission('inventory.view');
    $rows = db_all('SELECT * FROM website_monitors ORDER BY name ASC');
    json_out(['items' => array_map(fn (array $r): array => website_monitor_from_row($r), $rows)]);
}

function handle_monitors_alerts(): void
{
    require_permission('inventory.view');
    $alerts = array_map(fn (array $r): array => [
        'id' => $r['id'], 'monitorId' => $r['monitor_id'], 'kind' => $r['kind'] === 'recovered' ? 'recovered' : 'down',
        'name' => $r['name'], 'url' => $r['url'], 'detail' => $r['detail'] ?? '', 'createdAt' => $r['created_at'],
    ], db_all('SELECT * FROM website_alerts ORDER BY created_at DESC, id DESC LIMIT 30'));
    $down = array_map(fn (array $r): array => [
        'id' => $r['id'], 'name' => $r['name'], 'url' => $r['url'], 'error' => $r['last_error'] ?? null, 'lastCheckedAt' => $r['last_checked_at'] ?? null,
    ], db_all('SELECT id, name, url, last_error, last_checked_at FROM website_monitors WHERE enabled = 1 AND last_up = 0 ORDER BY name ASC'));
    $limit = gmdate('Y-m-d\TH:i:s', time() + CERTIFICATE_WARNING_WINDOW_SECONDS) . '.000Z';
    $certificates = array_map(fn (array $r): array => [
        'id' => $r['id'], 'name' => $r['name'], 'url' => $r['url'], 'expiresAt' => $r['last_cert_expires_at'], 'lastCheckedAt' => $r['last_checked_at'] ?? null,
    ], db_all("SELECT id, name, url, last_cert_expires_at, last_checked_at FROM website_monitors WHERE enabled = 1 AND LOWER(url) LIKE 'https://%' AND last_cert_expires_at IS NOT NULL AND last_cert_expires_at <= ? ORDER BY last_cert_expires_at ASC, name ASC", [$limit]));
    json_out(['alerts' => $alerts, 'down' => $down, 'certificates' => $certificates]);
}

function parse_monitor_frequency($value): int
{
    if (!is_numeric($value) || (float) $value != (int) $value || (int) $value < 1 || (int) $value > 1440) {
        throw new HttpError(400, 'Check frequency must be a whole number of minutes from 1 to 1440.');
    }
    return (int) $value;
}

function handle_monitor_create(): void
{
    require_permission('inventory.manage');
    $body = read_json_body();
    $name = required_field($body['name'] ?? null, 'Monitor name', 80);
    $url = normalize_website_url($body['url'] ?? null);
    $frequency = array_key_exists('frequencyMinutes', $body) ? parse_monitor_frequency($body['frequencyMinutes']) : 5;
    $enabled = true;
    if (array_key_exists('enabled', $body)) {
        $enabled = to_bool($body['enabled'], 'enabled');
    }
    $id = new_id('mon');
    $now = now_iso();
    q(
        'INSERT INTO website_monitors (id, name, url, frequency_minutes, enabled, next_check_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        [$id, $name, $url, $frequency, $enabled ? 1 : 0, $now, $now, $now]
    );
    add_activity('system', 'Website monitor added', "$name · $url · every $frequency min");
    json_out(['monitor' => get_website_monitor($id)], 201);
}

function handle_monitor_patch(string $id): void
{
    require_permission('inventory.manage');
    $existing = db_one('SELECT * FROM website_monitors WHERE id = ?', [$id]);
    if (!$existing) {
        throw new HttpError(404, 'Website monitor not found.');
    }
    $body = read_json_body();
    $name = $existing['name'];
    $url = $existing['url'];
    $frequency = (int) $existing['frequency_minutes'];
    $enabled = (bool) $existing['enabled'];
    $nextCheck = $existing['next_check_at'];
    if (array_key_exists('name', $body)) {
        $name = required_field($body['name'], 'Monitor name', 80);
    }
    if (array_key_exists('url', $body)) {
        $url = normalize_website_url($body['url']);
    }
    if (array_key_exists('frequencyMinutes', $body)) {
        $frequency = parse_monitor_frequency($body['frequencyMinutes']);
    }
    if (array_key_exists('enabled', $body)) {
        $enabled = to_bool($body['enabled'], 'enabled');
        if ($enabled && (!$nextCheck || strtotime($nextCheck) < time())) {
            $nextCheck = now_iso();
        }
    }
    q(
        'UPDATE website_monitors SET name = ?, url = ?, frequency_minutes = ?, enabled = ?, next_check_at = ?, updated_at = ? WHERE id = ?',
        [$name, $url, $frequency, $enabled ? 1 : 0, $nextCheck, now_iso(), $id]
    );
    json_out(['monitor' => get_website_monitor($id)]);
}

function handle_monitor_delete(string $id): void
{
    require_permission('inventory.manage');
    $existing = db_one('SELECT * FROM website_monitors WHERE id = ?', [$id]);
    if (!$existing) {
        throw new HttpError(404, 'Website monitor not found.');
    }
    q('DELETE FROM website_monitors WHERE id = ?', [$id]);
    add_activity('system', 'Website monitor removed', $existing['name']);
    json_out(['ok' => true]);
}

function handle_monitor_check(string $id): void
{
    require_permission('inventory.manage');
    [$monitor, $alert] = run_website_check($id);
    json_out(['monitor' => $monitor, 'alert' => $alert]);
}
