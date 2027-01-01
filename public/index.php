<?php
// Sightline web front controller. Serves the shared UI and the /api routes.

declare(strict_types=1);

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: strict-origin-when-cross-origin');

require_once __DIR__ . '/web-files-check.php';
sightline_check_php_version();
sightline_check_web_files(['bootstrap.php']);

require_once __DIR__ . '/../web/bootstrap.php';

function serve_static(string $file): bool
{
    if (!is_file($file)) {
        return false;
    }
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    $types = [
        'html' => 'text/html; charset=utf-8', 'js' => 'text/javascript; charset=utf-8', 'mjs' => 'text/javascript; charset=utf-8',
        'css' => 'text/css; charset=utf-8', 'svg' => 'image/svg+xml', 'png' => 'image/png', 'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'ico' => 'image/x-icon', 'json' => 'application/json; charset=utf-8',
        'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf', 'map' => 'application/json', 'txt' => 'text/plain; charset=utf-8',
    ];
    header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream'));
    if (str_starts_with($file, __DIR__ . '/assets/')) {
        header('Cache-Control: public, max-age=3600');
    } else {
        header('Cache-Control: no-cache');
    }
    header('Content-Length: ' . (string) filesize($file));
    readfile($file);
    return true;
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
if ($path !== '/') {
    $path = rtrim($path, '/');
}

// ── UI and static files ─────────────────────────────────────────────────────
if (!str_starts_with($path, '/api/') && $path !== '/api') {
    if ($method === 'GET' || $method === 'HEAD') {
        $candidate = realpath(__DIR__ . $path);
        if ($path !== '/' && $candidate !== false && str_starts_with($candidate, __DIR__ . DIRECTORY_SEPARATOR) && is_file($candidate)) {
            serve_static($candidate);
            exit;
        }
        serve_static(__DIR__ . '/index.html');
        exit;
    }
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not found.';
    exit;
}

// ── API ─────────────────────────────────────────────────────────────────────
try {
    // Public endpoints.
    if ($path === '/api/health' && $method === 'GET') {
        handle_health();
    }
    if ($path === '/api/auth/status' && $method === 'GET') {
        handle_auth_status();
    }
    if ($path === '/api/auth/setup' && $method === 'POST') {
        handle_auth_setup();
    }
    if ($path === '/api/auth/login' && $method === 'POST') {
        handle_auth_login();
    }
    if ($path === '/api/auth/logout' && $method === 'POST') {
        handle_auth_logout();
    }

    // Remote site sync endpoints use a site key, not a user session. The Node app
    // and the Windows portable app call these to sync one site and run commands.
    if ($path === '/api/site-sync' && $method === 'POST') {
        handle_site_sync();
    }
    if ($path === '/api/site-sync/results' && $method === 'POST') {
        handle_site_sync_results();
    }

    // Everything else under /api needs a signed-in user.
    require_auth();

    if (str_starts_with($path, '/api/shared-contacts')) {
        throw new HttpError(503, 'Shared Contacts is not available on the PHP site.');
    }

    // Capabilities of this form (the shared UI hides or marks features it cannot run).
    if ($path === '/api/capabilities' && $method === 'GET') {
        handle_capabilities();
    }

    // Account.
    if ($path === '/api/account/password' && $method === 'PATCH') {
        handle_account_password();
    }
    if ($path === '/api/account/theme' && $method === 'PATCH') {
        handle_account_theme();
    }
    if ($path === '/api/permissions' && $method === 'GET') {
        handle_permissions_list();
    }

    // Sites, people, departments, manufacturers.
    $directoryKinds = ['sites' => 'site', 'people' => 'person', 'departments' => 'department', 'manufacturers' => 'manufacturer'];
    if (preg_match('#^/api/(sites|people|departments|manufacturers)$#', $path, $m)) {
        $kind = $directoryKinds[$m[1]];
        if ($method === 'GET') {
            directory_list($kind);
        }
        if ($method === 'POST') {
            directory_create($kind);
        }
    }
    if (preg_match('#^/api/(sites|people|departments|manufacturers)/([A-Za-z0-9_:-]+)$#', $path, $m)) {
        $kind = $directoryKinds[$m[1]];
        if ($method === 'PATCH') {
            directory_update($kind, $m[2]);
        }
        if ($method === 'DELETE') {
            directory_delete($kind, $m[2]);
        }
    }
    if (preg_match('#^/api/sites/([A-Za-z0-9_:-]+)/agent-key$#', $path, $m)) {
        if ($method === 'POST') {
            handle_site_agent_key_create($m[1]);
        }
        if ($method === 'DELETE') {
            handle_site_agent_key_delete($m[1]);
        }
    }
    if ($path === '/api/agents' && $method === 'GET') {
        handle_agents_list();
    }
    if ($path === '/api/site-commands' && $method === 'POST') {
        handle_site_command_queue();
    }
    if (preg_match('#^/api/site-commands/([A-Za-z0-9_:-]+)$#', $path, $m) && $method === 'DELETE') {
        handle_site_command_delete($m[1]);
    }

    // Device types and categories.
    if ($path === '/api/device-types' && $method === 'GET') {
        handle_device_types_list();
    }
    if ($path === '/api/device-types' && $method === 'POST') {
        handle_device_type_create();
    }
    if (preg_match('#^/api/device-types/([A-Za-z0-9_:-]+)$#', $path, $m)) {
        if ($method === 'PATCH') {
            handle_device_type_update($m[1]);
        }
        if ($method === 'DELETE') {
            handle_device_type_delete($m[1]);
        }
    }
    if ($path === '/api/categories' && $method === 'GET') {
        handle_categories_list();
    }
    if ($path === '/api/categories' && $method === 'POST') {
        handle_category_create();
    }
    if (preg_match('#^/api/categories/([A-Za-z0-9_:-]+)$#', $path, $m)) {
        if ($method === 'PATCH') {
            handle_category_update($m[1]);
        }
        if ($method === 'DELETE') {
            handle_category_delete($m[1]);
        }
    }

    // Meta, overview.
    if ($path === '/api/meta' && $method === 'GET') {
        handle_meta();
    }
    if ($path === '/api/overview' && $method === 'GET') {
        handle_overview();
    }

    // Updates.
    if ($path === '/api/updates/status' && $method === 'GET') {
        handle_updates_status();
    }
    if ($path === '/api/updates/check' && $method === 'POST') {
        handle_updates_check();
    }

    // Exports.
    if ($path === '/api/export/assets.csv' && $method === 'GET') {
        handle_export_csv();
    }
    if ($path === '/api/export/assets.json' && $method === 'GET') {
        handle_export_json();
    }

    // Assets.
    if ($path === '/api/assets/meta' && $method === 'GET') {
        handle_assets_meta();
    }
    if ($path === '/api/assets' && $method === 'GET') {
        handle_assets_list();
    }
    if ($path === '/api/assets' && $method === 'POST') {
        handle_asset_create();
    }
    if ($path === '/api/assets/bulk' && $method === 'PATCH') {
        handle_assets_bulk_patch();
    }
    if (preg_match('#^/api/assets/([A-Za-z0-9_:-]+)/check-status$#', $path, $m) && $method === 'POST') {
        handle_asset_check_status($m[1]);
    }
    if (preg_match('#^/api/assets/([A-Za-z0-9_:-]+)/device-image$#', $path, $m) && $method === 'GET') {
        handle_asset_device_image($m[1]);
    }
    if (preg_match('#^/api/assets/([A-Za-z0-9_:-]+)/ssh-terminal$#', $path, $m) && $method === 'POST') {
        handle_asset_not_available('SSH terminal');
    }
    if (preg_match('#^/api/assets/([A-Za-z0-9_:-]+)/power$#', $path, $m) && $method === 'POST') {
        handle_asset_not_available('Windows power actions');
    }
    if (preg_match('#^/api/assets/([A-Za-z0-9_:-]+)/windows-command$#', $path, $m) && $method === 'POST') {
        handle_asset_not_available('Windows command runner');
    }
    if (preg_match('#^/api/assets/([A-Za-z0-9_:-]+)/pending-changes/([A-Za-z0-9_]+)/(accept|dismiss)$#', $path, $m) && $method === 'POST') {
        handle_asset_pending_change($m[1], $m[2], $m[3]);
    }
    if (preg_match('#^/api/assets/([A-Za-z0-9_:-]+)$#', $path, $m)) {
        if ($method === 'GET') {
            handle_asset_get($m[1]);
        }
        if ($method === 'PATCH') {
            handle_asset_patch($m[1]);
        }
        if ($method === 'DELETE') {
            handle_asset_delete($m[1]);
        }
    }

    // Findings.
    if ($path === '/api/findings' && $method === 'GET') {
        handle_findings_list();
    }
    if (preg_match('#^/api/findings/([A-Za-z0-9_:-]+)$#', $path, $m) && $method === 'PATCH') {
        handle_finding_patch($m[1]);
    }

    // Scans.
    if ($path === '/api/scans' && $method === 'GET') {
        handle_scans_list();
    }
    if ($path === '/api/scans' && $method === 'POST') {
        handle_scan_create();
    }
    if (preg_match('#^/api/scans/([A-Za-z0-9_:-]+)$#', $path, $m) && $method === 'GET') {
        handle_scan_get($m[1]);
    }
    if (preg_match('#^/api/scans/([A-Za-z0-9_:-]+)/candidates$#', $path, $m) && $method === 'GET') {
        handle_scan_candidates_list($m[1]);
    }
    if (preg_match('#^/api/scans/([A-Za-z0-9_:-]+)/candidates/([A-Za-z0-9_:-]+)/add$#', $path, $m) && $method === 'POST') {
        handle_scan_candidate_add($m[1], $m[2]);
    }
    if (preg_match('#^/api/scans/([A-Za-z0-9_:-]+)/candidates/([A-Za-z0-9_:-]+)/ignore$#', $path, $m) && $method === 'POST') {
        handle_scan_candidate_ignore($m[1], $m[2]);
    }

    // Subnet investigation (read-only).
    if ($path === '/api/subnet-scans' && $method === 'GET') {
        handle_subnet_scans_list();
    }
    if ($path === '/api/subnet-scans' && $method === 'POST') {
        handle_subnet_scan_create();
    }
    if (preg_match('#^/api/subnet-scans/([A-Za-z0-9_:-]+)/export\.csv$#', $path, $m) && $method === 'GET') {
        handle_subnet_scan_export($m[1]);
    }
    if (preg_match('#^/api/subnet-scans/([A-Za-z0-9_:-]+)$#', $path, $m)) {
        if ($method === 'GET') {
            handle_subnet_scan_get($m[1]);
        }
        if ($method === 'DELETE') {
            handle_subnet_scan_delete($m[1]);
        }
    }

    // Credentials.
    if ($path === '/api/credentials' && $method === 'GET') {
        handle_credentials_list();
    }
    if ($path === '/api/credentials' && $method === 'POST') {
        handle_credential_create();
    }
    if (preg_match('#^/api/credentials/([A-Za-z0-9_:-]+)/test$#', $path, $m) && $method === 'POST') {
        handle_credential_test($m[1]);
    }
    if (preg_match('#^/api/credentials/([A-Za-z0-9_:-]+)$#', $path, $m) && $method === 'DELETE') {
        handle_credential_delete($m[1]);
    }

    // Cloud accounts.
    if ($path === '/api/cloud' && $method === 'GET') {
        handle_cloud_list();
    }
    if ($path === '/api/cloud' && $method === 'POST') {
        handle_cloud_create();
    }
    if (preg_match('#^/api/cloud/([A-Za-z0-9_:-]+)/sync$#', $path, $m) && $method === 'POST') {
        handle_cloud_sync($m[1]);
    }
    if (preg_match('#^/api/cloud/([A-Za-z0-9_:-]+)$#', $path, $m) && $method === 'DELETE') {
        handle_cloud_delete($m[1]);
    }

    // Schedules.
    if ($path === '/api/schedules' && $method === 'GET') {
        handle_schedules_list();
    }
    if ($path === '/api/schedules' && $method === 'POST') {
        handle_schedule_create();
    }
    if (preg_match('#^/api/schedules/([A-Za-z0-9_:-]+)$#', $path, $m)) {
        if ($method === 'PATCH') {
            handle_schedule_patch($m[1]);
        }
        if ($method === 'DELETE') {
            handle_schedule_delete($m[1]);
        }
    }

    // Website monitors.
    if ($path === '/api/monitors' && $method === 'GET') {
        handle_monitors_list();
    }
    if ($path === '/api/monitors' && $method === 'POST') {
        handle_monitor_create();
    }
    if ($path === '/api/monitors/alerts' && $method === 'GET') {
        handle_monitors_alerts();
    }
    if (preg_match('#^/api/monitors/([A-Za-z0-9_:-]+)/check$#', $path, $m) && $method === 'POST') {
        handle_monitor_check($m[1]);
    }
    if (preg_match('#^/api/monitors/([A-Za-z0-9_:-]+)$#', $path, $m)) {
        if ($method === 'PATCH') {
            handle_monitor_patch($m[1]);
        }
        if ($method === 'DELETE') {
            handle_monitor_delete($m[1]);
        }
    }

    // Network tools.
    if ($method === 'POST') {
        $toolRoutes = [
            '/api/tools/dns' => 'handle_tool_dns',
            '/api/tools/port' => 'handle_tool_port',
            '/api/tools/ping' => 'handle_tool_ping',
            '/api/tools/traceroute' => 'handle_tool_traceroute',
            '/api/tools/url' => 'handle_tool_url',
            '/api/tools/whois' => 'handle_tool_whois',
            '/api/tools/ssh-terminal' => 'handle_tool_terminal_unavailable',
            '/api/tools/telnet-terminal' => 'handle_tool_terminal_unavailable',
        ];
        if (isset($toolRoutes[$path])) {
            $toolRoutes[$path]();
        }
    }
    if ($path === '/api/tools/ssh-credentials' && $method === 'GET') {
        handle_tool_ssh_credentials();
    }

    // Users and roles.
    if ($path === '/api/users' && $method === 'GET') {
        handle_users_list();
    }
    if ($path === '/api/users' && $method === 'POST') {
        handle_users_create();
    }
    if (preg_match('#^/api/users/([A-Za-z0-9_:-]+)/sessions$#', $path, $m)) {
        if ($method === 'GET') {
            handle_users_sessions_list($m[1]);
        }
        if ($method === 'DELETE') {
            handle_users_sessions_delete_all($m[1]);
        }
    }
    if (preg_match('#^/api/users/([A-Za-z0-9_:-]+)/sessions/([A-Za-z0-9_:-]+)$#', $path, $m) && $method === 'DELETE') {
        handle_users_session_delete($m[1], $m[2]);
    }
    if (preg_match('#^/api/users/([A-Za-z0-9_:-]+)$#', $path, $m)) {
        if ($method === 'PATCH') {
            handle_users_update($m[1]);
        }
        if ($method === 'DELETE') {
            handle_users_delete($m[1]);
        }
    }
    if ($path === '/api/roles' && $method === 'GET') {
        handle_roles_list();
    }
    if ($path === '/api/roles' && $method === 'POST') {
        handle_roles_create();
    }
    if (preg_match('#^/api/roles/([A-Za-z0-9_:-]+)/reset$#', $path, $m) && $method === 'POST') {
        handle_roles_reset($m[1]);
    }
    if (preg_match('#^/api/roles/([A-Za-z0-9_:-]+)$#', $path, $m)) {
        if ($method === 'PATCH') {
            handle_roles_update($m[1]);
        }
        if ($method === 'DELETE') {
            handle_roles_delete($m[1]);
        }
    }

    throw new HttpError(404, 'API route not found.');
} catch (HttpError $e) {
    json_out(['error' => $e->getMessage()], $e->status);
} catch (PDOException $e) {
    error_log('[sightline] database error: ' . $e->getMessage());
    json_out(['error' => 'Unexpected server error. Check the server log for details.'], 500);
} catch (Throwable $e) {
    error_log('[sightline] unhandled error: ' . $e->getMessage());
    json_out(['error' => 'Unexpected server error. Check the server log for details.'], 500);
}
