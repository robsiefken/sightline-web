<?php
// Auth, users, roles and account handlers.

declare(strict_types=1);

function row_to_role(array $row, int $userCount): array
{
    return [
        'id' => $row['id'],
        'name' => $row['name'],
        'description' => $row['description'] ?? '',
        'permissions' => parse_permissions($row['permissions']),
        'isBuiltIn' => (bool) $row['is_builtin'],
        'userCount' => $userCount,
        'createdAt' => $row['created_at'],
        'updatedAt' => $row['updated_at'],
    ];
}

function list_roles(): array
{
    $rows = db_all('SELECT r.*, (SELECT COUNT(*) FROM users u WHERE u.role_id = r.id) AS user_count FROM roles r ORDER BY r.is_builtin DESC, r.created_at ASC, r.name ASC');
    return array_map(fn (array $r): array => row_to_role($r, (int) $r['user_count']), $rows);
}

function get_role(string $id): ?array
{
    $row = db_one('SELECT r.*, (SELECT COUNT(*) FROM users u WHERE u.role_id = r.id) AS user_count FROM roles r WHERE r.id = ?', [$id]);
    return $row ? row_to_role($row, (int) $row['user_count']) : null;
}

function user_site_ids(string $userId): array
{
    $rows = db_all('SELECT site_id FROM user_sites WHERE user_id = ? ORDER BY site_id ASC', [$userId]);
    return array_map(static fn (array $r): string => (string) $r['site_id'], $rows);
}

function normalize_user_site_ids($value): array
{
    if (!is_array($value)) {
        throw new HttpError(400, 'Assigned remote sites must be a list.');
    }
    $ids = [];
    foreach ($value as $siteId) {
        if (is_string($siteId) && trim($siteId) !== '') {
            $ids[trim($siteId)] = true;
        }
    }
    $ids = array_map('strval', array_keys($ids));
    if ($ids) {
        $marks = implode(', ', array_fill(0, count($ids), '?'));
        $rows = db_all("SELECT id FROM sites WHERE id IN ($marks)", $ids);
        if (count($rows) !== count($ids)) {
            throw new HttpError(400, 'Choose valid remote sites.');
        }
    }
    return $ids;
}

function save_user_sites(string $userId, array $siteIds): void
{
    q('DELETE FROM user_sites WHERE user_id = ?', [$userId]);
    if (!$siteIds) {
        return;
    }
    $stmt = db()->prepare('INSERT INTO user_sites (user_id, site_id, created_at) VALUES (?, ?, ?)');
    $now = now_iso();
    foreach ($siteIds as $siteId) {
        $stmt->execute([$userId, $siteId, $now]);
    }
}

function row_to_user(array $row): array
{
    return [
        'id' => $row['id'],
        'username' => $row['username'],
        'displayName' => $row['display_name'],
        'roleId' => $row['role_id'],
        'roleName' => $row['role_name'],
        'siteIds' => user_site_ids($row['id']),
        'enabled' => (bool) $row['enabled'],
        'theme' => read_theme($row['theme']),
        'lastLoginAt' => $row['last_login_at'] ?? null,
        'createdAt' => $row['created_at'],
        'updatedAt' => $row['updated_at'],
    ];
}

function user_select(): string
{
    return 'SELECT u.id, u.username, u.display_name, u.role_id, u.enabled, u.theme, u.last_login_at, u.created_at, u.updated_at, r.name AS role_name
            FROM users u JOIN roles r ON r.id = u.role_id';
}

function list_users(): array
{
    return array_map('row_to_user', db_all(user_select() . ' ORDER BY u.created_at ASC, u.username ASC'));
}

function get_user(string $id): ?array
{
    $row = db_one(user_select() . ' WHERE u.id = ?', [$id]);
    return $row ? row_to_user($row) : null;
}

function count_active_managers(): int
{
    $rows = db_all("SELECT r.permissions, u.enabled FROM users u JOIN roles r ON r.id = u.role_id WHERE u.enabled = 1");
    $count = 0;
    foreach ($rows as $row) {
        if (in_array('users.manage', parse_permissions($row['permissions']), true)) {
            $count++;
        }
    }
    return $count;
}

