#!/usr/bin/env php
<?php
// End-to-end smoke test for the Sightline PHP site.
// It starts a mock GitHub/RDAP/website server and the PHP site itself, resets the
// test database tables, runs the API flow and stops both servers.
//
// Usage (after running scripts/setup.php on a test database):
//   SIGHTLINE_DB_HOST=127.0.0.1 SIGHTLINE_DB_PORT=3307 SIGHTLINE_DB_NAME=sightline_web_test \
//   SIGHTLINE_DB_USER=root SIGHTLINE_DB_PASSWORD='' \
//   SIGHTLINE_PHP_CLI="$(which php)" php tests/smoke.php
// The database name must end in _test (the script clears its tables).

declare(strict_types=1);

$root = dirname(__DIR__);
$config = [
    'host' => getenv('SIGHTLINE_DB_HOST') ?: '127.0.0.1',
    'port' => getenv('SIGHTLINE_DB_PORT') ?: '3306',
    'name' => getenv('SIGHTLINE_DB_NAME') ?: 'sightline_web_test',
    'user' => getenv('SIGHTLINE_DB_USER') ?: 'root',
    'password' => getenv('SIGHTLINE_DB_PASSWORD') !== false ? (string) getenv('SIGHTLINE_DB_PASSWORD') : '',
    'app_key' => getenv('SIGHTLINE_APP_KEY') ?: str_repeat('a', 64),
];
if (!str_ends_with($config['name'], '_test')) {
    fwrite(STDERR, "Refusing to run: SIGHTLINE_DB_NAME must end with _test (got {$config['name']}).\n");
    exit(1);
}
$phpCli = getenv('SIGHTLINE_PHP_CLI') ?: PHP_BINARY;
$stateFile = sys_get_temp_dir() . '/sightline-mock-state-' . getmypid();
@unlink($stateFile);

function free_port(): int
{
    $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!$sock) {
        throw new RuntimeException("Cannot find a free port: $errstr");
    }
    $name = stream_socket_get_name($sock, false);
    fclose($sock);
    return (int) substr((string) $name, strrpos((string) $name, ':') + 1);
}

function start_server(string $phpCli, string $root, int $port, array $args, array $env, string $logFile)
{
    $descriptors = [0 => ['pipe', 'r'], 1 => ['file', $logFile, 'a'], 2 => ['file', $logFile, 'a']];
    $fullEnv = array_merge(getenv(), $env);
    $proc = proc_open(array_merge([$phpCli, '-S', "127.0.0.1:$port"], $args), $descriptors, $pipes, $root, $fullEnv);
    if (!is_resource($proc)) {
        throw new RuntimeException("Could not start server on port $port");
    }
    fclose($pipes[0]);
    $deadline = microtime(true) + 10;
    while (microtime(true) < $deadline) {
        $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if ($fp) {
            fclose($fp);
            return $proc;
        }
        usleep(100000);
    }
    throw new RuntimeException("Server on port $port did not start. See $logFile");
}

function stop_server($proc): void
{
    if (is_resource($proc)) {
        proc_terminate($proc);
        proc_close($proc);
    }
}

function wait_for_status($scanId, $jar, float $seconds = 30): array
{
    $scan = [];
    $deadline = microtime(true) + $seconds;
    while (microtime(true) < $deadline) {
        $r = req('GET', '/api/scans/' . $scanId, null, $jar);
        $scan = $r['json'] ?? [];
        if (in_array($scan['status'] ?? '', ['completed', 'failed'], true)) {
            return $scan;
        }
        usleep(300000);
    }
    return $scan;
}

$passes = 0;
$failures = [];
function check(string $name, bool $ok, string $detail = ''): void
{
    global $passes, $failures;
    if ($ok) {
        $passes++;
        echo "  PASS  $name\n";
    } else {
        $failures[] = $name . ($detail !== '' ? " — $detail" : '');
        echo "  FAIL  $name" . ($detail !== '' ? " — $detail" : '') . "\n";
    }
}

function req(string $method, string $path, $body = null, ?string $jar = null, array $headers = []): array
{
    global $baseUrl;
    $ch = curl_init($baseUrl . $path);
    $responseHeaders = [];
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$responseHeaders): int {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
            return strlen($line);
        },
    ]);
    if ($jar !== null) {
        curl_setopt($ch, CURLOPT_COOKIEJAR, $jar);
        curl_setopt($ch, CURLOPT_COOKIEFILE, $jar);
    }
    $contentType = 'application/json';
    foreach ($headers as $k => $v) {
        if (strtolower($k) === 'content-type') {
            $contentType = $v;
        }
    }
    $finalHeaders = [];
    foreach ($headers as $k => $v) {
        $finalHeaders[] = "$k: $v";
    }
    if ($body !== null && !isset($headers['Content-Type']) && !isset($headers['content-type'])) {
        $finalHeaders[] = 'Content-Type: application/json';
    }
    if ($finalHeaders) {
        curl_setopt($ch, CURLOPT_HTTPHEADER, $finalHeaders);
    }
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, is_string($body) ? $body : json_encode($body));
    }
    $raw = curl_exec($ch);
    $errno = curl_errno($ch);
    $status = $errno ? 0 : (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = $errno ? curl_error($ch) : '';
    curl_close($ch);
    $json = is_string($raw) ? json_decode($raw, true) : null;
    return ['status' => $status, 'json' => is_array($json) ? $json : null, 'body' => is_string($raw) ? $raw : '', 'headers' => $responseHeaders, 'error' => $error];
}

function jar_file(string $name): string
{
    $file = sys_get_temp_dir() . '/sightline-smoke-' . getmypid() . "-$name.jar";
    @unlink($file);
    return $file;
}

function smoke_remove_dir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . '/' . $item;
        is_dir($path) ? smoke_remove_dir($path) : @unlink($path);
    }
    @rmdir($dir);
}

function smoke_test_missing_web_files_pages(): void
{
    global $phpCli;
    $base = sys_get_temp_dir() . '/sightline-smoke-missing-web-' . getmypid() . '-' . bin2hex(random_bytes(4));
    if (!mkdir($base, 0700, true) && !is_dir($base)) {
        check('create temp folder for missing web files test', false, $base);
        return;
    }
    $logFile = $base . '/server.log';
    $proc = null;
    try {
        mkdir($base . '/public', 0700, true);
        foreach (['index.php', 'setup.php', 'update.php', 'web-files-check.php'] as $file) {
            copy(__DIR__ . '/../public/' . $file, $base . '/public/' . $file);
        }
        file_put_contents($base . '/public/php-version-test.php', "<?php\nrequire __DIR__ . '/web-files-check.php';\nsightline_check_php_version('8.0.30');\n");
        $port = free_port();
        $proc = start_server($phpCli, $base, $port, ['-t', 'public'], [], $logFile);
        $checks = [
            '/' => ['web/bootstrap.php', 'site root explains missing web folder files'],
            '/setup.php' => ['web/bootstrap.php, web/setup_web.php, web/schema.sql', 'setup page explains missing web folder files'],
            '/update.php' => ['web/bootstrap.php, web/setup_web.php, web/updater.php, web/schema.sql', 'update page explains missing web folder files'],
        ];
        foreach ($checks as $path => [$missingList, $label]) {
            $ch = curl_init("http://127.0.0.1:$port$path");
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
            $body = (string) curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            check($label, $status === 500 && str_contains($body, $missingList) && str_contains($body, 'Upload the complete') && str_contains($body, 'document root'), "status $status body " . substr($body, 0, 300));
        }
        $ch = curl_init("http://127.0.0.1:$port/php-version-test.php");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
        $body = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        check('old PHP version page explains version problem', $status === 500 && str_contains($body, 'Sightline needs PHP 8.1 or newer') && str_contains($body, '8.0.30') && str_contains($body, 'MultiPHP Manager'), "status $status body " . substr($body, 0, 300));
    } finally {
        if ($proc !== null) {
            stop_server($proc);
        }
        smoke_remove_dir($base);
    }
}

function smoke_test_update_zip_extraction(): void
{
    global $root;
    require_once $root . '/web/updater.php';
    $base = sys_get_temp_dir() . '/sightline-smoke-zip-' . getmypid() . '-' . bin2hex(random_bytes(4));
    if (!mkdir($base, 0700, true) && !is_dir($base)) {
        check('create temp folder for update zip test', false, $base);
        return;
    }
    try {
        $zipPath = $base . '/archive.zip';
        $zip = new ZipArchive();
        $opened = $zip->open($zipPath, ZipArchive::CREATE);
        if ($opened !== true) {
            check('build a test update zip archive', false, 'ZipArchive open error ' . $opened);
            return;
        }
        $zip->addFromString('repo-main/public/index.php', "<?php echo 'smoke';\n");
        $zip->addFromString('repo-main/public/index.html', '<html>smoke</html>');
        $zip->addFromString('repo-main/web/bootstrap.php', "<?php const SIGHTLINE_VERSION = '1.3.0';\n");
        $zip->addFromString('repo-main/web/schema.sql', "SELECT 1;\n");
        $zip->addFromString('repo-main/config/config.php', 'keep');
        $zip->addFromString('repo-main/.hidden/file', 'skip');
        $zip->close();

        $expected = ['public/index.html', 'public/index.php', 'web/bootstrap.php', 'web/schema.sql'];
        $paths = [
            'ZipArchive' => 'web_update_extract_zip_with_ziparchive',
            'pure PHP' => 'web_update_extract_zip_pure_php',
        ];
        foreach ($paths as $label => $extractor) {
            $dest = $base . '/' . ($label === 'pure PHP' ? 'pure' : 'ziparchive');
            mkdir($dest, 0700, true);
            $files = $extractor($zipPath, $dest);
            sort($files);
            check($label . ' update extraction returns the app files', $files === $expected, json_encode($files));
            check($label . ' update extraction writes file contents', is_file($dest . '/web/bootstrap.php') && str_contains((string) file_get_contents($dest . '/web/bootstrap.php'), "'1.3.0'"), 'missing extracted file');
            check($label . ' update extraction skips protected and hidden files', !file_exists($dest . '/config/config.php') && !file_exists($dest . '/.hidden/file'), 'protected file was extracted');
            $badZip = $base . '/bad.zip';
            file_put_contents($badZip, 'not a zip archive');
            try {
                $extractor($badZip, $dest . '-bad');
                check($label . ' update extraction rejects a bad zip', false, 'no exception thrown');
            } catch (RuntimeException $e) {
                check($label . ' update extraction rejects a bad zip', str_contains($e->getMessage(), 'not a valid zip file'), $e->getMessage());
            }
        }
    } finally {
        smoke_remove_dir($base);
    }
}

