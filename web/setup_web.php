<?php
// Helpers for the browser-based database setup and upgrade page (public/setup.php).
// The command line script scripts/setup.php does the same work for shell access.

declare(strict_types=1);

/** Connect to the database. Create it first when it does not exist and the user may do so. */
function web_setup_connect(string $host, string $port, string $name, string $user, string $password): PDO
{
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];
    $hostPort = "host=$host;port=$port;charset=utf8mb4";
    try {
        return new PDO("mysql:$hostPort;dbname=$name", $user, $password, $options);
    } catch (PDOException $directError) {
        // The database may not exist yet. On shared hosting the database user often cannot
        // create databases, so try a direct connection first and report the clear error.
        try {
            $server = new PDO("mysql:$hostPort", $user, $password, $options);
            $server->exec("CREATE DATABASE IF NOT EXISTS `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $server->exec("USE `$name`");
            return $server;
        } catch (PDOException $createError) {
            throw new PDOException(
                'Cannot open database `' . $name . '`. Check that the database exists and that the user can use it. '
                . 'Direct error: ' . $directError->getMessage() . ' Create error: ' . $createError->getMessage(),
                (int) $directError->getCode()
            );
        }
    }
}

/** List the tables that web/schema.sql creates. */
function web_setup_expected_tables(string $schemaFile): array
{
    $sql = (string) file_get_contents($schemaFile);
    if (preg_match_all('/CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\s+`?([A-Za-z0-9_]+)`?/i', $sql, $matches) === false) {
        return [];
    }
    return array_values(array_unique($matches[1]));
}

/** Return the expected table names that are missing from the database. */
function web_setup_missing_tables(PDO $pdo, array $expected): array
{
    $existing = [];
    foreach ($pdo->query('SHOW TABLES') as $row) {
        $existing[] = (string) array_values($row)[0];
    }
    return array_values(array_diff($expected, $existing));
}

/** Apply web/schema.sql. All statements use IF NOT EXISTS, so existing data stays in place. */
function web_setup_apply_schema(PDO $pdo, string $schemaFile): int
{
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
    web_setup_drop_legacy_columns($pdo);
    return $count;
}

/** Remove Demo lab data from older versions, then drop the legacy is_demo columns. */
function web_setup_drop_legacy_columns(PDO $pdo): int
{
    $stmt = $pdo->prepare("SELECT TABLE_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'is_demo'");
    $stmt->execute();
    $tables = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $table) {
        if (preg_match('/^[A-Za-z0-9_]+$/', (string) $table) === 1) {
            $tables[] = (string) $table;
        }
    }
    // Delete old Demo lab rows while the is_demo column still exists.
    foreach ($tables as $table) {
        $pdo->exec("DELETE FROM `$table` WHERE is_demo = 1");
    }
    // Remove old Demo lab records by marker too, for databases that dropped the columns earlier.
    $pdo->exec("DELETE FROM findings WHERE title LIKE 'Demo:%'");
    $pdo->exec("DELETE FROM scans WHERE mode = 'demo'");
    $pdo->exec("DELETE FROM activity WHERE title LIKE 'Demo scan%'");
    $dropped = 0;
    foreach ($tables as $table) {
        $pdo->exec("ALTER TABLE `$table` DROP COLUMN `is_demo`");
        $dropped++;
    }
    return $dropped;
}

/** Add the built-in roles, device types and categories when they are missing. */
function web_setup_seed_defaults(PDO $pdo): void
{
    $now = gmdate('Y-m-d\TH:i:s') . '.000Z';
    $allPermissions = ['inventory.view', 'inventory.manage', 'findings.manage', 'discovery.view', 'discovery.run', 'integrations.view', 'integrations.manage', 'users.manage', 'sites.manage'];
    $roles = [
        ['role_admin', 'Super Admin', 'Full access to the web version and all remote sites, including inventory, discovery, integrations and access control.', $allPermissions],
        ['role_site_admin', 'Site Admin', 'Can fully manage the remote sites assigned to this user.', ['sites.manage']],
        ['role_technician', 'Technician', 'Can discover devices, edit inventory and resolve findings. Cannot manage users or saved credentials.', ['inventory.view', 'inventory.manage', 'findings.manage', 'discovery.view', 'discovery.run', 'integrations.view']],
        ['role_viewer', 'Viewer', 'Read-only access to the overview, assets, findings and reports.', ['inventory.view']],
    ];
    $roleStmt = $pdo->prepare('INSERT IGNORE INTO roles (id, name, description, permissions, is_builtin, created_at, updated_at) VALUES (?, ?, ?, ?, 1, ?, ?)');
    foreach ($roles as [$id, $roleName, $description, $permissions]) {
        $roleStmt->execute([$id, $roleName, $description, json_encode($permissions), $now, $now]);
    }
    $legacyAdmin = $pdo->query("SELECT name, description, permissions FROM roles WHERE id = 'role_admin'")->fetch(PDO::FETCH_ASSOC);
    if ($legacyAdmin && $legacyAdmin['name'] === 'Administrator') {
        $permissions = json_decode((string) $legacyAdmin['permissions'], true);
        if (!is_array($permissions)) {
            $permissions = $allPermissions;
        }
        if (!in_array('sites.manage', $permissions, true)) {
            $permissions[] = 'sites.manage';
        }
        $description = $legacyAdmin['description'] === 'Full access to inventory, discovery, integrations and access control.'
            ? $roles[0][2]
            : (string) $legacyAdmin['description'];
        $migrateAdmin = $pdo->prepare('UPDATE roles SET name = ?, description = ?, permissions = ?, updated_at = ? WHERE id = ?');
        $migrateAdmin->execute(['Super Admin', $description, json_encode(array_values($permissions)), $now, 'role_admin']);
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
}

/** Build the text of config/config.php. */
function web_setup_config_php(array $config): string
{
    $config = [
        'db_host' => (string) ($config['db_host'] ?? '127.0.0.1'),
        'db_port' => (string) ($config['db_port'] ?? '3306'),
        'db_name' => (string) ($config['db_name'] ?? 'sightline'),
        'db_user' => (string) ($config['db_user'] ?? 'root'),
        'db_password' => (string) ($config['db_password'] ?? ''),
        'app_key' => (string) ($config['app_key'] ?? ''),
        'base_url' => (string) ($config['base_url'] ?? ''),
    ];
    return "<?php\n// Sightline web configuration. Created by the setup page. Keep this file private.\nreturn " . var_export($config, true) . ";\n";
}

/** Write config/config.php. Returns true on success. */
function web_setup_write_config(string $file, string $php): bool
{
    $dir = dirname($file);
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        return false;
    }
    if (@file_put_contents($file, $php, LOCK_EX) === false) {
        return false;
    }
    @chmod($file, 0600);
    return true;
}