function count_active_managers_after(string $excludeUserId, ?string $nextRoleId, bool $nextEnabled): int
{
    $count = 0;
    foreach (db_all('SELECT u.id, u.enabled, r.permissions FROM users u JOIN roles r ON r.id = u.role_id') as $row) {
        if ($row['id'] === $excludeUserId) {
            if (!$nextEnabled) {
                continue;
            }
            $role = $nextRoleId ? get_role($nextRoleId) : null;
            if ($role && in_array('users.manage', $role['permissions'], true)) {
                $count++;
            }
            continue;
        }
        if ((int) $row['enabled'] && in_array('users.manage', parse_permissions($row['permissions']), true)) {
            $count++;
        }
    }
    return $count;
}

function count_active_managers_without_role(string $roleId): int
{
    $count = 0;
    foreach (db_all('SELECT u.id, u.enabled, r.permissions FROM users u JOIN roles r ON r.id = u.role_id WHERE u.role_id != ?', [$roleId]) as $row) {
        if ((int) $row['enabled'] && in_array('users.manage', parse_permissions($row['permissions']), true)) {
            $count++;
        }
    }
    return $count;
}

function normalize_email_field($value): string
{
    if (!is_valid_email($value)) {
        throw new HttpError(400, 'Enter a valid email address.');
    }
    return strtolower(trim((string) $value));
}

function normalize_display_name($value): string
{
    $name = is_string($value) ? trim($value) : '';
    if ($name === '') {
        throw new HttpError(400, 'Display name is required.');
    }
    if (mb_strlen($name) > 80) {
        throw new HttpError(400, 'Display name must be 80 characters or fewer.');
    }
    return $name;
}

function normalize_password($value, string $label = 'Password'): string
{
    if (!is_strong_password($value)) {
        throw new HttpError(400, password_error($label));
    }
    if (strlen((string) $value) > 200) {
        throw new HttpError(400, $label . ' must be 200 characters or fewer.');
    }
    return (string) $value;
}

function create_user(array $input): array
{
    $username = normalize_email_field($input['username'] ?? null);
    $displayName = normalize_display_name($input['displayName'] ?? null);
    $password = normalize_password($input['password'] ?? null);
    $roleId = is_string($input['roleId'] ?? null) ? trim($input['roleId']) : '';
    if ($roleId === '' || !get_role($roleId)) {
        throw new HttpError(400, 'Choose a valid role.');
    }
    $siteIds = array_key_exists('siteIds', $input) ? normalize_user_site_ids($input['siteIds']) : [];
    $enabled = true;
    if (array_key_exists('enabled', $input)) {
        $enabled = to_bool($input['enabled'], 'enabled');
    }
    if (db_one('SELECT id FROM users WHERE username = ?', [$username])) {
        throw new HttpError(409, 'A user with this email already exists.');
    }
    $id = new_id('usr');
    $now = now_iso();
    q(
        'INSERT INTO users (id, username, display_name, role_id, password_hash, enabled, theme, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$id, $username, $displayName, $roleId, password_hash($password, PASSWORD_DEFAULT), $enabled ? 1 : 0, 'dark', $now, $now]
    );
    save_user_sites($id, $siteIds);
    return get_user($id);
}

function setup_administrator(array $input): array
{
    if (count_users() > 0) {
        throw new HttpError(400, 'Setup is already complete. Sign in instead.');
    }
    return create_user([
        'username' => $input['username'] ?? null,
        'displayName' => $input['displayName'] ?? null,
        'roleId' => ROLE_IDS['admin'],
        'password' => $input['password'] ?? null,
    ]);
}

