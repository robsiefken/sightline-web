#!/usr/bin/env php
<?php
// Sightline web database setup script.
// Creates the MySQL database, applies the schema, seeds the built-in roles,
// device types and categories, and writes config/config.php.
//
// Run:  php scripts/setup.php [--host 127.0.0.1] [--port 3306] [--name sightline]
//                            [--user root] [--password ''] [--app-key <64 hex>]
//                            [--base-url https://sightline.example.com] [--force] [--seed-demo]
// Environment variables SIGHTLINE_DB_HOST, SIGHTLINE_DB_PORT, SIGHTLINE_DB_NAME,
// SIGHTLINE_DB_USER, SIGHTLINE_DB_PASSWORD, SIGHTLINE_APP_KEY and SIGHTLINE_BASE_URL
// are used as defaults when the matching option is not given.

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "Run this script from the command line: php scripts/setup.php\n";
    exit(1);
}

$root = dirname(__DIR__);
$configFile = $root . '/config/config.php';
$existing = is_file($configFile) ? require $configFile : [];
if (!is_array($existing)) {
    $existing = [];
}

$options = getopt('', ['host:', 'port:', 'name:', 'user:', 'password:', 'app-key:', 'base-url:', 'force', 'seed-demo', 'help']);
if ($options === false) {
    $options = [];
}
if (isset($options['help'])) {
    echo "Sightline web setup\n\n";
    echo "Usage: php scripts/setup.php [options]\n\n";
    echo "  --host <host>        MySQL host (default 127.0.0.1, or SIGHTLINE_DB_HOST)\n";
    echo "  --port <port>        MySQL port (default 3306, or SIGHTLINE_DB_PORT)\n";
    echo "  --name <database>    Database name (default sightline, or SIGHTLINE_DB_NAME)\n";
    echo "  --user <user>        MySQL user (default root, or SIGHTLINE_DB_USER)\n";
    echo "  --password <pass>    MySQL password (default empty, or SIGHTLINE_DB_PASSWORD)\n";
    echo "  --app-key <hex>      64 hex characters (default generated, or SIGHTLINE_APP_KEY)\n";
    echo "  --base-url <url>     Public site URL, used in docs and links (optional)\n";
    echo "  --force              Overwrite an existing config/config.php\n";
    echo "  --seed-demo          Add two sample demo assets after setup\n";
    echo "  --help               Show this help\n\n";
    echo "Steps after setup:\n";
    echo "  1. Start the site: php -S 0.0.0.0:8080 -t public public/router.php\n";
    echo "     or point Apache/Nginx at the public folder (see README.md).\n";
    echo "  2. Open the site in a browser and create the first administrator account.\n";
    exit(0);
}

$pick = function (string $option, string $env, string $configKey, string $default = '') use ($options, $existing): string {
    if (isset($options[$option])) {
        return is_string($options[$option]) ? $options[$option] : '';
    }
    $envValue = getenv($env);
    if ($envValue !== false) {
        return $envValue;
    }
    if (isset($existing[$configKey]) && is_string($existing[$configKey]) && $existing[$configKey] !== '') {
        return $existing[$configKey];
    }
    return $default;
};

$host = $pick('host', 'SIGHTLINE_DB_HOST', 'db_host', '127.0.0.1');
$port = $pick('port', 'SIGHTLINE_DB_PORT', 'db_port', '3306');
$name = $pick('name', 'SIGHTLINE_DB_NAME', 'db_name', 'sightline');
$user = $pick('user', 'SIGHTLINE_DB_USER', 'db_user', 'root');
$password = $pick('password', 'SIGHTLINE_DB_PASSWORD', 'db_password', '');
$baseUrl = $pick('base-url', 'SIGHTLINE_BASE_URL', 'base_url', '');
$appKey = $pick('app-key', 'SIGHTLINE_APP_KEY', 'app_key', '');

function setup_fail(string $message, int $code = 1): void
{
    fwrite(STDERR, "FAIL: $message\n");
    exit($code);
}

if (!preg_match('/^[A-Za-z0-9_$-]{1,64}$/', $name)) {
    setup_fail('Database name may contain only letters, numbers, _, $ and - (up to 64 characters).');
}
if (!preg_match('/^\d+$/', (string) $port) || (int) $port < 1 || (int) $port > 65535) {
    setup_fail('Database port must be a whole number from 1 to 65535.');
}
if ($appKey !== '' && preg_match('/^[0-9a-f]{64}$/i', $appKey) !== 1) {
    setup_fail('The app key must be 64 hex characters (for example the output of: php -r "echo bin2hex(random_bytes(32));").');
}
if ($appKey === '') {
    $appKey = bin2hex(random_bytes(32));
}

