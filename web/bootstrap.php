<?php
// Sightline web shared bootstrap: config, database, helpers, auth and permissions.
// No Composer dependencies. PHP 8.1+ with pdo_mysql, curl, openssl and mbstring.

declare(strict_types=1);

const SIGHTLINE_APP_NAME = 'Sightline';
const SIGHTLINE_VERSION = '1.2.2';
const SIGHTLINE_UPDATE_REPO = 'robsiefken/sightline-web';
const SIGHTLINE_SESSION_COOKIE = 'sightline_session';
const SIGHTLINE_SESSION_TTL = 7 * 24 * 60 * 60;
const SIGHTLINE_UPDATE_INTERVAL_DAYS = 7;
const SIGHTLINE_UPDATE_INTERVAL_MS = SIGHTLINE_UPDATE_INTERVAL_DAYS * 24 * 60 * 60 * 1000;

class HttpError extends Exception
{
    public int $status;

    public function __construct(int $status, string $message)
    {
        parent::__construct($message);
        $this->status = $status;
    }
}

// ── Permissions and built-in roles (same as core/model/auth.ts) ─────────────

function sightline_permissions(): array
{
    return [
        ['key' => 'inventory.view', 'label' => 'View inventory', 'description' => 'See the overview, assets, findings and reports.'],
        ['key' => 'inventory.manage', 'label' => 'Edit assets', 'description' => 'Change asset details and delete assets. Also needs View inventory.'],
        ['key' => 'findings.manage', 'label' => 'Manage findings', 'description' => 'Resolve and reopen findings.'],
        ['key' => 'discovery.view', 'label' => 'View discovery', 'description' => 'See scans and schedules.'],
        ['key' => 'discovery.run', 'label' => 'Run discovery', 'description' => 'Start scans and create, pause or delete schedules.'],
        ['key' => 'integrations.view', 'label' => 'View integrations', 'description' => 'See credential profiles and cloud accounts.'],
        ['key' => 'integrations.manage', 'label' => 'Manage integrations', 'description' => 'Add, test and remove credential profiles and cloud accounts.'],
        ['key' => 'users.manage', 'label' => 'Manage users and roles', 'description' => 'Create users and roles, assign permissions and reset passwords.'],
        ['key' => 'sites.manage', 'label' => 'Manage remote sites', 'description' => 'Manage site keys and queued commands for assigned remote sites.'],
    ];
}

function sightline_all_permissions(): array
{
    return array_map(fn (array $p): string => $p['key'], sightline_permissions());
}

function sightline_builtin_roles(): array
{
    $all = sightline_all_permissions();
    return [
        [
            'id' => 'role_admin',
            'name' => 'Super Admin',
            'description' => 'Full access to the web version and all remote sites, including inventory, discovery, integrations and access control.',
            'permissions' => $all,
        ],
        [
            'id' => 'role_site_admin',
            'name' => 'Site Admin',
            'description' => 'Can fully manage the remote sites assigned to this user.',
            'permissions' => ['sites.manage'],
        ],
        [
            'id' => 'role_technician',
            'name' => 'Technician',
            'description' => 'Can discover devices, edit inventory and resolve findings. Cannot manage users or saved credentials.',
            'permissions' => ['inventory.view', 'inventory.manage', 'findings.manage', 'discovery.view', 'discovery.run', 'integrations.view'],
        ],
        [
            'id' => 'role_viewer',
            'name' => 'Viewer',
            'description' => 'Read-only access to the overview, assets, findings and reports.',
            'permissions' => ['inventory.view'],
        ],
    ];
}

const ROLE_IDS = ['admin' => 'role_admin', 'siteAdmin' => 'role_site_admin', 'technician' => 'role_technician', 'viewer' => 'role_viewer'];

// ── Config ──────────────────────────────────────────────────────────────────

function sightline_config(): array
{
    static $config = null;
    if ($config !== null) {
        return $config;
    }
    $file = dirname(__DIR__) . '/config/config.php';
    $loaded = is_file($file) ? require $file : [];
    if (!is_array($loaded)) {
        $loaded = [];
    }
    $defaults = [
        'db_host' => '127.0.0.1',
        'db_port' => '3306',
        'db_name' => 'sightline',
        'db_user' => 'root',
        'db_password' => '',
        'app_key' => '',
        'base_url' => '',
    ];
    $config = array_merge($defaults, $loaded);
    $envMap = [
        'db_host' => 'SIGHTLINE_DB_HOST',
        'db_port' => 'SIGHTLINE_DB_PORT',
        'db_name' => 'SIGHTLINE_DB_NAME',
        'db_user' => 'SIGHTLINE_DB_USER',
        'db_password' => 'SIGHTLINE_DB_PASSWORD',
        'app_key' => 'SIGHTLINE_APP_KEY',
        'base_url' => 'SIGHTLINE_BASE_URL',
        'update_repo' => 'SIGHTLINE_UPDATE_REPO',
    ];
    foreach ($envMap as $key => $envName) {
        $value = getenv($envName);
        if ($value !== false) {
            $config[$key] = $value;
        }
    }
    return $config;
}