function authenticate_user($usernameRaw, $passwordRaw): array
{
    $username = is_string($usernameRaw) ? strtolower(trim($usernameRaw)) : '';
    $password = is_string($passwordRaw) ? $passwordRaw : '';
    $row = db_one('SELECT id, password_hash, enabled FROM users WHERE username = ?', [$username]);
    $valid = $row && password_verify($password, $row['password_hash']);
    if (!$row || !$valid) {
        throw new HttpError(401, 'Invalid email or password.');
    }
    if (!(int) $row['enabled']) {
        throw new HttpError(403, 'This account is disabled.');
    }
    q('UPDATE users SET last_login_at = ? WHERE id = ?', [now_iso(), $row['id']]);
    return get_user($row['id']);
}

function revoke_user_sessions(string $userId): void
{
    q('DELETE FROM sessions WHERE user_id = ?', [$userId]);
}

function update_user_account(string $actorId, string $targetId, array $input): array
{
    $existing = get_user($targetId);
    if (!$existing) {
        throw new HttpError(404, 'User not found.');
    }
    $displayName = $existing['displayName'];
    if (array_key_exists('displayName', $input)) {
        $displayName = normalize_display_name($input['displayName']);
    }
    $roleId = $existing['roleId'];
    if (array_key_exists('roleId', $input)) {
        $roleId = is_string($input['roleId']) ? trim($input['roleId']) : '';
    }
    if ($targetId === $actorId && $roleId !== $existing['roleId']) {
        throw new HttpError(400, 'You cannot change your own role.');
    }
    $nextRole = get_role($roleId);
    if (!$nextRole) {
        throw new HttpError(400, 'Choose a valid role.');
    }
    $enabled = $existing['enabled'];
    if (array_key_exists('enabled', $input)) {
        $enabled = to_bool($input['enabled'], 'enabled');
    }
    if (!$enabled && $targetId === $actorId) {
        throw new HttpError(400, 'You cannot disable your own account.');
    }
    $newPasswordHash = null;
    if (array_key_exists('password', $input) && $input['password'] !== null && $input['password'] !== '') {
        $newPasswordHash = password_hash(normalize_password($input['password'], 'New password'), PASSWORD_DEFAULT);
    }
    $siteIds = array_key_exists('siteIds', $input) ? normalize_user_site_ids($input['siteIds']) : null;
    $existingRole = get_role($existing['roleId']);
    $wasActiveManager = $existing['enabled'] && in_array('users.manage', $existingRole['permissions'] ?? [], true);
    $staysActiveManager = $enabled && in_array('users.manage', $nextRole['permissions'], true);
    if ($wasActiveManager && !$staysActiveManager && count_active_managers_after($targetId, $roleId, $enabled) < 1) {
        throw new HttpError(400, 'Sightline must keep at least one active user who can manage users and roles.');
    }
    if ($newPasswordHash !== null) {
        q('UPDATE users SET display_name = ?, role_id = ?, enabled = ?, password_hash = ?, updated_at = ? WHERE id = ?', [$displayName, $roleId, $enabled ? 1 : 0, $newPasswordHash, now_iso(), $targetId]);
    } else {
        q('UPDATE users SET display_name = ?, role_id = ?, enabled = ?, updated_at = ? WHERE id = ?', [$displayName, $roleId, $enabled ? 1 : 0, now_iso(), $targetId]);
    }
    if ($siteIds !== null) {
        save_user_sites($targetId, $siteIds);
    }
    if (!$enabled || $newPasswordHash !== null) {
        revoke_user_sessions($targetId);
    }
    return ['user' => get_user($targetId), 'passwordChanged' => $newPasswordHash !== null];
}

function change_own_password(string $userId, array $input): void
{
    $current = $input['currentPassword'] ?? null;
    if (!is_string($current) || $current === '') {
        throw new HttpError(400, 'Enter your current password.');
    }
    $row = db_one('SELECT password_hash FROM users WHERE id = ?', [$userId]);
    if (!$row || !password_verify($current, $row['password_hash'])) {
        throw new HttpError(400, 'Current password is not correct.');
    }
    if (!is_string($input['password'] ?? null) || $input['password'] === '') {
        throw new HttpError(400, password_error('New password'));
    }
    update_user_account($userId, $userId, ['password' => $input['password']]);
    // Sign out other sessions and keep this session with a fresh cookie.
    revoke_user_sessions($userId);
    issue_session($userId);
}