// ── Prepare the test database ───────────────────────────────────────────────
try {
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $config['host'], $config['port'], $config['name']),
        $config['user'], $config['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $schemaFile = __DIR__ . '/../web/schema.sql';
    $schemaSql = (string) file_get_contents($schemaFile);
    check('schema has no legacy demo column', preg_match('/\bis_demo\b/i', $schemaSql) !== 1);
    require_once __DIR__ . '/../web/setup_web.php';
    web_setup_apply_schema($pdo, $schemaFile);
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach (['sessions', 'site_agents', 'site_commands', 'user_sites', 'website_alerts', 'website_checks', 'website_monitors', 'findings', 'assets', 'scan_candidates', 'subnet_scans', 'scans', 'credentials', 'cloud_accounts', 'schedules', 'activity', 'app_settings', 'users', 'sites', 'people', 'departments', 'manufacturers', 'categories', 'device_types', 'roles'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    $now = gmdate('Y-m-d\TH:i:s') . '.000Z';
    foreach (['assets', 'credentials', 'cloud_accounts', 'schedules'] as $legacyTable) {
        $pdo->exec("ALTER TABLE `$legacyTable` ADD COLUMN is_demo TINYINT(1) NOT NULL DEFAULT 0");
    }
    $assetColumns = 'id, hostname, ip_configurations, installed_apps, memory_modules, shares, printers, lldp_links, open_ports, sources, tags, notes, manual_fields, pending_changes, category_id, first_seen, last_seen, created_at, updated_at, is_demo';
    $assetStmt = $pdo->prepare("INSERT INTO assets ($assetColumns) VALUES (?, ?, '[]', '[]', '[]', '[]', '[]', '[]', '[]', '[]', '[]', '', '[]', '{}', 'unclassified', ?, ?, ?, ?, ?)");
    $assetStmt->execute(['ast_legacy_demo', 'legacy-demo', $now, $now, $now, $now, 1]);
    $assetStmt->execute(['ast_legacy_real', 'legacy-real', $now, $now, $now, $now, 0]);
    $findingStmt = $pdo->prepare('INSERT INTO findings (id, asset_id, title, description, severity, category, remediation, status, detected_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $findingStmt->execute(['fnd_legacy_demo', 'ast_legacy_demo', 'Old sample finding', 'Old sample finding.', 'medium', 'Old sample', 'None', 'open', $now]);
    $findingStmt->execute(['fnd_legacy_demo_title', 'ast_legacy_real', 'Demo: old sample finding', 'Old sample finding.', 'medium', 'Old sample', 'None', 'open', $now]);
    $findingStmt->execute(['fnd_legacy_real', 'ast_legacy_real', 'Real old finding', 'Real finding.', 'medium', 'Real', 'None', 'open', $now]);
    $credStmt = $pdo->prepare('INSERT INTO credentials (id, name, protocol, kind, summary, meta, secret_encrypted, created_at, is_demo) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $credStmt->execute(['cred_legacy_demo', 'Demo SNMP', 'snmp', 'snmp_v2c', 'Demo', '{}', '', $now, 1]);
    $credStmt->execute(['cred_legacy_real', 'Real SNMP', 'snmp', 'snmp_v2c', 'Real', '{}', '', $now, 0]);
    $cloudStmt = $pdo->prepare('INSERT INTO cloud_accounts (id, provider, name, account_id, regions, summary, meta, credential_encrypted, created_at, is_demo) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $cloudStmt->execute(['cloud_legacy_demo', 'aws', 'Demo AWS', 'demo', '[]', 'Demo', '{}', '', $now, 1]);
    $cloudStmt->execute(['cloud_legacy_real', 'aws', 'Real AWS', 'real', '[]', 'Real', '{}', '', $now, 0]);
    $scheduleStmt = $pdo->prepare('INSERT INTO schedules (id, name, target, profile, protocols, created_at, is_demo) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $scheduleStmt->execute(['sch_legacy_demo', 'Demo schedule', '192.168.10.0/24', 'quick', '["snmp"]', $now, 1]);
    $scheduleStmt->execute(['sch_legacy_real', 'Real schedule', '192.168.10.0/24', 'quick', '["snmp"]', $now, 0]);
    $scanStmt = $pdo->prepare('INSERT INTO scans (id, name, target, profile, mode, protocols, credential_ids, logs, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $scanStmt->execute(['scan_legacy_demo', 'Demo scan', '192.168.50.0/24', 'quick', 'demo', '["snmp"]', '[]', '[]', $now]);
    $scanStmt->execute(['scan_legacy_real', 'Real scan', '192.168.50.0/24', 'quick', 'live', '["ssh"]', '[]', '[]', $now]);
    $pdo->prepare('INSERT INTO activity (id, type, title, detail, created_at) VALUES (?, ?, ?, ?, ?)')->execute(['act_legacy_demo', 'scan', 'Demo scan started', 'Old sample.', $now]);
    $pdo->prepare('INSERT INTO activity (id, type, title, detail, created_at) VALUES (?, ?, ?, ?, ?)')->execute(['act_legacy_real', 'scan', 'Real scan started', 'Real.', $now]);
    web_setup_apply_schema($pdo, $schemaFile);
    $legacyColumns = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'is_demo'")->fetchColumn();
    check('schema upgrade drops the legacy demo column', $legacyColumns === 0, $legacyColumns . ' is_demo columns left');
    $demoLeft = [];
    foreach ([['assets', 'ast_legacy_demo'], ['findings', 'fnd_legacy_demo'], ['findings', 'fnd_legacy_demo_title'], ['credentials', 'cred_legacy_demo'], ['cloud_accounts', 'cloud_legacy_demo'], ['schedules', 'sch_legacy_demo'], ['scans', 'scan_legacy_demo'], ['activity', 'act_legacy_demo']] as [$table, $id]) {
        if ((int) $pdo->query("SELECT COUNT(*) FROM `$table` WHERE id = '$id'")->fetchColumn() > 0) {
            $demoLeft[] = "$table:$id";
        }
    }
    check('schema upgrade removes legacy Demo lab rows', $demoLeft === [], implode(', ', $demoLeft));
    $realMissing = [];
    foreach ([['assets', 'ast_legacy_real'], ['findings', 'fnd_legacy_real'], ['credentials', 'cred_legacy_real'], ['cloud_accounts', 'cloud_legacy_real'], ['schedules', 'sch_legacy_real'], ['scans', 'scan_legacy_real'], ['activity', 'act_legacy_real']] as [$table, $id]) {
        if ((int) $pdo->query("SELECT COUNT(*) FROM `$table` WHERE id = '$id'")->fetchColumn() === 0) {
            $realMissing[] = "$table:$id";
        }
    }
    check('schema upgrade keeps real rows', $realMissing === [], implode(', ', $realMissing));
    foreach (['findings', 'assets', 'credentials', 'cloud_accounts', 'schedules', 'scans', 'activity'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $legacyPermissions = ['inventory.view', 'inventory.manage', 'findings.manage', 'discovery.view', 'discovery.run', 'integrations.view', 'integrations.manage', 'users.manage'];
    $roleStmt = $pdo->prepare('INSERT INTO roles (id, name, description, permissions, is_builtin, created_at, updated_at) VALUES (?, ?, ?, ?, 1, ?, ?)');
    $roleStmt->execute(['role_admin', 'Administrator', 'Full access to inventory, discovery, integrations and access control.', json_encode($legacyPermissions), $now, $now]);
    web_setup_seed_defaults($pdo);
    $migratedAdmin = $pdo->query("SELECT name, permissions FROM roles WHERE id = 'role_admin'")->fetch(PDO::FETCH_ASSOC);
    $migratedPermissions = is_array(json_decode((string) ($migratedAdmin['permissions'] ?? ''), true)) ? json_decode((string) $migratedAdmin['permissions'], true) : [];
    $migratedSiteAdmin = $pdo->query("SELECT name, permissions FROM roles WHERE id = 'role_site_admin'")->fetch(PDO::FETCH_ASSOC);
    check('setup migrates Administrator to Super Admin', ($migratedAdmin['name'] ?? '') === 'Super Admin' && in_array('sites.manage', $migratedPermissions, true), 'admin ' . json_encode($migratedAdmin));
    check('setup adds the built-in Site Admin role', ($migratedSiteAdmin['name'] ?? '') === 'Site Admin' && json_decode((string) ($migratedSiteAdmin['permissions'] ?? ''), true) === ['sites.manage'], 'site admin ' . json_encode($migratedSiteAdmin));
} catch (Throwable $e) {
    fwrite(STDERR, "Database preparation failed: {$e->getMessage()}\n");
    exit(1);
}

// ── Start mock server and site ──────────────────────────────────────────────
$mockPort = free_port();
$sitePort = free_port();
$baseUrl = "http://127.0.0.1:$sitePort";
$mockUrl = "http://127.0.0.1:$mockPort";
$logDir = sys_get_temp_dir();
$mockProc = start_server($phpCli, $root, $mockPort, [__DIR__ . '/mock-router.php'], ['MOCK_STATE' => $stateFile, 'SIGHTLINE_DISABLE_UPDATE_CHECK' => '1'], "$logDir/sightline-smoke-mock.log");

// Optional mock SSH server for live SSH scan tests (needs Node and the ssh2 package).
$sshPort = 0;
$sshProc = null;
$ssh2Module = getenv('SIGHTLINE_SSH2_MODULE') ?: $root . '/node_modules/ssh2';
$nodeBin = getenv('SIGHTLINE_NODE_BIN') ?: 'node';
$nodePath = trim((string) @shell_exec('command -v ' . escapeshellarg($nodeBin) . ' 2>/dev/null'));
if ($nodePath !== '' && is_dir($ssh2Module)) {
    $sshLog = "$logDir/sightline-smoke-ssh.log";
    $sshDesc = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $sshLog, 'a']];
    $sshPipes = [];
    $sshProc = @proc_open([$nodePath, __DIR__ . '/mock-ssh-server.cjs'], $sshDesc, $sshPipes, $root, array_merge(getenv(), ['SIGHTLINE_SSH2_MODULE' => $ssh2Module]));
    if (is_resource($sshProc)) {
        stream_set_blocking($sshPipes[1], false);
        $deadline = microtime(true) + 10;
        $buffer = '';
        while (microtime(true) < $deadline) {
            $line = fgets($sshPipes[1]);
            if (is_string($line)) {
                $buffer .= $line;
                if (preg_match('/^PORT (\d+)/m', $buffer, $m) === 1) {
                    $sshPort = (int) $m[1];
                    break;
                }
            } else {
                usleep(100000);
            }
        }
    }
}
if ($sshPort === 0) {
    echo "  NOTE  Mock SSH server not started; SSH live scan checks will be skipped.\n";
}

$siteProc = start_server($phpCli, $root, $sitePort, ['-t', 'public', 'public/router.php'], [
    'SIGHTLINE_DB_HOST' => $config['host'], 'SIGHTLINE_DB_PORT' => $config['port'], 'SIGHTLINE_DB_NAME' => $config['name'],
    'SIGHTLINE_DB_USER' => $config['user'], 'SIGHTLINE_DB_PASSWORD' => $config['password'], 'SIGHTLINE_APP_KEY' => $config['app_key'],
    'SIGHTLINE_UPDATE_API_BASE' => $mockUrl, 'SIGHTLINE_RDAP_BASE_URL' => "$mockUrl/rdap", 'SIGHTLINE_DISABLE_UPDATE_CHECK' => '1',
    'SIGHTLINE_DEVICE_IMAGE_SEARCH_URL' => "$mockUrl/openverse", 'SIGHTLINE_COMMONS_IMAGE_SEARCH_URL' => "$mockUrl/commons",
], "$logDir/sightline-smoke-site.log");

$adminJar = jar_file('admin');
$viewerJar = jar_file('viewer');

try {
    echo "\nUI and static files\n";
    $r = req('GET', '/');
    check('GET / returns the shared UI HTML', $r['status'] === 200 && str_contains($r['body'], '<div id="root">') && str_contains($r['headers']['content-type'] ?? '', 'text/html'), "status {$r['status']}");
    $r = req('GET', '/assets');
    check('SPA route /assets returns index.html', $r['status'] === 200 && str_contains($r['body'], '<div id="root">'));
    $r = req('GET', '/api/nope');
    check('unknown API without sign-in returns 401', $r['status'] === 401 && ($r['json']['error'] ?? '') === 'Sign in to continue.');
    $r = req('GET', '/api/health');
    check('signed-out health returns a heartbeat', $r['status'] === 200 && ($r['json']['ok'] ?? false) === true && ($r['json']['name'] ?? '') === 'Sightline' && !isset($r['json']['counts']));

    echo "\nFirst-run setup, login and account\n";
    $r = req('GET', '/api/auth/status');
    check('first status shows needsSetup', $r['status'] === 200 && ($r['json']['needsSetup'] ?? false) === true && ($r['json']['authenticated'] ?? true) === false);
    $r = req('POST', '/api/auth/setup', ['username' => 'admin@example.com', 'displayName' => 'Admin', 'password' => 'weak']);
    check('setup rejects a weak password', $r['status'] === 400 && str_contains($r['json']['error'] ?? '', 'uppercase'));
    $r = req('POST', '/api/auth/setup', ['username' => 'admin@example.com', 'displayName' => 'Admin', 'password' => 'Passw0rd!x'], $adminJar);
    check('setup creates the administrator and signs in', $r['status'] === 201 && ($r['json']['user']['roleId'] ?? '') === 'role_admin' && in_array('users.manage', $r['json']['user']['permissions'] ?? [], true), 'status ' . $r['status'] . ' ' . $r['body']);
    $r = req('POST', '/api/auth/setup', ['username' => 'other@example.com', 'displayName' => 'Other', 'password' => 'Passw0rd!x']);
    check('second setup is rejected', $r['status'] === 400);
    $r = req('GET', '/api/auth/status', null, $adminJar);
    check('status is authenticated after setup', ($r['json']['authenticated'] ?? false) === true && ($r['json']['user']['username'] ?? '') === 'admin@example.com');
    $r = req('GET', '/api/nope', null, $adminJar);
    check('unknown API with sign-in returns 404 JSON', $r['status'] === 404 && ($r['json']['error'] ?? '') === 'API route not found.');
    $r = req('POST', '/api/auth/logout', [], $adminJar);
    check('logout succeeds', $r['status'] === 200 && ($r['json']['ok'] ?? false) === true);
    $r = req('GET', '/api/auth/status', null, $adminJar);
    check('status is signed out after logout', ($r['json']['authenticated'] ?? true) === false);
    $r = req('POST', '/api/auth/login', ['username' => 'admin@example.com', 'password' => 'wrong'], $adminJar);
    check('login rejects a bad password', $r['status'] === 401 && ($r['json']['error'] ?? '') === 'Invalid email or password.');
    $r = req('POST', '/api/auth/login', ['username' => 'admin@example.com', 'password' => 'Passw0rd!x'], $adminJar);
    check('login succeeds', $r['status'] === 200 && ($r['json']['user']['displayName'] ?? '') === 'Admin');
    $r = req('PATCH', '/api/account/theme', ['theme' => 'light'], $adminJar);
    check('theme can change', $r['status'] === 200 && ($r['json']['theme'] ?? '') === 'light');
    $r = req('PATCH', '/api/account/password', ['currentPassword' => 'wrong', 'password' => 'NewPass1!x'], $adminJar);
    check('password change rejects a wrong current password', $r['status'] === 400);
    $r = req('PATCH', '/api/account/password', ['currentPassword' => 'Passw0rd!x', 'password' => 'NewPass1!x'], $adminJar);
    check('password change succeeds', $r['status'] === 200 && ($r['json']['ok'] ?? false) === true);
    $r = req('GET', '/api/health', null, $adminJar);
    check('signed-in health returns full details', $r['status'] === 200 && isset($r['json']['counts']['assets'], $r['json']['protocolHealth']));
    $r = req('GET', '/api/meta', null, $adminJar);
    check('meta lists type labels and profiles', $r['status'] === 200 && ($r['json']['typeLabels']['server'] ?? '') === 'Servers' && count($r['json']['profiles'] ?? []) === 7);
    $r = req('GET', '/api/capabilities', null, $adminJar);
    $cap = $r['json'] ?? [];
    check('capabilities describe the PHP form limits', $r['status'] === 200 && ($cap['form'] ?? '') === 'php' && ($cap['scans']['live'] ?? false) === true && ($cap['scans']['protocols'] ?? []) === ['ssh'] && ($cap['deviceImages'] ?? false) === true && ($cap['credentialTests']['ssh'] ?? false) === true && ($cap['credentialTests']['snmp'] ?? true) === false && ($cap['terminals']['ssh'] ?? true) === false && ($cap['windowsActions']['power'] ?? true) === false && ($cap['schedules'] ?? true) === false && ($cap['cloudSync'] ?? true) === false && ($cap['sharedContacts'] ?? true) === false && ($cap['siteSync'] ?? true) === false, 'body ' . $r['body']);

    echo "\nSites, directories and categories\n";
    $r = req('POST', '/api/sites', ['name' => 'Denver Office'], $adminJar);
    check('create site', $r['status'] === 201 && ($r['json']['site']['name'] ?? '') === 'Denver Office');
    $siteId = $r['json']['site']['id'] ?? '';
    $r = req('POST', '/api/sites', ['name' => 'Denver Office'], $adminJar);
    check('duplicate site is rejected', $r['status'] === 400 && str_contains($r['json']['error'] ?? '', 'already exists'));
    $r = req('POST', '/api/sites', ['name' => 'Austin Lab'], $adminJar);
    $site2Id = $r['json']['site']['id'] ?? '';
    check('create second site', $r['status'] === 201 && $site2Id !== '');
    $r = req('PATCH', '/api/sites/' . $siteId, ['name' => 'Denver HQ'], $adminJar);
    check('rename site', $r['status'] === 200 && ($r['json']['site']['name'] ?? '') === 'Denver HQ');
    $r = req('POST', '/api/people', ['name' => 'Dana Smith'], $adminJar);
    check('create person', $r['status'] === 201 && ($r['json']['person']['name'] ?? '') === 'Dana Smith');
    $r = req('POST', '/api/departments', ['name' => 'Finance'], $adminJar);
    check('create department', $r['status'] === 201);
    $r = req('POST', '/api/manufacturers', ['name' => 'Dell'], $adminJar);
    check('create manufacturer', $r['status'] === 201);
    $r = req('POST', '/api/device-types', ['label' => 'Virtual machine'], $adminJar);
    check('create custom device type', $r['status'] === 201 && ($r['json']['deviceType']['builtIn'] ?? true) === false);
    $customTypeId = $r['json']['deviceType']['id'] ?? '';
    $r = req('DELETE', '/api/device-types/' . $customTypeId, null, $adminJar);
    check('delete custom device type', $r['status'] === 200);
    $r = req('DELETE', '/api/device-types/dtype_server', null, $adminJar);
    check('built-in device type cannot be deleted', $r['status'] === 409);
    $r = req('POST', '/api/categories', ['name' => 'Lab gear'], $adminJar);
    check('create category', $r['status'] === 201 && ($r['json']['category']['name'] ?? '') === 'Lab gear');
    $categoryId = $r['json']['category']['id'] ?? '';
    $r = req('PATCH', '/api/categories/' . $categoryId, ['name' => 'Lab equipment'], $adminJar);
    check('rename category', $r['status'] === 200 && ($r['json']['category']['name'] ?? '') === 'Lab equipment');
    $r = req('GET', '/api/sites', null, $adminJar);
    check('site list includes assetCount', $r['status'] === 200 && count($r['json']['items'] ?? []) === 2 && array_key_exists('assetCount', $r['json']['items'][0] ?? []));
    $r = req('DELETE', '/api/sites/' . $siteId, null, $adminJar);
    check('unused site can be deleted', $r['status'] === 200);
    $r = req('POST', '/api/sites', ['name' => 'Denver HQ'], $adminJar);
    $siteId = $r['json']['site']['id'] ?? '';
    check('recreate site for assets', $r['status'] === 201 && $siteId !== '');

    echo "\nUsers, roles and permissions\n";
    $r = req('GET', '/api/roles', null, $adminJar);
    $roleNames = array_column($r['json']['items'] ?? [], 'name');
    check('built-in roles include Super Admin and Site Admin', $r['status'] === 200 && in_array('Super Admin', $roleNames, true) && in_array('Site Admin', $roleNames, true), 'roles ' . implode(', ', $roleNames));
    $r = req('POST', '/api/users', ['username' => 'viewer@example.com', 'displayName' => 'Viewer One', 'roleId' => 'role_viewer', 'password' => 'Viewer1!x'], $adminJar);
    check('create viewer user', $r['status'] === 201 && ($r['json']['user']['roleName'] ?? '') === 'Viewer');
    $viewerId = $r['json']['user']['id'] ?? '';
    $r = req('POST', '/api/users', ['username' => 'viewer@example.com', 'displayName' => 'Viewer Two', 'roleId' => 'role_viewer', 'password' => 'Viewer1!x'], $adminJar);
    check('duplicate email is rejected', $r['status'] === 409);
    $r = req('POST', '/api/roles', ['name' => 'Auditor', 'description' => 'Read only', 'permissions' => ['inventory.view']], $adminJar);
    check('create custom role', $r['status'] === 201 && ($r['json']['role']['name'] ?? '') === 'Auditor');
    $roleId = $r['json']['role']['id'] ?? '';
    $r = req('POST', '/api/roles', ['name' => 'Bad role', 'permissions' => ['inventory.manage']], $adminJar);
    check('edit assets without view is rejected', $r['status'] === 400);
    $r = req('DELETE', '/api/roles/' . $roleId, null, $adminJar);
    check('unused custom role can be deleted', $r['status'] === 200);
    $r = req('DELETE', '/api/roles/role_admin', null, $adminJar);
    check('built-in role cannot be deleted', $r['status'] === 400);
    $r = req('PATCH', '/api/users/' . ($r['json']['user']['id'] ?? 'x'), ['roleId' => 'role_viewer'], $adminJar);
    $me = req('GET', '/api/auth/status', null, $adminJar)['json']['user'] ?? [];
    $r = req('PATCH', '/api/users/' . ($me['id'] ?? 'x'), ['roleId' => 'role_viewer'], $adminJar);
    check('admin cannot change own role', $r['status'] === 400);
    $r = req('PATCH', '/api/users/' . ($me['id'] ?? 'x'), ['displayName' => 'Administrator'], $adminJar);
    check('admin can change own display name', $r['status'] === 200 && ($r['json']['user']['displayName'] ?? '') === 'Administrator');
    $r = req('GET', '/api/users/' . $viewerId . '/sessions', null, $adminJar);
    check('user sessions list works', $r['status'] === 200 && is_array($r['json']['items'] ?? null));
    $r = req('POST', '/api/auth/login', ['username' => 'viewer@example.com', 'password' => 'Viewer1!x'], $viewerJar);
    check('viewer can sign in', $r['status'] === 200 && ($r['json']['user']['roleId'] ?? '') === 'role_viewer');
    $r = req('POST', '/api/assets', ['hostname' => 'NOPE'], $viewerJar);
    check('viewer cannot add assets', $r['status'] === 403);
    $r = req('GET', '/api/users', null, $viewerJar);
    check('viewer cannot list users', $r['status'] === 403);
    $r = req('GET', '/api/overview', null, $viewerJar);
    check('viewer can read the overview', $r['status'] === 200 && isset($r['json']['stats']));
    $r = req('POST', '/api/users', ['username' => 'siteadmin@example.com', 'displayName' => 'Site Admin One', 'roleId' => 'role_site_admin', 'password' => 'SiteAdmin1!x', 'siteIds' => [$siteId]], $adminJar);
    check('create Site Admin assigned to one remote site', $r['status'] === 201 && ($r['json']['user']['roleName'] ?? '') === 'Site Admin' && ($r['json']['user']['siteIds'] ?? null) === [$siteId], 'body ' . $r['body']);
    $siteAdminId = $r['json']['user']['id'] ?? '';
    $r = req('PATCH', '/api/users/' . $siteAdminId, ['siteIds' => [$site2Id]], $adminJar);
    check('update Site Admin remote site assignments', $r['status'] === 200 && ($r['json']['user']['siteIds'] ?? null) === [$site2Id], 'body ' . $r['body']);
    $r = req('PATCH', '/api/users/' . $siteAdminId, ['siteIds' => [$siteId]], $adminJar);
    check('restore Site Admin remote site assignment', $r['status'] === 200 && ($r['json']['user']['siteIds'] ?? null) === [$siteId], 'body ' . $r['body']);
    $r = req('PATCH', '/api/users/' . $siteAdminId, ['siteIds' => ['site_missing']], $adminJar);
    check('invalid remote site assignment is rejected', $r['status'] === 400);
    $siteAdminJar = jar_file('siteadmin');
    $r = req('POST', '/api/auth/login', ['username' => 'siteadmin@example.com', 'password' => 'SiteAdmin1!x'], $siteAdminJar);
    check('Site Admin can sign in', $r['status'] === 200 && ($r['json']['user']['roleId'] ?? '') === 'role_site_admin', 'status ' . $r['status'] . ' ' . $r['body']);
    $r = req('GET', '/api/users', null, $siteAdminJar);
    check('Site Admin cannot manage web users', $r['status'] === 403);
    $r = req('GET', '/api/agents', null, $siteAdminJar);
    $assignedIds = array_column($r['json']['items'] ?? [], 'siteId');
    check('Site Admin sees only assigned remote sites', $r['status'] === 200 && $assignedIds === [$siteId], 'body ' . substr($r['body'], 0, 300));
    $r = req('POST', '/api/sites/' . $site2Id . '/agent-key', [], $siteAdminJar);
    check('Site Admin cannot create a key for an unassigned site', $r['status'] === 403);
    $r = req('DELETE', '/api/sites/' . $site2Id . '/agent-key', null, $siteAdminJar);
    check('Site Admin cannot revoke a key for an unassigned site', $r['status'] === 403);
    $r = req('POST', '/api/site-commands', ['siteId' => $site2Id, 'type' => 'check_status', 'payload' => []], $siteAdminJar);
    check('Site Admin cannot queue a command for an unassigned site', $r['status'] === 403);
    $r = req('POST', '/api/sites/' . $siteId . '/agent-key', [], $siteAdminJar);
    check('Site Admin can create a key for an assigned site', $r['status'] === 201 && str_starts_with($r['json']['key'] ?? '', 'sk_'), 'body ' . $r['body']);
    $r = req('DELETE', '/api/sites/' . $siteId . '/agent-key', null, $siteAdminJar);
    check('Site Admin can revoke a key for an assigned site', $r['status'] === 200);
    $r = req('POST', '/api/site-commands', ['siteId' => $siteId, 'type' => 'check_status', 'payload' => []], $siteAdminJar);
    $siteAdminCmdId = $r['json']['command']['id'] ?? '';
    check('Site Admin can queue a command for an assigned site', $r['status'] === 201 && $siteAdminCmdId !== '', 'body ' . $r['body']);
    $r = req('DELETE', '/api/site-commands/' . $siteAdminCmdId, null, $siteAdminJar);
    check('Site Admin can cancel a command for an assigned site', $r['status'] === 200);

    echo "\nAssets, findings and exports\n";
    $r = req('POST', '/api/assets', ['hostname' => 'web-01', 'ip' => '10.20.30.11', 'type' => 'server', 'status' => 'online', 'criticality' => 'high', 'siteId' => $siteId, 'owner' => 'Dana Smith', 'department' => 'Finance', 'manufacturer' => 'Dell', 'location' => 'Room 1', 'tags' => ['Prod', 'web'], 'notes' => 'Primary web server'], $adminJar);
    check('create manual asset', $r['status'] === 201 && ($r['json']['asset']['hostname'] ?? '') === 'web-01' && ($r['json']['asset']['siteName'] ?? '') === 'Denver HQ' && ($r['json']['asset']['categoryId'] ?? '') === 'computers' && in_array('prod', $r['json']['asset']['tags'] ?? [], true), 'status ' . $r['status'] . ' ' . $r['body']);
    $assetId = $r['json']['asset']['id'] ?? '';
    $r = req('POST', '/api/assets', [], $adminJar);
    check('asset hostname is required', $r['status'] === 400);
    $r = req('POST', '/api/assets', ['hostname' => 'bad-type', 'type' => 'toaster'], $adminJar);
    check('asset type is validated', $r['status'] === 400);
    $r = req('GET', '/api/assets?search=web-01', null, $adminJar);
    check('asset list search finds the asset', $r['status'] === 200 && ($r['json']['total'] ?? 0) === 1 && ($r['json']['items'][0]['hostname'] ?? '') === 'web-01');
    $r = req('GET', '/api/assets?site=' . urlencode($siteId) . '&status=online', null, $adminJar);
    check('asset list filters by site and status', ($r['json']['total'] ?? 0) === 1);
    $r = req('GET', '/api/assets/' . $assetId, null, $adminJar);
    check('asset detail has findings, activity and manual state', $r['status'] === 200 && ($r['json']['asset']['id'] ?? '') === $assetId && is_array($r['json']['findings'] ?? null) && is_array($r['json']['manualFields'] ?? null));
    $r = req('PATCH', '/api/assets/' . $assetId, ['model' => 'PowerEdge R650', 'serial' => 'ABC123', 'openPorts' => [['port' => 443, 'protocol' => 'tcp', 'service' => 'https'], ['port' => 22, 'protocol' => 'tcp', 'service' => 'ssh']], 'memoryModules' => [['slot' => 'DIMM 1', 'capacityGb' => 16, 'inUse' => true]]], $adminJar);
    check('admin can edit system fields', $r['status'] === 200 && ($r['json']['asset']['model'] ?? '') === 'PowerEdge R650' && count($r['json']['asset']['openPorts'] ?? []) === 2 && in_array('model', $r['json']['manualFields'] ?? [], true), 'status ' . $r['status'] . ' ' . $r['body']);
    $r = req('PATCH', '/api/assets/' . $assetId, ['model' => 'Hacked', 'status' => 'offline'], $viewerJar);
    check('viewer cannot edit assets', $r['status'] === 403);
    $r = req('GET', '/api/assets/meta', null, $adminJar);
    check('assets meta lists sites, departments and people', $r['status'] === 200 && count($r['json']['sites'] ?? []) === 2 && in_array('Finance', $r['json']['departments'] ?? [], true) && in_array('Dana Smith', $r['json']['people'] ?? [], true));
    $r = req('PATCH', '/api/assets/bulk', ['assetIds' => [$assetId], 'siteId' => $site2Id], $adminJar);
    check('bulk moves assets to another site', $r['status'] === 200 && ($r['json']['updated'] ?? 0) === 1 && ($r['json']['site']['id'] ?? '') === $site2Id);
    $r = req('PATCH', '/api/assets/bulk', ['assetIds' => [$assetId], 'siteId' => null], $adminJar);
    check('bulk unassigns site', $r['status'] === 200 && ($r['json']['updated'] ?? 0) === 1);
    $r = req('PATCH', '/api/assets/bulk', ['assetIds' => [$assetId], 'siteId' => $siteId], $adminJar);
    $r = req('GET', '/api/export/assets.csv', null, $adminJar);
    check('CSV export has BOM, headers and totals', $r['status'] === 200 && str_starts_with($r['body'], "\xEF\xBB\xBFAsset ID,Hostname") && ($r['headers']['x-total-count'] ?? '') === '1' && str_contains($r['headers']['content-disposition'] ?? '', 'sightline-inventory-'), 'status ' . $r['status']);
    $r = req('GET', '/api/export/assets.json', null, $adminJar);
    check('JSON export has count and assets', $r['status'] === 200 && ($r['json']['count'] ?? 0) === 1 && ($r['json']['assets'][0]['hostname'] ?? '') === 'web-01');

    echo "\nScans, findings and overview\n";
    $seededIds = [];
    foreach ([
        ['hostname' => 'smoke-sw-01', 'ip' => '192.168.50.20', 'type' => 'switch', 'status' => 'online', 'criticality' => 'high', 'manufacturer' => 'TP-Link', 'model' => 'TL-SG3428'],
        ['hostname' => 'smoke-printer-01', 'ip' => '192.168.50.21', 'type' => 'printer', 'status' => 'warning', 'criticality' => 'low', 'manufacturer' => 'HP', 'model' => 'LaserJet Pro M404dn'],
        ['hostname' => 'smoke-pc-01', 'ip' => '192.168.50.22', 'type' => 'workstation', 'status' => 'online', 'criticality' => 'medium', 'manufacturer' => 'Dell', 'model' => 'OptiPlex 7010'],
    ] as $seedAsset) {
        $r = req('POST', '/api/assets', $seedAsset, $adminJar);
        check('seed scan asset ' . $seedAsset['hostname'], $r['status'] === 201, 'status ' . $r['status'] . ' ' . $r['body']);
        $seededIds[$seedAsset['hostname']] = $r['json']['asset']['id'] ?? '';
    }
    $stamp = gmdate('Y-m-d\TH:i:s') . '.000Z';
    $pdo->exec("UPDATE assets SET sources = '[\"snmp\",\"network\"]' WHERE hostname IN ('smoke-sw-01', 'smoke-printer-01')");
    $pdo->exec("UPDATE assets SET sources = '[\"network\"]' WHERE hostname = 'smoke-pc-01'");
    $scanId = 'scan_smoke_' . bin2hex(random_bytes(4));
    $pdo->prepare('INSERT INTO scans (id, name, target, profile, mode, protocols, credential_ids, status, progress, phase, discovered, updated, failed, started_at, completed_at, duration_ms, logs, error, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([$scanId, 'Smoke range scan', '192.168.50.0/24', 'quick', 'live', '["ssh"]', '[]', 'completed', 100, 'Completed', 3, 0, 0, $stamp, $stamp, 900, '[]', null, $stamp]);
    $findingId = 'fnd_smoke_' . bin2hex(random_bytes(4));
    $pdo->prepare('INSERT INTO findings (id, asset_id, title, description, severity, category, remediation, status, detected_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([$findingId, $seededIds['smoke-printer-01'] ?? '', 'Smoke: printer supply is low', 'Smoke test finding.', 'medium', 'Printer health', 'Replace the toner cartridge.', 'open', $stamp]);
    $r = req('POST', '/api/scans', ['target' => '192.168.50.10', 'mode' => 'batch', 'profile' => 'quick'], $adminJar);
    check('non-live scan mode is rejected', $r['status'] === 400 && str_contains($r['json']['error'] ?? '', 'Scan mode must be live'), 'status ' . $r['status'] . ' ' . $r['body']);
    $r = req('GET', '/api/scans', null, $adminJar);
    check('scan list returns items and active', $r['status'] === 200 && count($r['json']['items'] ?? []) === 1 && ($r['json']['active'] ?? null) === []);
    $r = req('GET', '/api/scans/' . $scanId, null, $adminJar);
    check('scan detail returns the scan', $r['status'] === 200 && ($r['json']['id'] ?? '') === $scanId);
    $r = req('POST', '/api/scans', ['target' => '8.8.8.8', 'mode' => 'live', 'profile' => 'quick'], $adminJar);
    check('live scan rejects a public target', $r['status'] === 400 && str_contains($r['json']['error'] ?? '', 'private networks'));
    $r = req('POST', '/api/scans', ['target' => '192.168.1.0/24', 'mode' => 'live', 'profile' => 'quick'], $adminJar);
    check('live SNMP scan is rejected with a clear web form message', $r['status'] === 400 && str_contains($r['json']['error'] ?? '', 'not available on the web form'));
    $r = req('POST', '/api/scans', ['target' => '192.168.1.0/24', 'mode' => 'live', 'profile' => 'deep'], $adminJar);
    check('live scan with unsupported protocols names SSH as the option', $r['status'] === 400 && str_contains($r['json']['error'] ?? '', 'SSH'));
    $r = req('POST', '/api/scans', ['target' => '192.168.1.0/24', 'mode' => 'live', 'profile' => 'custom', 'protocols' => ['ssh']], $adminJar);
    check('live SSH scan needs an SSH credential profile', $r['status'] === 400 && str_contains($r['json']['error'] ?? '', 'SSH credential'));
    $r = req('GET', '/api/findings', null, $adminJar);
    check('findings list includes the open finding', $r['status'] === 200 && ($r['json']['summary']['open'] ?? 0) === 1 && count($r['json']['items'] ?? []) === 1 && ($r['json']['items'][0]['assetHostname'] ?? '') !== '');
    $findingId = $r['json']['items'][0]['id'] ?? '';
    $r = req('PATCH', '/api/findings/' . $findingId, ['status' => 'resolved'], $adminJar);
    check('finding can be resolved', $r['status'] === 200 && ($r['json']['finding']['status'] ?? '') === 'resolved' && ($r['json']['finding']['resolvedAt'] ?? null) !== null);
    $r = req('GET', '/api/findings?status=open', null, $adminJar);
    check('resolved finding is filtered out of open list', ($r['json']['total'] ?? -1) === 0);
    $r = req('GET', '/api/overview', null, $adminJar);
    $ov = $r['json'] ?? [];
    check('overview returns the full shape', $r['status'] === 200 && ($ov['stats']['totalAssets'] ?? 0) === 4 && count($ov['typeDistribution'] ?? []) >= 3 && count($ov['sourceDistribution'] ?? []) >= 2 && count($ov['protocolHealth'] ?? []) === 5 && is_array($ov['attention'] ?? null) && is_array($ov['recentActivity'] ?? null) && is_array($ov['siteDistribution'] ?? null), 'total ' . ($ov['stats']['totalAssets'] ?? '?'));

    echo "\nCredentials, cloud, schedules and updates\n";
    $r = req('POST', '/api/credentials', ['name' => 'Core SNMP', 'kind' => 'snmp_v2c', 'fields' => [], 'secret' => ['community' => 'public-read-1']], $adminJar);
    check('create SNMP v2c credential stores the secret masked', $r['status'] === 201 && str_contains($r['json']['credential']['summary'] ?? '', 'Community') && !str_contains($r['body'], 'public-read-1') && ($r['json']['credential']['protocol'] ?? '') === 'snmp', 'status ' . $r['status'] . ' ' . $r['body']);
    $credId = $r['json']['credential']['id'] ?? '';
    $r = req('GET', '/api/credentials', null, $adminJar);
    check('credential list returns runtime info', $r['status'] === 200 && count($r['json']['items'] ?? []) === 1 && isset($r['json']['runtime']['wmi']));
    $r = req('POST', '/api/credentials/' . $credId . '/test', ['host' => '10.0.0.1'], $adminJar);
    check('credential test explains it runs on the portable app', $r['status'] === 200 && ($r['json']['ok'] ?? true) === false);
    $r = req('DELETE', '/api/credentials/' . $credId, null, $adminJar);
    check('delete credential', $r['status'] === 200);

    if ($sshPort > 0) {
        $r = req('POST', '/api/credentials', ['name' => 'Smoke SSH', 'kind' => 'ssh_password', 'hostHint' => '127.0.0.1', 'username' => 'inventory', 'fields' => ['port' => (string) $sshPort], 'secret' => ['password' => 'smoke-pass']], $adminJar);
        check('create SSH password credential', $r['status'] === 201 && ($r['json']['credential']['protocol'] ?? '') === 'ssh' && !str_contains($r['body'], 'smoke-pass'), 'body ' . $r['body']);
        $sshCredId = $r['json']['credential']['id'] ?? '';
        $r = req('POST', '/api/credentials/' . $sshCredId . '/test', [], $adminJar);
        check('SSH credential test connects to the mock host', $r['status'] === 200 && ($r['json']['ok'] ?? false) === true && str_contains($r['json']['message'] ?? '', 'SSH handshake succeeded'), 'body ' . $r['body']);
        $r = req('POST', '/api/credentials', ['name' => 'Bad SSH', 'kind' => 'ssh_password', 'hostHint' => '127.0.0.1', 'username' => 'inventory', 'fields' => ['port' => (string) $sshPort], 'secret' => ['password' => 'wrong-pass']], $adminJar);
        $badCredId = $r['json']['credential']['id'] ?? '';
        $r = req('POST', '/api/credentials/' . $badCredId . '/test', [], $adminJar);
        check('SSH credential test fails with a wrong password', $r['status'] === 200 && ($r['json']['ok'] ?? true) === false && str_contains(strtolower($r['json']['message'] ?? ''), 'authentication failed'), 'body ' . $r['body']);
        req('DELETE', '/api/credentials/' . $badCredId, null, $adminJar);
        $r = req('POST', '/api/scans', ['target' => '10.0.0.0/8', 'mode' => 'live', 'profile' => 'custom', 'protocols' => ['ssh'], 'credentialIds' => [$sshCredId]], $adminJar);
        check('live SSH scan rejects a target with more than 1024 addresses', $r['status'] === 400 && str_contains($r['json']['error'] ?? '', '1024'), 'body ' . $r['body']);
        // A range scan finds the mock host but does not add it automatically.
        $r = req('POST', '/api/scans', ['target' => '127.0.0.0/30', 'mode' => 'live', 'profile' => 'custom', 'protocols' => ['ssh'], 'credentialIds' => [$sshCredId]], $adminJar);
        check('live SSH range scan starts on the PHP worker', $r['status'] === 201 && in_array($r['json']['scan']['status'] ?? '', ['queued', 'running', 'completed'], true), 'status ' . $r['status'] . ' ' . $r['body']);
        $liveScanId = $r['json']['scan']['id'] ?? '';
        $scan = [];
        $deadline = microtime(true) + 30;
        while (microtime(true) < $deadline) {
            $r = req('GET', '/api/scans/' . $liveScanId, null, $adminJar);
            $scan = $r['json'] ?? [];
            if (in_array($scan['status'] ?? '', ['completed', 'failed'], true)) {
                break;
            }
            usleep(300000);
        }
        $logText = implode("\n", array_map(fn ($l) => $l['message'] ?? '', $scan['logs'] ?? []));
        check('range SSH scan keeps found devices for review', ($scan['status'] ?? '') === 'completed' && ($scan['discovered'] ?? -1) === 0 && ($scan['updated'] ?? -1) === 0 && ($scan['pendingCandidates'] ?? 0) === 1 && str_contains($logText, 'lt-smoke-01') && str_contains($logText, 'wait for review'), 'scan ' . json_encode(['status' => $scan['status'] ?? null, 'error' => $scan['error'] ?? null, 'logs' => $logText]));
        $r = req('GET', '/api/assets?search=lt-smoke-01', null, $adminJar);
        check('range SSH scan does not add the device to the inventory', ($r['status'] ?? 0) === 200 && ($r['json']['total'] ?? -1) === 0);
        $r = req('GET', '/api/scans/' . $liveScanId . '/candidates', null, $adminJar);
        $candidate = $r['json']['items'][0] ?? [];
        $candidateId = $candidate['id'] ?? '';
        check('scan candidates list the found device', $r['status'] === 200 && count($r['json']['items'] ?? []) === 1 && ($candidate['status'] ?? '') === 'pending' && ($candidate['hostname'] ?? '') === 'lt-smoke-01' && ($candidate['ip'] ?? '') === '127.0.0.1' && ($candidate['manufacturer'] ?? '') === 'Dell' && ($candidate['type'] ?? '') === 'workstation', 'body ' . $r['body']);
        $r = req('POST', '/api/scans/' . $liveScanId . '/candidates/cand_missing/add', [], $adminJar);
        check('adding an unknown found device returns 404', $r['status'] === 404);
        $r = req('POST', '/api/scans/' . $liveScanId . '/candidates/' . $candidateId . '/ignore', [], $adminJar);
        check('dismissing a found device works', $r['status'] === 200 && ($r['json']['candidate']['status'] ?? '') === 'ignored');
        $r = req('GET', '/api/scans/' . $liveScanId, null, $adminJar);
        check('dismissed device lowers the review count', ($r['json']['pendingCandidates'] ?? -1) === 0);
        $r = req('POST', '/api/scans/' . $liveScanId . '/candidates/' . $candidateId . '/add', [], $adminJar);
        check('a dismissed device cannot be added', $r['status'] === 400 && str_contains($r['json']['error'] ?? '', 'dismissed'));
        // A second range scan offers the device again. Select Add this time.
        $r = req('POST', '/api/scans', ['target' => '127.0.0.0/30', 'mode' => 'live', 'profile' => 'custom', 'protocols' => ['ssh'], 'credentialIds' => [$sshCredId]], $adminJar);
        $secondScanId = $r['json']['scan']['id'] ?? '';
        $scan2 = [];
        $deadline = microtime(true) + 30;
        while (microtime(true) < $deadline) {
            $r = req('GET', '/api/scans/' . $secondScanId, null, $adminJar);
            $scan2 = $r['json'] ?? [];
            if (in_array($scan2['status'] ?? '', ['completed', 'failed'], true)) {
                break;
            }
            usleep(300000);
        }
        check('second range SSH scan finds the device again', ($scan2['status'] ?? '') === 'completed' && ($scan2['discovered'] ?? -1) === 0 && ($scan2['pendingCandidates'] ?? 0) === 1, 'scan ' . json_encode(['status' => $scan2['status'] ?? null, 'error' => $scan2['error'] ?? null]));
        $r = req('GET', '/api/scans/' . $secondScanId . '/candidates', null, $adminJar);
        $candidate2Id = $r['json']['items'][0]['id'] ?? '';
        $r = req('POST', '/api/scans/' . $secondScanId . '/candidates/' . $candidate2Id . '/add', [], $adminJar);
        check('adding a found device creates the asset', $r['status'] === 200 && ($r['json']['asset']['hostname'] ?? '') === 'lt-smoke-01' && ($r['json']['candidate']['status'] ?? '') === 'added' && ($r['json']['candidate']['assetId'] ?? '') === ($r['json']['asset']['id'] ?? 'x'), 'body ' . $r['body']);
        $r = req('GET', '/api/scans/' . $secondScanId, null, $adminJar);
        check('adding the device clears the review count', ($r['json']['pendingCandidates'] ?? -1) === 0);
        $r = req('GET', '/api/assets?search=lt-smoke-01', null, $adminJar);
        $sshAsset = $r['json']['items'][0] ?? [];
        check('SSH scan adds the host as a workstation asset', $r['status'] === 200 && ($sshAsset['hostname'] ?? '') === 'lt-smoke-01' && ($sshAsset['manufacturer'] ?? '') === 'Dell' && ($sshAsset['model'] ?? '') === 'OptiPlex 7080' && ($sshAsset['os'] ?? '') === 'Ubuntu' && ($sshAsset['osVersion'] ?? '') === '24.04.1 LTS' && ($sshAsset['type'] ?? '') === 'workstation' && in_array('ssh', $sshAsset['sources'] ?? [], true), 'asset ' . json_encode($sshAsset));
        // A third range scan updates the existing asset and adds nothing new.
        $r = req('POST', '/api/scans', ['target' => '127.0.0.0/30', 'mode' => 'live', 'profile' => 'custom', 'protocols' => ['ssh'], 'credentialIds' => [$sshCredId]], $adminJar);
        $thirdScanId = $r['json']['scan']['id'] ?? '';
        $scan3 = [];
        $deadline = microtime(true) + 30;
        while (microtime(true) < $deadline) {
            $r = req('GET', '/api/scans/' . $thirdScanId, null, $adminJar);
            $scan3 = $r['json'] ?? [];
            if (in_array($scan3['status'] ?? '', ['completed', 'failed'], true)) {
                break;
            }
            usleep(300000);
        }
        check('range SSH scan updates the existing asset', ($scan3['status'] ?? '') === 'completed' && ($scan3['discovered'] ?? -1) === 0 && ($scan3['updated'] ?? 0) === 1 && ($scan3['pendingCandidates'] ?? -1) === 0, 'scan ' . json_encode(['status' => $scan3['status'] ?? null, 'error' => $scan3['error'] ?? null]));
        $r = req('GET', '/api/assets?search=lt-smoke-01', null, $adminJar);
        check('SSH scan does not duplicate the asset', ($r['json']['total'] ?? 0) === 1);
        // Read-only subnet investigation: finds the host, adds no assets.
        $assetsBeforeSubnet = req('GET', '/api/assets?pageSize=1', null, $adminJar)['json']['total'] ?? -1;
        $r = req('POST', '/api/subnet-scans', ['target' => '8.8.8.0/24'], $adminJar);
        check('subnet scan rejects a public target', $r['status'] === 400);
        $r = req('POST', '/api/subnet-scans', ['target' => '10.20.0.0/20'], $adminJar);
        check('subnet scan rejects more than 1024 addresses', $r['status'] === 400 && str_contains($r['json']['error'] ?? '', '1024'));
        $r = req('POST', '/api/subnet-scans', ['target' => '127.0.0.0/30', 'sshCredentialId' => $sshCredId], $adminJar);
        check('subnet investigation starts on the PHP worker', $r['status'] === 201 && ($r['json']['scan']['status'] ?? '') === 'queued' && ($r['json']['scan']['totalTargets'] ?? 0) === 2, 'body ' . $r['body']);
        $subnetScanId = $r['json']['scan']['id'] ?? '';
        $subnetScan = [];
        $deadline = microtime(true) + 40;
        while (microtime(true) < $deadline) {
            $r = req('GET', '/api/subnet-scans/' . $subnetScanId, null, $adminJar);
            $subnetScan = $r['json'] ?? [];
            if (in_array($subnetScan['status'] ?? '', ['completed', 'failed'], true)) {
                break;
            }
            usleep(300000);
        }
        $subnetLogs = implode("\n", array_map(fn ($l) => $l['message'] ?? '', $subnetScan['logs'] ?? []));
        $found = $subnetScan['devices'][0] ?? [];
        check('subnet investigation lists found devices with SSH facts', ($subnetScan['status'] ?? '') === 'completed' && count($subnetScan['devices'] ?? []) === 1 && ($found['ip'] ?? '') === '127.0.0.1' && ($found['hostname'] ?? '') === 'lt-smoke-01' && ($found['type'] ?? '') === 'workstation' && ($found['manufacturer'] ?? '') === 'Dell' && in_array('ssh', $found['sources'] ?? [], true) && in_array('network', $found['sources'] ?? [], true) && str_contains($subnetLogs, 'nothing added to the inventory'), 'scan ' . json_encode(['status' => $subnetScan['status'] ?? null, 'error' => $subnetScan['error'] ?? null, 'devices' => $subnetScan['devices'] ?? [], 'logs' => $subnetLogs]));
        $r = req('GET', '/api/assets?pageSize=1', null, $adminJar);
        check('subnet investigation does not change the inventory', ($r['json']['total'] ?? -2) === $assetsBeforeSubnet);
        $r = req('GET', '/api/subnet-scans', null, $adminJar);
        check('subnet investigation shows in history', $r['status'] === 200 && in_array($subnetScanId, array_column($r['json']['items'] ?? [], 'id'), true));
        $r = req('GET', '/api/subnet-scans/' . $subnetScanId . '/export.csv', null, null);
        check('subnet CSV export requires sign-in', $r['status'] === 401, 'status ' . $r['status']);
        $r = req('GET', '/api/subnet-scans/' . $subnetScanId . '/export.csv', null, $adminJar);
        $csvLines = preg_split('/\r?\n/', trim(preg_replace('/^\xEF\xBB\xBF/', '', $r['body']) ?? ''));
        check('subnet CSV export sends the device list as a download', $r['status'] === 200 && str_starts_with($r['headers']['content-type'] ?? '', 'text/csv') && preg_match('/attachment; filename="subnet-scan-127\.0\.0\.0-30-\d{4}-\d{2}-\d{2}\.csv"/', $r['headers']['content-disposition'] ?? '') === 1 && ($r['headers']['x-total-count'] ?? '') === '1' && str_starts_with($r['body'], "\xEF\xBB\xBF") && is_array($csvLines) && count($csvLines) === 2 && ($csvLines[0] ?? '') === 'IP address,Hostname,Type,Manufacturer,Model,Serial,OS,OS version,Firmware,MAC address,Open ports,Sources,LLDP links,Notes' && str_starts_with($csvLines[1] ?? '', '127.0.0.1,lt-smoke-01,') && str_contains($csvLines[1] ?? '', 'Workstations') && str_contains($csvLines[1] ?? '', 'SSH'), 'status ' . $r['status'] . ' headers ' . json_encode($r['headers']) . ' body ' . substr($r['body'], 0, 300));
        $r = req('DELETE', '/api/subnet-scans/' . $subnetScanId, null, $adminJar);
        check('subnet investigation can be removed', $r['status'] === 200 && ($r['json']['ok'] ?? false) === true);
        $r = req('GET', '/api/subnet-scans/' . $subnetScanId, null, $adminJar);
        check('removed subnet investigation returns 404', $r['status'] === 404);
        $r = req('GET', '/api/subnet-scans/' . $subnetScanId . '/export.csv', null, $adminJar);
        check('removed subnet investigation CSV export returns 404', $r['status'] === 404, 'status ' . $r['status']);
        $r = req('GET', '/api/capabilities', null, $adminJar);
        check('capabilities report subnet scan on the web form', ($r['json']['subnetScan'] ?? false) === true);
        // Browser database setup and upgrade page for shared hosting.
        $r = req('GET', '/setup.php', null, null);
        check('setup page asks for Super Admin sign in when accounts exist', $r['status'] === 200 && str_contains($r['body'], 'Super Admin sign in') && !str_contains($r['body'], 'Update database') && str_contains($r['body'], 'setup-login'), 'status ' . $r['status']);
        $r = req('GET', '/setup.php', null, $adminJar);
        check('setup page shows database status to an administrator', $r['status'] === 200 && str_contains($r['body'], 'Database status') && str_contains($r['body'], 'All tables are present') && str_contains($r['body'], 'Update database'), 'status ' . $r['status']);
        if (preg_match('/name="csrf" value="([a-f0-9]+)"/', $r['body'], $csrfMatch)) {
            $form = http_build_query(['csrf' => $csrfMatch[1], 'action' => 'upgrade']);
            $r = req('POST', '/setup.php', $form, $adminJar, ['Content-Type' => 'application/x-www-form-urlencoded']);
            check('setup page applies the schema upgrade', $r['status'] === 200 && str_contains($r['body'], 'Database updated') && str_contains($r['body'], 'Existing tables and data were kept') && str_contains($r['body'], 'Missing tables: none'), 'body ' . substr($r['body'], 0, 400));
            $r = req('POST', '/setup.php', http_build_query(['csrf' => 'bad', 'action' => 'upgrade']), $adminJar, ['Content-Type' => 'application/x-www-form-urlencoded']);
            check('setup page rejects a bad CSRF token', $r['status'] === 200 && str_contains($r['body'], 'Request expired'));
            $r = req('POST', '/setup.php', http_build_query(['csrf' => $csrfMatch[1], 'action' => 'install', 'db_host' => '127.0.0.1', 'db_port' => '3307', 'db_name' => 'sightline_web_test', 'db_user' => 'root']), $adminJar, ['Content-Type' => 'application/x-www-form-urlencoded']);
            check('setup page blocks fresh install when accounts exist', $r['status'] === 200 && str_contains($r['body'], 'Setup is locked'));
        } else {
            check('setup page includes a CSRF token', false);
        }
        // Direct GitHub update page (GET checks; the file update itself runs on a copy in the test suite notes).
        $r = req('GET', '/update.php', null, null);
        check('update page asks for Super Admin sign in', $r['status'] === 200 && str_contains($r['body'], 'Super Admin sign in') && str_contains($r['body'], 'update-login') && !str_contains($r['body'], 'Update now'), 'status ' . $r['status']);
        $r = req('GET', '/update.php', null, $viewerJar);
        check('update page hides update controls from a viewer', $r['status'] === 200 && str_contains($r['body'], 'Super Admin sign in') && !str_contains($r['body'], 'Update now'), 'status ' . $r['status']);
        $r = req('GET', '/update.php?check=1', null, $adminJar);
        check('update page shows the latest GitHub commit to an administrator', $r['status'] === 200 && str_contains($r['body'], 'Version status') && str_contains($r['body'], 'abcdef1') && str_contains($r['body'], 'Latest web update from the mock server') && str_contains($r['body'], 'Update now') && str_contains($r['body'], 'Installed version') && str_contains($r['body'], 'name="action" value="update"'), 'status ' . $r['status']);
        smoke_test_missing_web_files_pages();
        smoke_test_update_zip_extraction();


        $r = req('DELETE', '/api/credentials/' . $sshCredId, null, $adminJar);
        check('delete SSH credential', $r['status'] === 200);
    }
    $r = req('POST', '/api/cloud', ['provider' => 'aws', 'name' => 'Prod AWS', 'fields' => ['accessKeyId' => 'AKIA123456', 'secretAccessKey' => 'secret']], $adminJar);
    check('create cloud account is saved but not connected', $r['status'] === 201 && ($r['json']['account']['provider'] ?? '') === 'aws' && ($r['json']['account']['status'] ?? '') === 'saved' && !str_contains($r['body'], 'secret'));
    $cloudId = $r['json']['account']['id'] ?? '';
    $r = req('POST', '/api/cloud/' . $cloudId . '/sync', [], $adminJar);
    check('cloud sync explains it is not available', $r['status'] === 501 && str_contains($r['json']['error'] ?? '', 'not available'));
    $r = req('GET', '/api/cloud', null, $adminJar);
    check('cloud list returns items', $r['status'] === 200 && count($r['json']['items'] ?? []) === 1);
    $r = req('POST', '/api/schedules', ['target' => '192.168.10.0/24', 'mode' => 'batch', 'profile' => 'quick', 'cadence' => 'daily'], $adminJar);
    check('non-live schedule mode is rejected', $r['status'] === 400 && str_contains($r['json']['error'] ?? '', 'Scan mode must be live'), 'status ' . $r['status'] . ' ' . $r['body']);
    $r = req('POST', '/api/schedules', ['target' => '192.168.10.0/24', 'profile' => 'quick', 'cadence' => 'daily'], $adminJar);
    check('create schedule', $r['status'] === 201 && ($r['json']['schedule']['cadence'] ?? '') === 'daily' && ($r['json']['schedule']['mode'] ?? '') === 'live');
    $scheduleId = $r['json']['schedule']['id'] ?? '';
    $r = req('PATCH', '/api/schedules/' . $scheduleId, ['enabled' => false], $adminJar);
    check('pause schedule', $r['status'] === 200 && ($r['json']['schedule']['enabled'] ?? true) === false);
    $r = req('GET', '/api/schedules', null, $adminJar);
    check('schedule list', $r['status'] === 200 && count($r['json']['items'] ?? []) === 1);
    $r = req('DELETE', '/api/schedules/' . $scheduleId, null, $adminJar);
    check('delete schedule', $r['status'] === 200);
    file_put_contents($stateFile, '');
    $r = req('POST', '/api/updates/check', [], $adminJar);
    check('update check finds a newer release with a download link', $r['status'] === 200 && ($r['json']['updateAvailable'] ?? false) === true && ($r['json']['latestVersion'] ?? '') === '1.3.0' && str_ends_with($r['json']['downloadUrl'] ?? '', '.zip') && ($r['json']['repo'] ?? '') === 'robsiefken/sightline-web' && ($r['json']['currentVersion'] ?? '') === '1.2.2' && ($r['json']['intervalDays'] ?? 0) === 7, 'body ' . substr($r['body'], 0, 300));
    $r = req('GET', '/api/updates/status', null, $adminJar);
    check('update status serves the cached result', $r['status'] === 200 && ($r['json']['latestVersion'] ?? '') === '1.3.0' && ($r['json']['updateAvailable'] ?? false) === true);
    file_put_contents($stateFile, '404');
    $r = req('POST', '/api/updates/check', [], $adminJar);
    check('update check handles no published release', $r['status'] === 200 && ($r['json']['updateAvailable'] ?? true) === false && str_contains($r['json']['error'] ?? '', 'No published release'));
    file_put_contents($stateFile, '');
    $r = req('POST', '/api/updates/check', [], $viewerJar);
    check('viewer can check for updates', $r['status'] === 200 && ($r['json']['updateAvailable'] ?? false) === true);

    echo "\nSite sync and remote commands\n";
    $r = req('POST', '/api/sites/' . $siteId . '/agent-key', [], $adminJar);
    check('create site key returns the key once', $r['status'] === 201 && str_starts_with($r['json']['key'] ?? '', 'sk_') && str_starts_with($r['json']['keyPrefix'] ?? '', 'sk_'), 'body ' . $r['body']);
    $siteKey = $r['json']['key'] ?? '';
    $r = req('GET', '/api/agents', null, $adminJar);
    $agentItem = null;
    foreach ($r['json']['items'] ?? [] as $item) {
        if (($item['siteId'] ?? '') === $siteId) {
            $agentItem = $item;
        }
    }
    check('agents list shows the site has a key', $r['status'] === 200 && count($r['json']['items'] ?? []) === 2 && $agentItem !== null && ($agentItem['hasKey'] ?? false) === true && array_key_exists('syncStatus', $agentItem) && $agentItem['syncStatus'] === null && ($agentItem['queuedCount'] ?? -1) === 0, 'body ' . substr($r['body'], 0, 300));
    $r = req('GET', '/api/agent/config', null, $adminJar);
    check('old site agent config endpoint is removed', $r['status'] === 404);
    $r = req('GET', '/api/agent/config');
    check('old site agent endpoint needs no key handling', $r['status'] === 401 && str_contains($r['json']['error'] ?? '', 'sign in') === false && ($r['json']['error'] ?? '') !== '');
    // Asset on the other site, to check that site sync stays site specific.
    $r = req('POST', '/api/assets', ['hostname' => 'austin-ap', 'ip' => '10.20.40.9', 'type' => 'access_point', 'siteId' => $site2Id], $adminJar);
    $otherAssetId = $r['json']['asset']['id'] ?? '';
    check('create asset on the other site', $r['status'] === 201 && $otherAssetId !== '');
    $r = req('POST', '/api/site-sync', ['agentVersion' => '1.0.0', 'assets' => [], 'commandResults' => []]);
    check('site sync without key returns 401', $r['status'] === 401);
    $r = req('POST', '/api/site-sync', ['agentVersion' => '1.0.0', 'assets' => [], 'commandResults' => []], null, ['X-Site-Key' => 'sk_wrong']);
    check('site sync with a bad key returns 401', $r['status'] === 401);
    $r = req('POST', '/api/site-sync', [
        'agentVersion' => '1.0.0', 'platform' => 'win32', 'localSiteName' => 'Denver local',
        'assets' => [[
            'sourceId' => 'loc-sw-1', 'hostname' => 'site-switch', 'ip' => '10.20.30.2', 'mac' => 'aa:bb:cc:dd:ee:01',
            'type' => 'switch', 'manufacturer' => 'TP-Link', 'model' => 'TL-SG2210P', 'status' => 'online', 'criticality' => 'high',
            'location' => 'Comms room', 'openPorts' => [['port' => 22, 'protocol' => 'tcp', 'service' => 'ssh']], 'tags' => ['core'], 'notes' => 'Synced from Denver app',
        ]],
        'commandResults' => [],
    ], null, ['X-Site-Key' => $siteKey]);
    check('site sync creates the site asset', $r['status'] === 200 && ($r['json']['created'] ?? 0) === 1 && ($r['json']['updated'] ?? 0) === 0 && ($r['json']['site']['id'] ?? '') === $siteId && ($r['json']['commands'] ?? null) === [], 'body ' . $r['body']);
    $r = req('GET', '/api/assets?search=site-switch', null, $adminJar);
    $synced = $r['json']['items'][0] ?? null;
    $syncedId = $synced['id'] ?? '';
    check('synced asset is stored with web fields', is_array($synced) && ($synced['siteId'] ?? '') === $siteId && ($synced['manufacturer'] ?? '') === 'TP-Link' && ($synced['mac'] ?? '') === 'AA:BB:CC:DD:EE:01' && ($synced['status'] ?? '') === 'online' && ($synced['externalId'] ?? '') === 'local:loc-sw-1' && count($synced['openPorts'] ?? []) === 1, 'asset ' . json_encode($synced, JSON_UNESCAPED_SLASHES));
    $r = req('GET', '/api/assets?search=austin-ap', null, $adminJar);
    check('assets on other sites are not touched by site sync', ($r['json']['items'][0]['siteId'] ?? '') === $site2Id && ($r['json']['items'][0]['hostname'] ?? '') === 'austin-ap');
    $r = req('POST', '/api/site-sync', ['agentVersion' => '1.0.0', 'assets' => [['sourceId' => 'loc-sw-1', 'hostname' => 'site-switch', 'ip' => '10.20.30.2', 'type' => 'switch', 'status' => 'offline', 'location' => 'Comms room', 'notes' => '']], 'commandResults' => []], null, ['X-Site-Key' => $siteKey]);
    check('site sync updates an existing asset', $r['status'] === 200 && ($r['json']['created'] ?? -1) === 0 && ($r['json']['updated'] ?? 0) === 1, 'body ' . $r['body']);
    $r = req('GET', '/api/assets/' . $syncedId, null, $adminJar);
    check('site sync keeps the web note when the local note is empty', ($r['json']['asset']['status'] ?? '') === 'offline' && ($r['json']['asset']['notes'] ?? '') === 'Synced from Denver app', 'body ' . substr($r['body'], 0, 400));
    // Manual edits on the web version win over the next sync.
    $r = req('PATCH', '/api/assets/' . $syncedId, ['status' => 'warning'], $adminJar);
    check('manual status edit on a synced asset works', $r['status'] === 200);
    $r = req('POST', '/api/site-sync', ['agentVersion' => '1.0.0', 'assets' => [['sourceId' => 'loc-sw-1', 'hostname' => 'site-switch', 'status' => 'online']], 'commandResults' => []], null, ['X-Site-Key' => $siteKey]);
    check('site sync still updates other fields', $r['status'] === 200 && ($r['json']['updated'] ?? 0) === 1, 'body ' . $r['body']);
    $r = req('GET', '/api/assets/' . $syncedId, null, $adminJar);
    check('site sync keeps a manual status on the web version', ($r['json']['asset']['status'] ?? '') === 'warning' && in_array('status', $r['json']['manualFields'] ?? [], true), 'body ' . substr($r['body'], 0, 400));

    // Queue commands for this site and for the other site.
    $r = req('POST', '/api/site-commands', ['siteId' => $siteId, 'type' => 'bogus', 'payload' => []], $adminJar);
    check('unknown site command type is rejected', $r['status'] === 400);
    $r = req('POST', '/api/site-commands', ['siteId' => $siteId, 'type' => 'ping', 'payload' => ['host' => '8.8.8.8']], $adminJar);
    check('public ping target is rejected', $r['status'] === 400);
    $r = req('POST', '/api/site-commands', ['siteId' => $siteId, 'type' => 'ping', 'payload' => ['host' => '10.20.30.2']], $adminJar);
    $pingCmdId = $r['json']['command']['id'] ?? '';
    check('queue a ping command', $r['status'] === 201 && $pingCmdId !== '' && ($r['json']['command']['status'] ?? '') === 'queued' && ($r['json']['command']['payload']['host'] ?? '') === '10.20.30.2', 'body ' . $r['body']);
    $r = req('POST', '/api/site-commands', ['siteId' => $siteId, 'type' => 'check_status', 'payload' => []], $adminJar);
    $checkCmdId = $r['json']['command']['id'] ?? '';
    check('queue a check status command', $r['status'] === 201 && $checkCmdId !== '');
    $r = req('POST', '/api/site-commands', ['siteId' => $siteId, 'type' => 'update_app', 'payload' => []], $adminJar);
    $updateCmdId = $r['json']['command']['id'] ?? '';
    check('queue an update app command', $r['status'] === 201 && $updateCmdId !== '' && ($r['json']['command']['label'] ?? '') === 'Update app', 'body ' . $r['body']);
    $r = req('DELETE', '/api/site-commands/' . $updateCmdId, null, $adminJar);
    check('cancel a queued update app command', $r['status'] === 200, 'body ' . $r['body']);
    $r = req('POST', '/api/site-commands', ['siteId' => $site2Id, 'type' => 'run_scan', 'payload' => ['target' => '10.20.40.0/24', 'profile' => 'quick']], $adminJar);
    $otherCmdId = $r['json']['command']['id'] ?? '';
    check('queue a scan command for the other site', $r['status'] === 201 && $otherCmdId !== '' && ($r['json']['command']['payload']['target'] ?? '') === '10.20.40.0/24');
    $r = req('GET', '/api/agents', null, $adminJar);
    $itemFor = function (array $items, string $id): ?array {
        foreach ($items as $item) {
            if (($item['siteId'] ?? '') === $id) {
                return $item;
            }
        }
        return null;
    };
    $siteItem = $itemFor($r['json']['items'] ?? [], $siteId);
    $otherItem = $itemFor($r['json']['items'] ?? [], $site2Id);
    check('agents list shows queued command counts per site', $siteItem !== null && ($siteItem['queuedCount'] ?? -1) === 2 && $otherItem !== null && ($otherItem['queuedCount'] ?? -1) === 1);
    $r = req('POST', '/api/site-sync', ['agentVersion' => '1.0.0', 'assets' => [], 'commandResults' => []], null, ['X-Site-Key' => $siteKey]);
    $deliveredIds = array_column($r['json']['commands'] ?? [], 'id');
    check('site sync downloads only queued commands for its own site', $r['status'] === 200 && count($deliveredIds) === 2 && in_array($pingCmdId, $deliveredIds, true) && in_array($checkCmdId, $deliveredIds, true) && !in_array($otherCmdId, $deliveredIds, true), 'body ' . $r['body']);
    $r = req('POST', '/api/site-sync', ['agentVersion' => '1.0.0', 'assets' => [], 'commandResults' => []], null, ['X-Site-Key' => $siteKey]);
    check('delivered commands are not sent twice', $r['status'] === 200 && ($r['json']['commands'] ?? null) === []);
    $r = req('POST', '/api/site-sync/results', ['commandResults' => [['id' => $pingCmdId, 'ok' => true, 'message' => '10.20.30.2 online', 'data' => ['reachable' => true]], ['id' => $checkCmdId, 'ok' => false, 'message' => 'No assets to check']]], null, ['X-Site-Key' => $siteKey]);
    check('site sync results mark commands completed and failed', $r['status'] === 200 && ($r['json']['updated'] ?? 0) === 2, 'body ' . $r['body']);
    $r = req('GET', '/api/agents', null, $adminJar);
    $siteItem = $itemFor($r['json']['items'] ?? [], $siteId);
    $commandsById = [];
    foreach ($siteItem['recentCommands'] ?? [] as $command) {
        $commandsById[$command['id']] ??= $command;
    }
    $queueCmd = null;
    foreach ($r['json']['items'] ?? [] as $item) {
        if (($item['siteId'] ?? '') === $site2Id) {
            $queueCmd = $item['recentCommands'][0] ?? null;
        }
    }
    check('agents list shows command results and sync status', $siteItem !== null && ($siteItem['syncStatus']['ok'] ?? false) === true && ($siteItem['syncStatus']['localSiteName'] ?? '') === 'Denver local' && ($siteItem['syncStatus']['assetCount'] ?? -1) === 0 && ($commandsById[$pingCmdId]['status'] ?? '') === 'completed' && ($commandsById[$pingCmdId]['result'] ?? '') === '10.20.30.2 online' && ($commandsById[$checkCmdId]['status'] ?? '') === 'failed' && ($commandsById[$checkCmdId]['error'] ?? '') === 'No assets to check' && ($queueCmd['id'] ?? '') === $otherCmdId && ($queueCmd['status'] ?? '') === 'queued', 'body ' . substr($r['body'], 0, 600));
    $r = req('POST', '/api/site-sync/results', ['commandResults' => [['id' => $otherCmdId, 'ok' => true, 'message' => 'stolen']]], null, ['X-Site-Key' => $siteKey]);
    check('results for another site command are ignored', $r['status'] === 200 && ($r['json']['updated'] ?? -1) === 0);
    $r = req('DELETE', '/api/site-commands/' . $otherCmdId, null, $siteAdminJar);
    check('Site Admin cannot cancel a command for an unassigned site', $r['status'] === 403);
    $r = req('DELETE', '/api/site-commands/' . $otherCmdId, null, $adminJar);
    check('cancel a queued command', $r['status'] === 200);
    $r = req('DELETE', '/api/site-commands/' . $pingCmdId, null, $adminJar);
    check('delivered command cannot be cancelled', $r['status'] === 404);
    $r = req('DELETE', '/api/sites/' . $siteId . '/agent-key', null, $adminJar);
    check('revoke site key', $r['status'] === 200);
    $r = req('POST', '/api/site-sync', ['agentVersion' => '1.0.0', 'assets' => [], 'commandResults' => []], null, ['X-Site-Key' => $siteKey]);
    check('revoked site key is rejected', $r['status'] === 401);

    echo "\nWebsite monitors\n";
    $r = req('POST', '/api/monitors', ['name' => 'Mock OK', 'url' => "$mockUrl/ok", 'frequencyMinutes' => 5], $adminJar);
    check('create website monitor', $r['status'] === 201 && ($r['json']['monitor']['status'] ?? '') === 'pending');
    $monitorId = $r['json']['monitor']['id'] ?? '';
    $r = req('POST', '/api/monitors/' . $monitorId . '/check', [], $adminJar);
    check('monitor check marks the site up', $r['status'] === 200 && ($r['json']['monitor']['status'] ?? '') === 'up' && ($r['json']['monitor']['lastHttpStatus'] ?? 0) === 200 && ($r['json']['monitor']['uptime24h'] ?? 0) === 100);
    $r = req('POST', '/api/monitors', ['name' => 'Mock Down', 'url' => "$mockUrl/down"], $adminJar);
    $downId = $r['json']['monitor']['id'] ?? '';
    $r = req('POST', '/api/monitors/' . $downId . '/check', [], $adminJar);
    check('down check creates a down alert', $r['status'] === 200 && ($r['json']['monitor']['status'] ?? '') === 'down' && ($r['json']['alert']['kind'] ?? '') === 'down');
    $r = req('GET', '/api/monitors/alerts', null, $adminJar);
    check('alerts endpoint lists alerts and down monitors', $r['status'] === 200 && count($r['json']['alerts'] ?? []) === 1 && count($r['json']['down'] ?? []) === 1 && is_array($r['json']['certificates'] ?? null));
    $r = req('PATCH', '/api/monitors/' . $downId, ['enabled' => false], $adminJar);
    check('pause website monitor', $r['status'] === 200 && ($r['json']['monitor']['enabled'] ?? true) === false);
    $r = req('GET', '/api/monitors', null, $adminJar);
    check('monitor list includes recent checks', $r['status'] === 200 && count($r['json']['items'] ?? []) === 2 && count($r['json']['items'][0]['recentChecks'] ?? []) >= 1);
    $r = req('DELETE', '/api/monitors/' . $downId, null, $adminJar);
    check('delete website monitor', $r['status'] === 200);

    echo "\nNetwork tools\n";
    require_once __DIR__ . '/traceroute-checks.php';
    smoke_test_traceroute_checks($mockUrl);
    $r = req('POST', '/api/tools/dns', ['host' => 'localhost'], $adminJar);
    check('DNS lookup returns addresses', $r['status'] === 200 && ($r['json']['ok'] ?? false) === true && count($r['json']['addresses'] ?? []) >= 1);
    $r = req('POST', '/api/tools/port', ['host' => '127.0.0.1', 'port' => $mockPort], $adminJar);
    check('port check finds the open mock port', $r['status'] === 200 && ($r['json']['ok'] ?? false) === true && ($r['json']['open'] ?? false) === true);
    $r = req('POST', '/api/tools/port', ['host' => '127.0.0.1', 'port' => 1], $adminJar);
    check('port check reports a closed port cleanly', $r['status'] === 200 && ($r['json']['open'] ?? true) === false && isset($r['json']['error']));
    $r = req('POST', '/api/tools/url', ['url' => "$mockUrl/ok"], $adminJar);
    check('URL check marks 200 as up', $r['status'] === 200 && ($r['json']['up'] ?? false) === true && ($r['json']['status'] ?? 0) === 200);
    $r = req('POST', '/api/tools/url', ['url' => "$mockUrl/down"], $adminJar);
    check('URL check marks 503 as down', $r['status'] === 200 && ($r['json']['up'] ?? true) === false && ($r['json']['status'] ?? 0) === 503);
    $r = req('POST', '/api/tools/whois', ['query' => 'example.com'], $adminJar);
    check('WHOIS lookup parses the RDAP mock', $r['status'] === 200 && ($r['json']['ok'] ?? false) === true && ($r['json']['name'] ?? '') === 'EXAMPLE.COM' && ($r['json']['registrar'] ?? '') !== '' && count($r['json']['nameservers'] ?? []) === 2, 'body ' . substr($r['body'], 0, 300));
    $r = req('POST', '/api/tools/ping', ['host' => '127.0.0.1'], $adminJar);
    check('ping tool replies with the shared shape', $r['status'] === 200 && ($r['json']['host'] ?? '') === '127.0.0.1' && array_key_exists('ok', $r['json']) && array_key_exists('received', $r['json']));
    $r = req('POST', '/api/tools/traceroute', ['host' => '127.0.0.1'], $adminJar);
    check('traceroute tool replies with the shared shape', $r['status'] === 200 && ($r['json']['host'] ?? '') === '127.0.0.1' && is_array($r['json']['hops'] ?? null));
    $r = req('GET', '/api/tools/ssh-credentials', null, $adminJar);
    check('SSH credential list is empty on the PHP site', $r['status'] === 200 && ($r['json']['items'] ?? null) === []);
    $r = req('POST', '/api/tools/ssh-terminal', ['host' => '127.0.0.1'], $adminJar);
    check('SSH terminal explains it is not available', $r['status'] === 501);

    echo "\nRemaining limits and cleanup\n";
    $r = req('POST', '/api/assets/' . $assetId . '/ssh-terminal', [], $adminJar);
    check('asset SSH terminal returns 501 JSON', $r['status'] === 501 && str_contains($r['json']['error'] ?? '', 'not available'));
    $r = req('POST', '/api/assets/' . $assetId . '/power', ['action' => 'restart'], $adminJar);
    check('asset power action returns 501 JSON', $r['status'] === 501);
    $r = req('POST', '/api/assets/' . $assetId . '/check-status', [], $adminJar);
    check('asset check-status points to the site app and remote commands', $r['status'] === 200 && ($r['json']['checked'] ?? true) === false && ($r['json']['asset']['id'] ?? '') === $assetId && str_contains($r['json']['error'] ?? '', 'Windows portable app') && str_contains($r['json']['error'] ?? '', 'Remote sites'));
    $r = req('GET', '/api/assets/' . $assetId . '/device-image', null, $adminJar);
    check('device image returns the matching product photo', $r['status'] === 200 && ($r['json']['image']['url'] ?? '') === 'https://images.example.com/dell-poweredge-r650.jpg' && str_contains($r['json']['image']['title'] ?? '', 'PowerEdge R650') && ($r['json']['image']['license'] ?? '') === 'cc-by-sa' && ($r['json']['image']['author'] ?? '') === 'Test User' && ($r['json']['image']['sourceUrl'] ?? '') === 'https://commons.example.com/wiki/Dell_PowerEdge_R650', 'body ' . $r['body']);
    $r = req('GET', '/api/assets/' . $assetId . '/device-image', null, $adminJar);
    check('device image is served from cache on the next call', ($r['json']['image']['url'] ?? '') === 'https://images.example.com/dell-poweredge-r650.jpg');
    $r = req('POST', '/api/assets', ['hostname' => 'img-none-01', 'type' => 'server', 'manufacturer' => 'Dell'], $adminJar);
    $noModelId = $r['json']['asset']['id'] ?? '';
    $r = req('GET', '/api/assets/' . $noModelId . '/device-image', null, $adminJar);
    check('device image returns null without a model', $r['status'] === 200 && array_key_exists('image', $r['json'] ?? []) && $r['json']['image'] === null);
    $r = req('POST', '/api/assets', ['hostname' => 'img-miss-01', 'type' => 'server', 'manufacturer' => 'Acme', 'model' => 'NoSuchModel 9999'], $adminJar);
    $missId = $r['json']['asset']['id'] ?? '';
    $r = req('GET', '/api/assets/' . $missId . '/device-image', null, $adminJar);
    check('device image rejects unrelated search results', $r['status'] === 200 && array_key_exists('image', $r['json'] ?? []) && $r['json']['image'] === null, 'body ' . $r['body']);
    req('DELETE', '/api/assets/' . $noModelId, null, $adminJar);
    req('DELETE', '/api/assets/' . $missId, null, $adminJar);
    $r = req('GET', '/api/shared-contacts/contacts', null, $adminJar);
    check('Shared Contacts explains it is not available', $r['status'] === 503);
    $r = req('PATCH', '/api/assets/' . $assetId, ['notes' => 'Updated notes'], $adminJar);
    check('edit notes works', $r['status'] === 200 && ($r['json']['asset']['notes'] ?? '') === 'Updated notes');
    $r = req('DELETE', '/api/assets/' . $assetId, null, $adminJar);
    check('delete asset', $r['status'] === 200 && ($r['json']['ok'] ?? false) === true);
    $r = req('GET', '/api/assets/' . $assetId, null, $adminJar);
    check('deleted asset returns 404', $r['status'] === 404);
    $r = req('DELETE', '/api/sites/' . $siteId, null, $adminJar);
    check('site with assets cannot be deleted', $r['status'] === 409 && str_contains($r['json']['error'] ?? '', 'Move those assets'));
} catch (Throwable $e) {
    $failures[] = 'Exception: ' . $e->getMessage();
    echo '  FAIL  Exception: ' . $e->getMessage() . "\n";
} finally {
    stop_server($siteProc);
    stop_server($mockProc);
    @unlink($stateFile);
    @unlink($adminJar);
    @unlink($viewerJar);
}

echo "\nResult: $passes passed, " . count($failures) . " failed.\n";
if ($failures) {
    echo "Failures:\n";
    foreach ($failures as $failure) {
        echo "  - $failure\n";
    }
    echo "Logs: $logDir/sightline-smoke-site.log, $logDir/sightline-smoke-mock.log\n";
    exit(1);
}
echo "Smoke test passed.\n";