function sightline_is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return true;
    }
    $proto = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
    return $proto === 'https';
}

// ── Database ────────────────────────────────────────────────────────────────

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $c = sightline_config();
    if (($c['app_key'] ?? '') === '' || ($c['db_name'] ?? '') === '') {
        throw new HttpError(503, 'Sightline is not set up yet. Open /setup.php in a browser to set up the database (or run `php scripts/setup.php` when you have command line access), then reload this page.');
    }
    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $c['db_host'], $c['db_port'], $c['db_name']);
    try {
        $pdo = new PDO($dsn, (string) $c['db_user'], (string) $c['db_password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    } catch (PDOException $e) {
        error_log('[sightline] database connection failed: ' . $e->getMessage());
        throw new HttpError(503, 'Sightline cannot connect to the database. Check the database settings and open /setup.php to set up or update the database (or run `php scripts/setup.php` when you have command line access).');
    }
    return $pdo;
}

function q(string $sql, array $params = []): PDOStatement
{
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

function db_one(string $sql, array $params = []): ?array
{
    $row = q($sql, $params)->fetch();
    return $row === false ? null : $row;
}

function db_all(string $sql, array $params = []): array
{
    return q($sql, $params)->fetchAll();
}

function db_exec(string $sql, array $params = []): int
{
    return q($sql, $params)->rowCount();
}

function now_iso(): string
{
    return gmdate('Y-m-d\TH:i:s') . '.000Z';
}

function new_id(string $prefix): string
{
    return $prefix . '_' . bin2hex(random_bytes(8));
}

function json_enc($value, int $flags = 0): string
{
    return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | $flags) ?: 'null';
}

function json_dec(?string $text, $default = null)
{
    if ($text === null || $text === '') {
        return $default;
    }
    $decoded = json_decode($text, true);
    return json_last_error() === JSON_ERROR_NONE ? $decoded : $default;
}

// ── Request / response helpers ──────────────────────────────────────────────

function read_json_body(): array
{
    static $body = null;
    if ($body !== null) {
        return $body;
    }
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        $body = [];
        return $body;
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        throw new HttpError(400, 'Request body is not valid JSON.');
    }
    $body = $decoded;
    return $body;
}

function json_out($data, int $status = 200): void
{
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
    }
    echo json_enc($data);
    exit;
}

function api_fail(string $message, int $status = 400): void
{
    throw new HttpError($status, $message);
}

function str_field($value, int $max = 200): string
{
    if (!is_string($value)) {
        return '';
    }
    return trim(mb_substr($value, 0, $max));
}

function required_field($value, string $label, int $max = 200): string
{
    $text = str_field($value, $max);
    if ($text === '') {
        throw new HttpError(400, $label . ' is required.');
    }
    return $text;
}

function to_bool($value, string $label = 'enabled'): bool
{
    if (!is_bool($value)) {
        throw new HttpError(400, $label . ' must be true or false.');
    }
    return $value;
}

function is_valid_email($value): bool
{
    if (!is_string($value)) {
        return false;
    }
    $email = trim($value);
    return strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}

function is_strong_password($value): bool
{
    return is_string($value)
        && strlen($value) >= 8
        && preg_match('/[A-Z]/', $value) === 1
        && preg_match('/[a-z]/', $value) === 1
        && preg_match('/[0-9]/', $value) === 1
        && preg_match('/[^A-Za-z0-9\s]/', $value) === 1;
}

function password_error(string $label = 'Password'): string
{
    return $label . ' must be at least 8 characters and include 1 uppercase letter, 1 lowercase letter, 1 number and 1 symbol.';
}

// ── Settings ────────────────────────────────────────────────────────────────

function read_setting(string $key)
{
    $row = db_one('SELECT setting_value FROM app_settings WHERE setting_key = ?', [$key]);
    if (!$row) {
        return null;
    }
    return json_dec($row['setting_value'], null);
}

function write_setting(string $key, $value): void
{
    $now = now_iso();
    q(
        'INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = VALUES(updated_at)',
        [$key, json_enc($value), $now]
    );
}