function delete_user_account(string $actorId, string $targetId): void
{
    if ($actorId === $targetId) {
        throw new HttpError(400, 'You cannot delete your own account.');
    }
    $existing = get_user($targetId);
    if (!$existing) {
        throw new HttpError(404, 'User not found.');
    }
    $role = get_role($existing['roleId']);
    if ($existing['enabled'] && in_array('users.manage', $role['permissions'] ?? [], true) && count_active_managers_without_user($targetId) < 1) {
        throw new HttpError(400, 'Sightline must keep at least one active user who can manage users and roles.');
    }
    revoke_user_sessions($targetId);
    q('DELETE FROM users WHERE id = ?', [$targetId]);
}

function count_active_managers_without_user(string $userId): int
{
    $rows = db_all('SELECT r.permissions, u.enabled FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id != ?', [$userId]);
    $count = 0;
    foreach ($rows as $row) {
        if ((int) $row['enabled'] && in_array('users.manage', parse_permissions($row['permissions']), true)) {
            $count++;
        }
    }
    return $count;
}

function assert_role_name_available(string $name, ?string $excludeId = null): void
{
    $row = $excludeId
        ? db_one('SELECT id FROM roles WHERE name = ? AND id != ?', [$name, $excludeId])
        : db_one('SELECT id FROM roles WHERE name = ?', [$name]);
    if ($row) {
        throw new HttpError(409, 'A role with this name already exists.');
    }
}

function normalize_role_name($value): string
{
    $name = is_string($value) ? mb_substr(trim(preg_replace('/\s+/', ' ', $value) ?? ''), 0, 60) : '';
    if (mb_strlen($name) < 2) {
        throw new HttpError(400, 'Role name must be at least 2 characters.');
    }
    return $name;
}

function normalize_permissions_input($value): array
{
    if (!is_array($value)) {
        throw new HttpError(400, 'Permissions must be a list.');
    }
    $all = sightline_all_permissions();
    foreach ($value as $permission) {
        if (!is_string($permission) || !in_array($permission, $all, true)) {
            throw new HttpError(400, 'One or more permissions are not valid.');
        }
    }
    $selected = array_values(array_filter($all, fn (string $p): bool => in_array($p, $value, true)));
    if (!$selected) {
        throw new HttpError(400, 'Select at least one permission.');
    }
    if (in_array('inventory.manage', $selected, true) && !in_array('inventory.view', $selected, true)) {
        throw new HttpError(400, 'Edit assets also needs View inventory.');
    }
    return $selected;
}

function create_role(array $input): array
{
    $name = normalize_role_name($input['name'] ?? null);
    $description = str_field($input['description'] ?? '', 300);
    $permissions = normalize_permissions_input($input['permissions'] ?? null);
    assert_role_name_available($name);
    $id = new_id('role');
    $now = now_iso();
    q('INSERT INTO roles (id, name, description, permissions, is_builtin, created_at, updated_at) VALUES (?, ?, ?, ?, 0, ?, ?)', [$id, $name, $description, json_enc($permissions), $now, $now]);
    return get_role($id);
}

function update_role(string $id, array $input): array
{
    $existing = get_role($id);
    if (!$existing) {
        throw new HttpError(404, 'Role not found.');
    }
    $name = array_key_exists('name', $input) ? normalize_role_name($input['name']) : $existing['name'];
    $description = array_key_exists('description', $input) ? str_field($input['description'], 300) : $existing['description'];
    $permissions = array_key_exists('permissions', $input) ? normalize_permissions_input($input['permissions']) : $existing['permissions'];
    assert_role_name_available($name, $id);
    $activeUsers = (int) (db_one('SELECT COUNT(*) AS c FROM users WHERE role_id = ? AND enabled = 1', [$id])['c'] ?? 0);
    if (in_array('users.manage', $existing['permissions'], true) && !in_array('users.manage', $permissions, true) && $activeUsers > 0 && count_active_managers_without_role($id) < 1) {
        throw new HttpError(400, 'Sightline must keep at least one active user who can manage users and roles.');
    }
    q('UPDATE roles SET name = ?, description = ?, permissions = ?, updated_at = ? WHERE id = ?', [$name, $description, json_enc($permissions), now_iso(), $id]);
    return get_role($id);
}

