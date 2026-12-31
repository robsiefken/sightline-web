<?php
// Sites, people, departments, manufacturers, device types, categories and /api/meta.

declare(strict_types=1);

function profile_labels(): array
{
    return [
        'quick' => 'Quick sweep', 'deep' => 'Deep inventory', 'windows-wmi' => 'Windows fleet',
        'network-snmp' => 'Network gear', 'linux-ssh' => 'Linux servers', 'lldp' => 'LLDP topology', 'custom' => 'Custom',
    ];
}

function default_protocols(): array
{
    return [
        'quick' => ['snmp'], 'deep' => ['snmp', 'wmi', 'ssh'], 'windows-wmi' => ['wmi'],
        'network-snmp' => ['snmp', 'ssh'], 'linux-ssh' => ['snmp', 'ssh'], 'lldp' => ['snmp', 'lldp'], 'custom' => ['snmp'],
    ];
}

function handle_meta(): void
{
    require_auth();
    $profiles = [];
    foreach (profile_labels() as $key => $label) {
        $profiles[] = ['key' => $key, 'label' => $label, 'protocols' => default_protocols()[$key] ?? []];
    }
    json_out(['typeLabels' => type_labels(), 'profiles' => $profiles]);
}

// ── Generic directory tables: sites, people, departments, manufacturers ─────

function directory_def(string $kind): array
{
    return match ($kind) {
        'site' => ['table' => 'sites', 'key' => 'site', 'singular' => 'Site', 'max' => 80, 'asset_column' => 'site_id', 'count_field' => 'id', 'label' => 'Site name'],
        'person' => ['table' => 'people', 'key' => 'person', 'singular' => 'Person', 'max' => 120, 'asset_column' => 'owner', 'count_field' => 'name', 'label' => 'Person name'],
        'department' => ['table' => 'departments', 'key' => 'department', 'singular' => 'Department', 'max' => 120, 'asset_column' => 'department', 'count_field' => 'name', 'label' => 'Department name'],
        'manufacturer' => ['table' => 'manufacturers', 'key' => 'manufacturer', 'singular' => 'Manufacturer', 'max' => 200, 'asset_column' => 'manufacturer', 'count_field' => 'name', 'label' => 'Manufacturer name'],
    };
}

function directory_select(string $kind): string
{
    $def = directory_def($kind);
    $t = $def['table'];
    $condition = $def['count_field'] === 'id' ? "a.site_id = $t.id" : "a.{$def['asset_column']} = $t.name";
    return "SELECT $t.*, (SELECT COUNT(*) FROM assets a WHERE $condition) AS asset_count FROM $t";
}

function directory_from_row(string $kind, array $row): array
{
    return [
        'id' => $row['id'],
        'name' => $row['name'],
        'assetCount' => (int) $row['asset_count'],
        'createdAt' => $row['created_at'],
        'updatedAt' => $row['updated_at'],
    ];
}

function directory_list(string $kind): void
{
    require_any_permission(['inventory.view', 'users.manage']);
    $def = directory_def($kind);
    $rows = db_all(directory_select($kind) . ' ORDER BY ' . $def['table'] . '.name ASC');
    json_out(['items' => array_map(fn (array $r): array => directory_from_row($kind, $r), $rows)]);
}

function directory_validate_name(string $kind, $value, ?string $excludeId = null): string
{
    $def = directory_def($kind);
    $table = $def['table'];
    $name = str_field($value, $def['max']);
    $name = trim(preg_replace('/\s+/', ' ', $name) ?? '');
    if ($name === '') {
        throw new HttpError(400, $def['singular'] . ' name is required.');
    }
    $row = $excludeId
        ? db_one("SELECT id FROM $table WHERE name = ? AND id != ?", [$name, $excludeId])
        : db_one("SELECT id FROM $table WHERE name = ?", [$name]);
    if ($row) {
        throw new HttpError(400, 'A ' . strtolower($def['singular']) . ' with this name already exists.');
    }
    return $name;
}

function directory_create(string $kind): void
{
    require_permission('users.manage');
    $def = directory_def($kind);
    $name = directory_validate_name($kind, read_json_body()['name'] ?? null);
    $id = new_id($kind === 'person' ? 'per' : substr($kind, 0, 3));
    $now = now_iso();
    q('INSERT INTO ' . $def['table'] . ' (id, name, created_at, updated_at) VALUES (?, ?, ?, ?)', [$id, $name, $now, $now]);
    add_activity('system', $def['singular'] . ' created', $name);
    $row = db_one(directory_select($kind) . ' WHERE ' . $def['table'] . '.id = ?', [$id]);
    json_out([$def['key'] => directory_from_row($kind, $row)], 201);
}