function add_activity(string $type, string $title, string $detail = '', ?string $assetId = null): void
{
    q(
        'INSERT INTO activity (id, type, title, detail, asset_id, created_at) VALUES (?, ?, ?, ?, ?, ?)',
        [new_id('act'), $type, mb_substr($title, 0, 240), $detail, $assetId, now_iso()]
    );
}

function list_activity(int $limit = 50): array
{
    $rows = db_all('SELECT * FROM activity ORDER BY created_at DESC, id DESC LIMIT ' . max(1, $limit));
    return array_map(fn (array $r): array => [
        'id' => $r['id'],
        'type' => $r['type'],
        'title' => $r['title'],
        'detail' => $r['detail'] ?? '',
        'assetId' => $r['asset_id'] ?? null,
        'createdAt' => $r['created_at'],
    ], $rows);
}

// ── Secrets (AES-256-GCM) ───────────────────────────────────────────────────

function app_key_bytes(): string
{
    $key = (string) (sightline_config()['app_key'] ?? '');
    if ($key === '') {
        throw new HttpError(503, 'Sightline is not set up yet. Run `php scripts/setup.php`.');
    }
    if (preg_match('/^[0-9a-f]{64}$/i', $key) === 1) {
        return hex2bin($key);
    }
    return hash('sha256', $key, true);
}

function encrypt_secret(string $plain): string
{
    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', app_key_bytes(), OPENSSL_RAW_DATA, $iv, $tag);
    if ($cipher === false) {
        throw new HttpError(500, 'Could not encrypt the secret.');
    }
    return 'v1:' . base64_encode($iv . $tag . $cipher);
}

function decrypt_secret(string $stored): string
{
    if (strncmp($stored, 'v1:', 3) !== 0) {
        return '';
    }
    $raw = base64_decode(substr($stored, 3), true);
    if ($raw === false || strlen($raw) < 28) {
        return '';
    }
    $iv = substr($raw, 0, 12);
    $tag = substr($raw, 12, 16);
    $cipher = substr($raw, 28);
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', app_key_bytes(), OPENSSL_RAW_DATA, $iv, $tag);
    return $plain === false ? '' : $plain;
}

function mask_secret(string $value): string
{
    $len = strlen($value);
    if ($len <= 2) {
        return str_repeat('•', $len);
    }
    return substr($value, 0, 2) . str_repeat('•', min(6, $len - 2));
}

// ── Auth ────────────────────────────────────────────────────────────────────

function parse_permissions($value): array
{
    $parsed = $value;
    if (is_string($value)) {
        $parsed = json_dec($value, []);
    }
    if (!is_array($parsed)) {
        return [];
    }
    return array_values(array_filter(sightline_all_permissions(), fn (string $p): bool => in_array($p, $parsed, true)));
}

function read_theme($value): string
{
    return in_array($value, ['dark', 'light'], true) ? $value : 'dark';
}

function request_ip(): string
{
    $value = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    if (str_starts_with($value, '::ffff:')) {
        $value = substr($value, 7);
    }
    return substr($value, 0, 64);
}