function reset_builtin_role(string $id): array
{
    $existing = get_role($id);
    if (!$existing) {
        throw new HttpError(404, 'Role not found.');
    }
    $defaults = null;
    foreach (sightline_builtin_roles() as $role) {
        if ($role['id'] === $id) {
            $defaults = $role;
            break;
        }
    }
    if (!$existing['isBuiltIn'] || !$defaults) {
        throw new HttpError(400, 'Only built-in roles can be reset.');
    }
    assert_role_name_available($defaults['name'], $id);
    $activeUsers = (int) (db_one('SELECT COUNT(*) AS c FROM users WHERE role_id = ? AND enabled = 1', [$id])['c'] ?? 0);
    if (in_array('users.manage', $existing['permissions'], true) && !in_array('users.manage', $defaults['permissions'], true) && $activeUsers > 0 && count_active_managers_without_role($id) < 1) {
        throw new HttpError(400, 'Sightline must keep at least one active user who can manage users and roles.');
    }
    q('UPDATE roles SET name = ?, description = ?, permissions = ?, updated_at = ? WHERE id = ?', [$defaults['name'], $defaults['description'], json_enc($defaults['permissions']), now_iso(), $id]);
    return get_role($id);
}

function delete_role(string $id): void
{
    $existing = get_role($id);
    if (!$existing) {
        throw new HttpError(404, 'Role not found.');
    }
    if ($existing['isBuiltIn']) {
        throw new HttpError(400, 'Built-in roles cannot be deleted.');
    }
    if ($existing['userCount'] > 0) {
        throw new HttpError(400, 'Move users to another role before deleting this role.');
    }
    q('DELETE FROM roles WHERE id = ?', [$id]);
}

function list_user_sessions(string $targetId, ?string $currentHash): array
{
    $rows = db_all('SELECT * FROM sessions WHERE user_id = ? ORDER BY created_at DESC', [$targetId]);
    return array_map(fn (array $r): array => [
        'id' => public_session_id($r['token_hash']),
        'createdAt' => $r['created_at'],
        'expiresAt' => $r['expires_at'],
        'current' => $currentHash !== null && hash_equals($r['token_hash'], $currentHash),
        'ipAddress' => $r['ip_address'] ?? '',
        'browser' => $r['browser'] ?? '',
        'os' => $r['os'] ?? '',
        'deviceType' => $r['device_type'] ?? '',
    ], $rows);
}

// ── HTTP handlers ───────────────────────────────────────────────────────────

function handle_auth_status(): void
{
    try {
        if (count_users() === 0) {
            json_out(['needsSetup' => true, 'authenticated' => false]);
        }
        $user = current_user();
        if (!$user) {
            json_out(['needsSetup' => false, 'authenticated' => false]);
        }
        // Once-a-week update check runs lazily on app start (the first status call).
        try {
            maybe_weekly_update_check();
        } catch (Throwable $e) {
            error_log('[sightline] lazy update check failed: ' . $e->getMessage());
        }
        json_out(['needsSetup' => false, 'authenticated' => true, 'user' => $user]);
    } catch (HttpError $e) {
        if ($e->status === 503) {
            // The database is not set up yet. Tell the UI to show the first-run setup screen only when users exist;
            // here return a clear error so the operator sees what to do.
            json_out(['error' => $e->getMessage()], 503);
        }
        throw $e;
    }
}

function handle_auth_setup(): void
{
    $body = read_json_body();
    $user = setup_administrator($body);
    issue_session($user['id']);
    json_out(['user' => auth_user_by_id($user['id'])], 201);
}

function handle_auth_login(): void
{
    $body = read_json_body();
    $user = authenticate_user($body['username'] ?? null, $body['password'] ?? null);
    issue_session($user['id']);
    json_out(['user' => auth_user_by_id($user['id'])]);
}