function directory_update(string $kind, string $id): void
{
    require_permission('users.manage');
    $def = directory_def($kind);
    $existing = db_one('SELECT * FROM ' . $def['table'] . ' WHERE id = ?', [$id]);
    if (!$existing) {
        throw new HttpError(404, $def['singular'] . ' not found.');
    }
    $body = read_json_body();
    $name = array_key_exists('name', $body) ? directory_validate_name($kind, $body['name'], $id) : $existing['name'];
    q('UPDATE ' . $def['table'] . ' SET name = ?, updated_at = ? WHERE id = ?', [$name, now_iso(), $id]);
    add_activity('system', $def['singular'] . ' updated', $existing['name'] === $name ? $name : "{$existing['name']} → {$name}");
    $row = db_one(directory_select($kind) . ' WHERE ' . $def['table'] . '.id = ?', [$id]);
    json_out([$def['key'] => directory_from_row($kind, $row)]);
}

function directory_delete(string $kind, string $id): void
{
    require_permission('users.manage');
    $def = directory_def($kind);
    $existing = db_one(directory_select($kind) . ' WHERE ' . $def['table'] . '.id = ?', [$id]);
    if (!$existing) {
        throw new HttpError(404, $def['singular'] . ' not found.');
    }
    $count = (int) ($existing['asset_count'] ?? 0);
    if ($kind === 'site' && $count > 0) {
        throw new HttpError(409, "This site is assigned to $count asset" . ($count === 1 ? '' : 's') . '. Move those assets before deleting it.');
    }
    q('DELETE FROM ' . $def['table'] . ' WHERE id = ?', [$id]);
    add_activity('system', $def['singular'] . ' deleted', $existing['name']);
    json_out(['ok' => true]);
}

// ── Device types ────────────────────────────────────────────────────────────

function device_type_from_row(array $row): array
{
    return [
        'id' => $row['id'],
        'key' => $row['key'],
        'label' => $row['label'],
        'builtIn' => (bool) $row['built_in'],
        'assetCount' => (int) $row['asset_count'],
        'createdAt' => $row['created_at'],
        'updatedAt' => $row['updated_at'],
    ];
}

function device_type_select(): string
{
    return 'SELECT dt.*, (SELECT COUNT(*) FROM assets a WHERE a.type = dt.`key`) AS asset_count FROM device_types dt';
}

function device_type_validate_label($value, ?string $excludeId = null): string
{
    $label = trim(preg_replace('/\s+/', ' ', str_field($value, 60)) ?? '');
    if ($label === '') {
        throw new HttpError(400, 'Device type name is required.');
    }
    $row = $excludeId
        ? db_one('SELECT id FROM device_types WHERE label = ? AND id != ?', [$label, $excludeId])
        : db_one('SELECT id FROM device_types WHERE label = ?', [$label]);
    if ($row) {
        throw new HttpError(400, 'A device type with this name already exists.');
    }
    return $label;
}

function handle_device_types_list(): void
{
    require_any_permission(['inventory.view', 'users.manage']);
    $rows = db_all(device_type_select() . ' ORDER BY dt.sort_order ASC, dt.label ASC');
    json_out(['items' => array_map('device_type_from_row', $rows)]);
}

function handle_device_type_create(): void
{
    require_permission('users.manage');
    $body = read_json_body();
    $label = device_type_validate_label($body['label'] ?? $body['name'] ?? null);
    $id = new_id('dtype');
    $key = 'custom_' . bin2hex(random_bytes(3));
    $now = now_iso();
    $sort = (int) (db_one('SELECT COALESCE(MAX(sort_order), 0) AS m FROM device_types')['m'] ?? 0) + 1;
    q('INSERT INTO device_types (id, `key`, label, built_in, sort_order, created_at, updated_at) VALUES (?, ?, ?, 0, ?, ?, ?)', [$id, $key, $label, $sort, $now, $now]);
    add_activity('system', 'Device type created', $label);
    $row = db_one(device_type_select() . ' WHERE dt.id = ?', [$id]);
    json_out(['deviceType' => device_type_from_row($row)], 201);
}

function handle_device_type_update(string $id): void
{
    require_permission('users.manage');
    $existing = db_one('SELECT * FROM device_types WHERE id = ?', [$id]);
    if (!$existing) {
        throw new HttpError(404, 'Device type not found.');
    }
    $body = read_json_body();
    $label = array_key_exists('label', $body) || array_key_exists('name', $body)
        ? device_type_validate_label($body['label'] ?? $body['name'] ?? null, $id)
        : $existing['label'];
    q('UPDATE device_types SET label = ?, updated_at = ? WHERE id = ?', [$label, now_iso(), $id]);
    add_activity('system', 'Device type updated', $existing['label'] === $label ? $label : "{$existing['label']} → {$label}");
    $row = db_one(device_type_select() . ' WHERE dt.id = ?', [$id]);
    json_out(['deviceType' => device_type_from_row($row)]);
}