function request_user_agent(): string
{
    return trim((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
}

function browser_label(string $ua): string
{
    if ($ua === '') {
        return 'Unknown browser';
    }
    $checks = [
        ['/\bEdg(?:A|iOS)?\/(\d+)/', 'Edge'],
        ['/\bOPR\/(\d+)/', 'Opera'],
        ['/\bFirefox\/(\d+)/', 'Firefox'],
        ['/\b(?:HeadlessChrome|Chrome|CriOS)\/(\d+)/', 'Chrome'],
        ['/\bVersion\/(\d+).*Safari\//', 'Safari'],
        ['/\bSafari\//', 'Safari'],
        ['/\bcurl\/(\d+)/', 'curl'],
    ];
    foreach ($checks as [$pattern, $name]) {
        if (preg_match($pattern, $ua, $m) === 1) {
            return !empty($m[1]) ? $name . ' ' . $m[1] : $name;
        }
    }
    return 'Unknown browser';
}

function os_label(string $ua): string
{
    if ($ua === '') {
        return 'Unknown OS';
    }
    if (stripos($ua, 'Windows') !== false) {
        return 'Windows';
    }
    if (stripos($ua, 'Android') !== false) {
        return 'Android';
    }
    if (stripos($ua, 'iPhone') !== false || stripos($ua, 'iPad') !== false) {
        return 'iOS';
    }
    if (stripos($ua, 'Mac OS X') !== false || stripos($ua, 'Macintosh') !== false) {
        return 'macOS';
    }
    if (stripos($ua, 'Linux') !== false || stripos($ua, 'X11') !== false) {
        return 'Linux';
    }
    return 'Unknown OS';
}

function device_type_label(string $ua): string
{
    if ($ua === '') {
        return 'Unknown';
    }
    if (preg_match('/bot|crawler|spider|slurp/i', $ua) === 1) {
        return 'Bot';
    }
    if (preg_match('/iPad|Android(?!.*Mobile)|Macintosh.*Mobile/i', $ua) === 1) {
        return 'Tablet';
    }
    if (preg_match('/iPhone|iPod|Mobile/i', $ua) === 1) {
        return 'Mobile';
    }
    if (preg_match('/Windows NT|Macintosh|Mac OS X|X11|Linux|CrOS/i', $ua) === 1) {
        return 'Desktop';
    }
    return 'Other';
}

function session_token_hash(string $token): string
{
    return hash('sha256', $token);
}

function public_session_id(string $tokenHash): string
{
    return substr(hash('sha256', 'session:' . $tokenHash), 0, 24);
}

function issue_session(string $userId): string
{
    $token = bin2hex(random_bytes(32));
    $now = now_iso();
    $expires = gmdate('Y-m-d\TH:i:s', time() + SIGHTLINE_SESSION_TTL) . '.000Z';
    $ua = request_user_agent();
    q(
        'INSERT INTO sessions (token_hash, user_id, expires_at, created_at, ip_address, browser, os, device_type) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        [session_token_hash($token), $userId, $expires, $now, request_ip(), browser_label($ua), os_label($ua), device_type_label($ua)]
    );
    setcookie(SIGHTLINE_SESSION_COOKIE, $token, [
        'expires' => time() + SIGHTLINE_SESSION_TTL,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => sightline_is_https(),
    ]);
    return $token;
}

function clear_session_cookie(): void
{
    setcookie(SIGHTLINE_SESSION_COOKIE, '', [
        'expires' => time() - 3600,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => sightline_is_https(),
    ]);
}

function request_session_token(): ?string
{
    $token = $_COOKIE[SIGHTLINE_SESSION_COOKIE] ?? null;
    return is_string($token) && $token !== '' ? $token : null;
}

function current_token_hash(): ?string
{
    $token = request_session_token();
    return $token ? session_token_hash($token) : null;
}

function auth_user_from_token(?string $token): ?array
{
    if (!$token) {
        return null;
    }
    $hash = session_token_hash($token);
    $row = db_one(
        'SELECT s.expires_at, u.id, u.username, u.display_name, u.role_id, u.enabled, u.theme,
                r.name AS role_name, r.permissions AS role_permissions
         FROM sessions s
         JOIN users u ON u.id = s.user_id
         JOIN roles r ON r.id = u.role_id
         WHERE s.token_hash = ?',
        [$hash]
    );
    if (!$row) {
        return null;
    }
    if (strtotime($row['expires_at']) <= time() || !(int) $row['enabled']) {
        q('DELETE FROM sessions WHERE token_hash = ?', [$hash]);
        return null;
    }
    return [
        'id' => $row['id'],
        'username' => $row['username'],
        'displayName' => $row['display_name'],
        'roleId' => $row['role_id'],
        'roleName' => $row['role_name'],
        'permissions' => parse_permissions($row['role_permissions']),
        'theme' => read_theme($row['theme']),
    ];
}

function auth_user_by_id(string $userId): ?array
{
    $row = db_one(
        'SELECT u.id, u.username, u.display_name, u.role_id, u.enabled, u.theme, r.name AS role_name, r.permissions AS role_permissions
         FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ?',
        [$userId]
    );
    if (!$row || !(int) $row['enabled']) {
        return null;
    }
    return [
        'id' => $row['id'],
        'username' => $row['username'],
        'displayName' => $row['display_name'],
        'roleId' => $row['role_id'],
        'roleName' => $row['role_name'],
        'permissions' => parse_permissions($row['role_permissions']),
        'theme' => read_theme($row['theme']),
    ];
}

function current_user(): ?array
{
    static $user = false;
    if ($user !== false) {
        return $user;
    }
    $user = auth_user_from_token(request_session_token());
    return $user;
}

function require_auth(): array
{
    $user = current_user();
    if (!$user) {
        throw new HttpError(401, 'Sign in to continue.');
    }
    return $user;
}

function require_permission(string $permission): array
{
    $user = require_auth();
    if (!in_array($permission, $user['permissions'], true)) {
        throw new HttpError(403, 'You do not have permission to do this.');
    }
    return $user;
}

function require_any_permission(array $permissions): array
{
    $user = require_auth();
    foreach ($permissions as $permission) {
        if (in_array($permission, $user['permissions'], true)) {
            return $user;
        }
    }
    throw new HttpError(403, 'You do not have permission to do this.');
}

function count_users(): int
{
    return (int) (db_one('SELECT COUNT(*) AS c FROM users')['c'] ?? 0);
}

// ── Shared constants ────────────────────────────────────────────────────────

function asset_types(): array
{
    return ['server', 'laptop', 'workstation', 'switch', 'router', 'printer', 'iot', 'storage', 'access_point', 'unknown'];
}

function statuses(): array
{
    return ['online', 'offline', 'warning', 'unknown'];
}

function criticalities(): array
{
    return ['critical', 'high', 'medium', 'low'];
}

function severities(): array
{
    return ['critical', 'high', 'medium', 'low'];
}

function type_labels(): array
{
    return [
        'server' => 'Servers', 'laptop' => 'Laptops', 'workstation' => 'Workstations', 'switch' => 'Switches',
        'router' => 'Routers & firewalls', 'printer' => 'Printers', 'iot' => 'IoT & sensors', 'storage' => 'Storage',
        'access_point' => 'Access points', 'unknown' => 'Unclassified',
    ];
}

function builtin_device_type_labels(): array
{
    return [
        'server' => 'Server', 'laptop' => 'Laptop', 'workstation' => 'Workstation', 'switch' => 'Switch',
        'router' => 'Router / firewall', 'printer' => 'Printer', 'iot' => 'IoT device', 'storage' => 'Storage',
        'access_point' => 'Access point', 'unknown' => 'Unclassified',
    ];
}

function builtin_categories(): array
{
    return [
        ['id' => 'computers', 'name' => 'Computers'],
        ['id' => 'network', 'name' => 'Network equipment'],
        ['id' => 'printers', 'name' => 'Printers'],
        ['id' => 'iot', 'name' => 'IoT and sensors'],
        ['id' => 'storage', 'name' => 'Storage'],
        ['id' => 'unclassified', 'name' => 'Unclassified'],
    ];
}

function category_by_type(): array
{
    return [
        'server' => 'computers', 'laptop' => 'computers', 'workstation' => 'computers',
        'switch' => 'network', 'router' => 'network', 'access_point' => 'network',
        'printer' => 'printers', 'iot' => 'iot', 'storage' => 'storage', 'unknown' => 'unclassified',
    ];
}

function default_category_id(?string $type): string
{
    $map = category_by_type();
    return ($type && isset($map[$type])) ? $map[$type] : 'unclassified';
}

function is_known_asset_type($type): bool
{
    return is_string($type) && in_array($type, asset_types(), true);
}

function is_private_ipv4(string $ip): bool
{
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
        return false;
    }
    [$a, $b] = array_map('intval', explode('.', $ip));
    return $a === 10 || $a === 127
        || ($a === 172 && $b >= 16 && $b <= 31)
        || ($a === 192 && $b === 168)
        || ($a === 169 && $b === 254)
        || ($a === 100 && $b >= 64 && $b <= 127);
}

function is_valid_hostname(string $raw): bool
{
    $name = rtrim(trim($raw), '.');
    if ($name === '' || strlen($name) > 253 || preg_match('/[a-z]/i', $name) !== 1) {
        return false;
    }
    foreach (explode('.', $name) as $label) {
        if (preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/i', $label) !== 1) {
            return false;
        }
    }
    return true;
}

function is_valid_host_target(string $value): bool
{
    $target = trim($value);
    return filter_var($target, FILTER_VALIDATE_IP) !== false || is_valid_hostname($target);
}

// Load handlers (all functions; routing lives in public/index.php).
require_once __DIR__ . '/auth_handlers.php';
require_once __DIR__ . '/entities.php';
require_once __DIR__ . '/assets.php';
require_once __DIR__ . '/overview.php';
require_once __DIR__ . '/capabilities.php';
require_once __DIR__ . '/device_image.php';
require_once __DIR__ . '/ssh_collector.php';
require_once __DIR__ . '/ssh_scan.php';
require_once __DIR__ . '/subnet_scan.php';
require_once __DIR__ . '/integrations.php';
require_once __DIR__ . '/monitors.php';
require_once __DIR__ . '/tools.php';
require_once __DIR__ . '/updates.php';
require_once __DIR__ . '/agents.php';