function handle_auth_logout(): void
{
    $hash = current_token_hash();
    if ($hash) {
        q('DELETE FROM sessions WHERE token_hash = ?', [$hash]);
    }
    clear_session_cookie();
    json_out(['ok' => true]);
}

function handle_account_password(): void
{
    $user = require_auth();
    change_own_password($user['id'], read_json_body());
    json_out(['ok' => true]);
}

function handle_account_theme(): void
{
    $user = require_auth();
    $theme = read_json_body()['theme'] ?? null;
    if (!in_array($theme, ['dark', 'light'], true)) {
        throw new HttpError(400, 'Choose a valid theme.');
    }
    db_exec('UPDATE users SET theme = ?, updated_at = ? WHERE id = ?', [$theme, now_iso(), $user['id']]);
    json_out(['ok' => true, 'theme' => $theme]);
}

function handle_users_list(): void
{
    require_permission('users.manage');
    json_out(['items' => list_users()]);
}

function handle_users_create(): void
{
    require_permission('users.manage');
    $user = create_user(read_json_body());
    json_out(['user' => $user], 201);
}

function handle_users_update(string $id): void
{
    $actor = require_permission('users.manage');
    $result = update_user_account($actor['id'], $id, read_json_body());
    json_out(['user' => $result['user']]);
}

function handle_users_sessions_list(string $id): void
{
    require_permission('users.manage');
    if (!get_user($id)) {
        throw new HttpError(404, 'User not found.');
    }
    json_out(['items' => list_user_sessions($id, current_token_hash())]);
}

function handle_users_session_delete(string $id, string $sessionId): void
{
    $actor = require_permission('users.manage');
    if (!get_user($id)) {
        throw new HttpError(404, 'User not found.');
    }
    $currentHash = current_token_hash();
    $rows = db_all('SELECT token_hash FROM sessions WHERE user_id = ?', [$id]);
    foreach ($rows as $row) {
        if (hash_equals(public_session_id($row['token_hash']), $sessionId)) {
            q('DELETE FROM sessions WHERE token_hash = ?', [$row['token_hash']]);
            $endedCurrent = $currentHash !== null && hash_equals($row['token_hash'], $currentHash);
            json_out(['ok' => true, 'endedCurrent' => $endedCurrent]);
        }
    }
    throw new HttpError(404, 'Session not found.');
}

function handle_users_sessions_delete_all(string $id): void
{
    $actor = require_permission('users.manage');
    if (!get_user($id)) {
        throw new HttpError(404, 'User not found.');
    }
    $currentHash = current_token_hash();
    $rows = db_all('SELECT token_hash FROM sessions WHERE user_id = ?', [$id]);
    $ended = 0;
    $endedCurrent = false;
    foreach ($rows as $row) {
        q('DELETE FROM sessions WHERE token_hash = ?', [$row['token_hash']]);
        $ended++;
        if ($currentHash !== null && hash_equals($row['token_hash'], $currentHash)) {
            $endedCurrent = true;
        }
    }
    json_out(['ok' => true, 'ended' => $ended, 'endedCurrent' => $endedCurrent]);
}

function handle_users_delete(string $id): void
{
    $actor = require_permission('users.manage');
    delete_user_account($actor['id'], $id);
    json_out(['ok' => true]);
}

function handle_roles_list(): void
{
    require_permission('users.manage');
    json_out(['items' => list_roles()]);
}

function handle_roles_create(): void
{
    require_permission('users.manage');
    json_out(['role' => create_role(read_json_body())], 201);
}

function handle_roles_update(string $id): void
{
    require_permission('users.manage');
    json_out(['role' => update_role($id, read_json_body())]);
}

function handle_roles_reset(string $id): void
{
    require_permission('users.manage');
    json_out(['role' => reset_builtin_role($id)]);
}

function handle_roles_delete(string $id): void
{
    require_permission('users.manage');
    delete_role($id);
    json_out(['ok' => true]);
}

function handle_permissions_list(): void
{
    require_permission('users.manage');
    json_out(['items' => sightline_permissions()]);
}