function handle_device_type_delete(string $id): void
{
    require_permission('users.manage');
    $existing = db_one(device_type_select() . ' WHERE dt.id = ?', [$id]);
    if (!$existing) {
        throw new HttpError(404, 'Device type not found.');
    }
    if ((int) $existing['built_in']) {
        throw new HttpError(409, 'Built-in device types cannot be deleted. Rename it instead.');
    }
    $count = (int) $existing['asset_count'];
    if ($count > 0) {
        throw new HttpError(409, "This device type is used by $count asset" . ($count === 1 ? '' : 's') . '. Reassign those assets before deleting it.');
    }
    q('DELETE FROM device_types WHERE id = ?', [$id]);
    add_activity('system', 'Device type deleted', $existing['label']);
    json_out(['ok' => true]);
}

// ── Categories ──────────────────────────────────────────────────────────────

function category_from_row(array $row): array
{
    return [
        'id' => $row['id'],
        'name' => $row['name'],
        'builtIn' => (bool) $row['built_in'],
        'assetCount' => (int) $row['asset_count'],
        'createdAt' => $row['created_at'],
        'updatedAt' => $row['updated_at'],
    ];
}

function category_select(): string
{
    return 'SELECT c.*, (SELECT COUNT(*) FROM assets a WHERE a.category_id = c.id) AS asset_count FROM categories c';
}

function get_category(string $id): ?array
{
    $row = db_one(category_select() . ' WHERE c.id = ?', [$id]);
    return $row ? category_from_row($row) : null;
}

function category_validate_name($value, ?string $excludeId = null): string
{
    $name = trim(preg_replace('/\s+/', ' ', str_field($value, 60)) ?? '');
    if ($name === '') {
        throw new HttpError(400, 'Category name is required.');
    }
    $row = $excludeId
        ? db_one('SELECT id FROM categories WHERE name = ? AND id != ?', [$name, $excludeId])
        : db_one('SELECT id FROM categories WHERE name = ?', [$name]);
    if ($row) {
        throw new HttpError(400, 'A category with this name already exists.');
    }
    return $name;
}

function handle_categories_list(): void
{
    require_permission('inventory.view');
    $rows = db_all(category_select() . ' ORDER BY c.sort_order ASC, c.name ASC');
    json_out(['items' => array_map('category_from_row', $rows)]);
}

function handle_category_create(): void
{
    require_permission('inventory.manage');
    $body = read_json_body();
    $name = category_validate_name($body['name'] ?? null);
    $id = 'cat_' . bin2hex(random_bytes(4));
    $now = now_iso();
    $sort = (int) (db_one('SELECT COALESCE(MAX(sort_order), 0) AS m FROM categories')['m'] ?? 0) + 1;
    q('INSERT INTO categories (id, name, built_in, sort_order, created_at, updated_at) VALUES (?, ?, 0, ?, ?, ?)', [$id, $name, $sort, $now, $now]);
    add_activity('system', 'Category created', $name);
    json_out(['category' => get_category($id)], 201);
}

function handle_category_update(string $id): void
{
    require_permission('inventory.manage');
    $existing = get_category($id);
    if (!$existing) {
        throw new HttpError(404, 'Category not found.');
    }
    $body = read_json_body();
    $name = array_key_exists('name', $body) ? category_validate_name($body['name'], $id) : $existing['name'];
    q('UPDATE categories SET name = ?, updated_at = ? WHERE id = ?', [$name, now_iso(), $id]);
    add_activity('system', 'Category updated', $existing['name'] === $name ? $name : "{$existing['name']} → {$name}");
    json_out(['category' => get_category($id)]);
}

function handle_category_delete(string $id): void
{
    require_permission('inventory.manage');
    $existing = get_category($id);
    if (!$existing) {
        throw new HttpError(404, 'Category not found.');
    }
    if ($existing['builtIn']) {
        throw new HttpError(409, 'Built-in categories cannot be deleted. Rename it instead.');
    }
    $count = $existing['assetCount'];
    if ($count > 0) {
        throw new HttpError(409, "This category is used by $count asset" . ($count === 1 ? '' : 's') . '. Move those assets to another category before deleting it.');
    }
    q('DELETE FROM categories WHERE id = ?', [$id]);
    add_activity('system', 'Category deleted', $existing['name']);
    json_out(['ok' => true]);
}