echo "Sightline web setup\n";
echo "===================\n";

// Step 1: connect to the MySQL server.
echo "[1/5] Connecting to MySQL at $host:$port as $user ... ";
try {
    $pdo = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
} catch (PDOException $e) {
    echo "FAIL\n";
    setup_fail('Cannot connect to MySQL: ' . $e->getMessage() . "\nCheck the host, port, user and password, and that the MySQL server is running.");
}
echo "OK\n";

// Step 2: create the database and apply the schema.
echo "[2/5] Creating database `$name` and tables ... ";
try {
    $pdo->exec("CREATE DATABASE IF NOT EXISTS `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo->exec("USE `$name`");
    $schemaFile = $root . '/web/schema.sql';
    if (!is_file($schemaFile)) {
        setup_fail("Schema file not found: $schemaFile");
    }
    $sql = (string) file_get_contents($schemaFile);
    $lines = [];
    foreach (preg_split('/\r?\n/', $sql) ?: [] as $line) {
        if (preg_match('/^\s*--/', $line) === 1) {
            continue;
        }
        $lines[] = $line;
    }
    $statements = preg_split('/;\s*(?:\r?\n|$)/', implode("\n", $lines)) ?: [];
    $count = 0;
    foreach ($statements as $statement) {
        $statement = trim($statement);
        if ($statement === '') {
            continue;
        }
        $pdo->exec($statement);
        $count++;
    }
    echo "OK ($count statements)\n";
} catch (PDOException $e) {
    echo "FAIL\n";
    setup_fail('Database setup failed: ' . $e->getMessage());
}

// Step 3: seed built-in roles (same defaults as core/model/auth.ts).
echo "[3/5] Seeding roles, device types and categories ... ";
try {
    $now = gmdate('Y-m-d\TH:i:s') . '.000Z';
    $allPermissions = ['inventory.view', 'inventory.manage', 'findings.manage', 'discovery.view', 'discovery.run', 'integrations.view', 'integrations.manage', 'users.manage'];
    $roles = [
        ['role_admin', 'Administrator', 'Full access to inventory, discovery, integrations and access control.', $allPermissions],
        ['role_technician', 'Technician', 'Can discover devices, edit inventory and resolve findings. Cannot manage users or saved credentials.', ['inventory.view', 'inventory.manage', 'findings.manage', 'discovery.view', 'discovery.run', 'integrations.view']],
        ['role_viewer', 'Viewer', 'Read-only access to the overview, assets, findings and reports.', ['inventory.view']],
    ];
    $roleStmt = $pdo->prepare('INSERT IGNORE INTO roles (id, name, description, permissions, is_builtin, created_at, updated_at) VALUES (?, ?, ?, ?, 1, ?, ?)');
    foreach ($roles as [$id, $roleName, $description, $permissions]) {
        $roleStmt->execute([$id, $roleName, $description, json_encode($permissions), $now, $now]);
    }
    $deviceTypes = [
        'server' => 'Server', 'laptop' => 'Laptop', 'workstation' => 'Workstation', 'switch' => 'Switch',
        'router' => 'Router / firewall', 'printer' => 'Printer', 'iot' => 'IoT device', 'storage' => 'Storage',
        'access_point' => 'Access point', 'unknown' => 'Unclassified',
    ];
    $dtStmt = $pdo->prepare('INSERT IGNORE INTO device_types (id, `key`, label, built_in, sort_order, created_at, updated_at) VALUES (?, ?, ?, 1, ?, ?, ?)');
    $sort = 1;
    foreach ($deviceTypes as $key => $label) {
        $dtStmt->execute(['dtype_' . $key, $key, $label, $sort++, $now, $now]);
    }
    $categories = [
        ['computers', 'Computers'], ['network', 'Network equipment'], ['printers', 'Printers'],
        ['iot', 'IoT and sensors'], ['storage', 'Storage'], ['unclassified', 'Unclassified'],
    ];
    $catStmt = $pdo->prepare('INSERT IGNORE INTO categories (id, name, built_in, sort_order, created_at, updated_at) VALUES (?, ?, 1, ?, ?, ?)');
    $sort = 1;
    foreach ($categories as [$id, $catName]) {
        $catStmt->execute([$id, $catName, $sort++, $now, $now]);
    }
    echo "OK (3 roles, 10 device types, 6 categories)\n";
} catch (PDOException $e) {
    echo "FAIL\n";
    setup_fail('Seeding failed: ' . $e->getMessage());
}

// Step 4: write config/config.php.
echo "[4/5] Writing config/config.php ... ";
if (is_file($configFile) && !isset($options['force']) && !isset($options['host']) && !isset($options['name'])) {
    echo "kept existing file (use --force to rewrite)\n";
} else {
    $configDir = dirname($configFile);
    if (!is_dir($configDir) && !mkdir($configDir, 0700, true) && !is_dir($configDir)) {
        echo "FAIL\n";
        setup_fail("Cannot create the config folder: $configDir");
    }
    $config = [
        'db_host' => $host,
        'db_port' => (string) $port,
        'db_name' => $name,
        'db_user' => $user,
        'db_password' => $password,
        'app_key' => $appKey,
        'base_url' => $baseUrl,
    ];
    $php = "<?php\n// Sightline web configuration. Created by scripts/setup.php. Keep this file private.\nreturn " . var_export($config, true) . ";\n";
    try {
        if (file_put_contents($configFile, $php, LOCK_EX) === false) {
            throw new RuntimeException('Could not write config/config.php.');
        }
        @chmod($configFile, 0600);
    } catch (Throwable $e) {
        echo "FAIL\n";
        setup_fail($e->getMessage());
    }
    echo "OK\n";
}

// Step 5: optional demo data.
if (isset($options['seed-demo'])) {
    echo "[5/5] Adding sample demo assets ... ";
    try {
        $pdo->exec("USE `$name`");
        $now = gmdate('Y-m-d\TH:i:s') . '.000Z';
        $existingDemo = (int) $pdo->query("SELECT COUNT(*) FROM assets WHERE is_demo = 1")->fetchColumn();
        if ($existingDemo > 0) {
            echo "skipped (demo assets already exist)\n";
        } else {
            $cols = 'id, hostname, ip, type, category_id, manufacturer, model, status, criticality, ip_configurations, installed_apps, memory_modules, shares, printers, lldp_links, open_ports, sources, tags, notes, manual_fields, pending_changes, first_seen, last_seen, is_demo, created_at, updated_at';
            $placeholders = implode(', ', array_fill(0, 26, '?'));
            $stmt = $pdo->prepare("INSERT INTO assets ($cols) VALUES ($placeholders)");
            $demo = [
                ['demo_sw_' . bin2hex(random_bytes(3)), 'DEMO-SW-01', '192.168.50.20', 'switch', 'network', 'TP-Link', 'TL-SG3428', 'online', 'high', '["snmp"]', 'Demo lab sample switch.'],
                ['demo_pc_' . bin2hex(random_bytes(3)), 'DEMO-PC-01', '192.168.50.21', 'workstation', 'computers', 'Dell', 'OptiPlex 7010', 'online', 'medium', '["network"]', 'Demo lab sample workstation.'],
            ];
            foreach ($demo as [$id, $hostname, $ip, $type, $category, $manufacturer, $model, $status, $criticality, $sources, $notes]) {
                $stmt->execute([
                    $id, $hostname, $ip, $type, $category, $manufacturer, $model, $status, $criticality,
                    '[]', '[]', '[]', '[]', '[]', '[]', '[]', $sources, '[]', $notes, '[]', '{}', $now, $now, 1, $now, $now,
                ]);
            }
            echo "OK (2 demo assets)\n";
        }
    } catch (Throwable $e) {
        echo "FAIL\n";
        setup_fail('Demo data failed: ' . $e->getMessage());
    }
} else {
    echo "[5/5] Sample data ... skipped (pass --seed-demo to add sample assets)\n";
}

echo "\nSetup complete.\n";
echo "Database: $name on $host:$port\n";
echo "Config:   config/config.php (keep it private; do not commit it)\n\n";
echo "Next steps:\n";
echo "  1. Start the site for a quick test:\n";
echo "       php -S 0.0.0.0:8080 -t public public/router.php\n";
echo "     For Apache, point DocumentRoot at the public folder (public/.htaccess rewrites to index.php).\n";
echo "     For Nginx, set root to public and try_files \$uri \$uri/ /index.php?\$query_string;\n";
echo "  2. Open the site in a browser and create the first administrator account.\n";
echo "  3. Add a site, then create a site key in Settings -> Remote sites. In the Node app or\n";
echo "     portable app at the site, open Settings -> Web sync and enter the site URL, site key\n";
echo "     and local site. Sync frequency is optional.\n";
echo "  4. Optional cron: php scripts/cron.php  (website checks, weekly update check, schedules).\n";
