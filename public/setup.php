<?php
// Browser-based database setup and upgrade page for shared hosting.
// Open https://your-site/setup.php in a browser. No command line is needed.
// First install: enter the database settings and run the setup.
// Upgrade: sign in as an administrator, then select Update database.

declare(strict_types=1);

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Cache-Control: no-store');
header('Content-Type: text/html; charset=utf-8');

$missingWebFiles = [];
foreach (['bootstrap.php', 'setup_web.php', 'schema.sql'] as $webFile) {
    if (!is_file(__DIR__ . '/../web/' . $webFile)) {
        $missingWebFiles[] = 'web/' . $webFile;
    }
}
if ($missingWebFiles) {
    http_response_code(500);
    $missingText = htmlspecialchars(implode(', ', $missingWebFiles), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    echo <<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Sightline setup: folder layout error</title>
<style>body{margin:0;padding:32px;font-family:system-ui,-apple-system,"Segoe UI",sans-serif;background:#0b1318;color:#eef3f1;line-height:1.6}main{max-width:720px;margin:0 auto;background:#121d24;border:1px solid #24343d;border-radius:14px;padding:24px}h1{margin:0 0 12px;font-size:24px}p{margin:0 0 12px;color:#cfdadb}code,pre{font-family:ui-monospace,Menlo,Consolas,monospace;background:#0c151a;border:1px solid #24343d;border-radius:6px}code{padding:1px 5px}pre{padding:12px;overflow:auto}</style>
</head>
<body>
<main>
<h1>Sightline setup cannot start</h1>
<p>The setup page cannot find required files in the <code>web</code> folder.</p>
<p><strong>Missing files:</strong> <code>{$missingText}</code></p>
<p>This usually means only the files inside <code>public</code> were uploaded, or the site document root points to the wrong folder. Upload the complete <code>sightline-web</code> folder. Keep <code>setup.php</code> in <code>sightline-web/public</code>, and point the site document root to <code>sightline-web/public</code>.</p>
<pre>sightline-web/
  public/
    setup.php
    index.php
  web/
    bootstrap.php
    setup_web.php
    schema.sql</pre>
</main>
</body>
</html>
HTML;
    exit;
}

require_once __DIR__ . '/../web/bootstrap.php';
require_once __DIR__ . '/../web/setup_web.php';

session_name('sightline_setup');
if (session_status() !== PHP_SESSION_ACTIVE) {
    // Some shared hosts or test environments have no usable default session folder.
    $savePath = (string) session_save_path();
    if ($savePath === '' || !is_dir($savePath) || !is_writable($savePath)) {
        session_save_path(sys_get_temp_dir());
    }
    session_start([
        'cookie_httponly' => true,
        'cookie_samesite' => 'Lax',
        'cookie_secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
}
if (empty($_SESSION['setup_csrf']) || !is_string($_SESSION['setup_csrf'])) {
    $_SESSION['setup_csrf'] = bin2hex(random_bytes(24));
}
$csrf = $_SESSION['setup_csrf'];

$root = dirname(__DIR__);
$configFile = $root . '/config/config.php';
$schemaFile = $root . '/web/schema.sql';
$configFileExists = is_file($configFile);
$config = sightline_config();
$envConfigured = getenv('SIGHTLINE_DB_NAME') !== false || getenv('SIGHTLINE_DB_HOST') !== false;
$configured = $configFileExists || $envConfigured;

$pdo = null;
$dbError = null;
if ($configured && ($config['db_name'] ?? '') !== '') {
    try {
        $pdo = new PDO(
            sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $config['db_host'], $config['db_port'], $config['db_name']),
            (string) $config['db_user'],
            (string) $config['db_password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
        );
    } catch (PDOException $e) {
        $dbError = $e->getMessage();
    }
}

$expectedTables = is_file($schemaFile) ? web_setup_expected_tables($schemaFile) : [];
$missingTables = [];
$userCount = 0;
$hasUsersTable = false;
if ($pdo) {
    try {
        $missingTables = web_setup_missing_tables($pdo, $expectedTables);
        $hasUsersTable = !in_array('users', $missingTables, true);
        if ($hasUsersTable) {
            $userCount = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        }
    } catch (Throwable $e) {
        $dbError = $e->getMessage();
    }
}

$adminUser = null;
if ($pdo && $hasUsersTable && $userCount > 0) {
    try {
        $candidate = current_user();
        if ($candidate && in_array('users.manage', $candidate['permissions'] ?? [], true)) {
            $adminUser = $candidate;
        }
    } catch (Throwable $e) {
        $adminUser = null;
    }
}

$needsAdmin = $configured && $pdo !== null && $userCount > 0;
$allowInstall = !$configured || ($pdo !== null && $userCount === 0);

$result = null;
$manualConfig = null;
$old = [
    'db_host' => (string) ($config['db_host'] ?? '127.0.0.1'),
    'db_port' => (string) ($config['db_port'] ?? '3306'),
    'db_name' => (string) ($config['db_name'] ?? 'sightline'),
    'db_user' => (string) ($config['db_user'] ?? 'root'),
    'base_url' => (string) ($config['base_url'] ?? ''),
];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    $postedCsrf = (string) ($_POST['csrf'] ?? '');
    if (!hash_equals($csrf, $postedCsrf)) {
        $result = ['ok' => false, 'title' => 'Request expired', 'error' => 'Reload this page and try again.'];
    } elseif ($action === 'install') {
        if (!$allowInstall) {
            $result = ['ok' => false, 'title' => 'Setup is locked', 'error' => 'The database already has user accounts. Sign in as an administrator and use Update database instead.'];
        } else {
            $old = [
                'db_host' => trim((string) ($_POST['db_host'] ?? '')),
                'db_port' => trim((string) ($_POST['db_port'] ?? '3306')),
                'db_name' => trim((string) ($_POST['db_name'] ?? '')),
                'db_user' => trim((string) ($_POST['db_user'] ?? '')),
                'base_url' => trim((string) ($_POST['base_url'] ?? '')),
            ];
            $password = (string) ($_POST['db_password'] ?? '');
            if ($password === '' && $configFileExists) {
                $password = (string) ($config['db_password'] ?? '');
            }
            $errors = [];
            if ($old['db_host'] === '') {
                $errors[] = 'Enter the database host. On shared hosting this is often localhost.';
            }
            if (!preg_match('/^\d+$/', $old['db_port']) || (int) $old['db_port'] < 1 || (int) $old['db_port'] > 65535) {
                $errors[] = 'Enter a database port from 1 to 65535. The default is 3306.';
            }
            if (!preg_match('/^[A-Za-z0-9_$-]{1,64}$/', $old['db_name'])) {
                $errors[] = 'The database name may contain only letters, numbers, _, $ and - (up to 64 characters).';
            }
            if ($old['db_user'] === '') {
                $errors[] = 'Enter the database user name.';
            }
            if ($old['base_url'] !== '' && filter_var($old['base_url'], FILTER_VALIDATE_URL) === false) {
                $errors[] = 'The site URL must be a full address such as https://sightline.example.com. Leave it blank if you are not sure.';
            }
            if ($errors) {
                $result = ['ok' => false, 'title' => 'Check the database settings', 'error' => implode(' ', $errors)];
            } else {
                try {
                    if (!is_file($schemaFile)) {
                        throw new RuntimeException('The schema file web/schema.sql is missing from this deployment.');
                    }
                    $appKey = (string) ($config['app_key'] ?? '');
                    if (preg_match('/^[0-9a-f]{64}$/i', $appKey) !== 1) {
                        $appKey = bin2hex(random_bytes(32));
                    }
                    $newConfig = [
                        'db_host' => $old['db_host'],
                        'db_port' => $old['db_port'],
                        'db_name' => $old['db_name'],
                        'db_user' => $old['db_user'],
                        'db_password' => $password,
                        'app_key' => $appKey,
                        'base_url' => $old['base_url'],
                    ];
                    $setupPdo = web_setup_connect($old['db_host'], $old['db_port'], $old['db_name'], $old['db_user'], $password);
                    $statements = web_setup_apply_schema($setupPdo, $schemaFile);
                    web_setup_seed_defaults($setupPdo);
                    $php = web_setup_config_php($newConfig);
                    $written = web_setup_write_config($configFile, $php);
                    if ($written) {
                        $lines = [
                            'Applied ' . $statements . ' schema statements and added the built-in roles, device types and categories.',
                            'Saved the database settings to config/config.php.',
                            'Open Sightline and create the first administrator account.',
                        ];
                    } else {
                        $manualConfig = $php;
                        $lines = [
                            'Applied ' . $statements . ' schema statements and added the built-in roles, device types and categories.',
                            'This server cannot write config/config.php. Create that file with the content below, then open Sightline.',
                        ];
                    }
                    $result = ['ok' => true, 'title' => 'Database ready', 'lines' => $lines];
                } catch (Throwable $e) {
                    $result = ['ok' => false, 'title' => 'Setup failed', 'error' => $e->getMessage()];
                }
            }
        }
    } elseif ($action === 'upgrade') {
        if (!$pdo) {
            $result = ['ok' => false, 'title' => 'Database not reachable', 'error' => $dbError ?: 'The database settings in config/config.php do not connect.'];
        } elseif (!$needsAdmin || !$adminUser) {
            $result = ['ok' => false, 'title' => 'Administrator sign-in required', 'error' => 'Sign in with an administrator account, then run the update again.'];
        } else {
            try {
                $statements = web_setup_apply_schema($pdo, $schemaFile);
                web_setup_seed_defaults($pdo);
                $missingTables = web_setup_missing_tables($pdo, $expectedTables);
                $result = ['ok' => true, 'title' => 'Database updated', 'lines' => [
                    'Applied ' . $statements . ' schema statements. Existing tables and data were kept.',
                    'Missing tables: ' . (count($missingTables) ? implode(', ', $missingTables) : 'none') . '.',
                    'You can close this page and return to Sightline.',
                ]];
            } catch (Throwable $e) {
                $result = ['ok' => false, 'title' => 'Update failed', 'error' => $e->getMessage()];
            }
        }
    }
}

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Database setup · Sightline</title>
<style>
  :root { --bg:#0b1318; --panel:#121d24; --line:#24343d; --ink:#eef3f1; --muted:#9aa9ad; --accent:#c7ee5a; --accent-ink:#16200a; --ok:#b9efc9; --ok-bg:#153324; --err:#ffd1cb; --err-bg:#3b1a17; --warn:#ffe2a8; --warn-bg:#3b2c12; }
  * { box-sizing: border-box; }
  body { margin:0; font-family: system-ui, -apple-system, "Segoe UI", sans-serif; background: radial-gradient(1200px 600px at 20% -10%, #17333d 0%, var(--bg) 60%); color: var(--ink); min-height:100vh; }
  .wrap { max-width: 820px; margin: 0 auto; padding: 36px 18px 56px; }
  .brand { display:flex; align-items:center; gap:10px; margin-bottom: 22px; font-weight: 700; font-size: 18px; letter-spacing: .01em; }
  .brand__mark { width: 30px; height: 30px; border-radius: 9px; background: var(--accent); color: var(--accent-ink); display:grid; place-items:center; font-weight:800; font-size:14px; }
  .card { background: var(--panel); border: 1px solid var(--line); border-radius: 16px; padding: 22px; margin-bottom: 18px; box-shadow: 0 18px 50px rgba(0,0,0,.28); }
  .eyebrow { font-size: 11px; letter-spacing: .12em; text-transform: uppercase; color: var(--accent); font-weight: 700; margin-bottom: 6px; }
  h1 { font-size: 26px; margin: 0 0 8px; line-height: 1.2; }
  h2 { font-size: 17px; margin: 0 0 8px; }
  p { color: var(--muted); line-height: 1.55; margin: 0 0 12px; font-size: 14px; }
  label { display:block; font-size: 12px; font-weight: 650; margin: 0 0 5px; color: #cfdadb; }
  input { width:100%; padding: 10px 12px; border-radius: 10px; border: 1px solid var(--line); background: #0c151a; color: var(--ink); font-size: 14px; outline:none; }
  input:focus { border-color: var(--accent); box-shadow: 0 0 0 3px rgba(199,238,90,.16); }
  .grid { display:grid; grid-template-columns: 1fr 1fr; gap: 14px; }
  .field { margin-bottom: 14px; }
  .hint { font-size: 12px; color: var(--muted); margin-top: 5px; }
  .btn { display:inline-flex; align-items:center; justify-content:center; gap:8px; border:0; border-radius: 10px; padding: 11px 18px; font-weight: 700; font-size: 14px; cursor:pointer; text-decoration:none; }
  .btn--primary { background: var(--accent); color: var(--accent-ink); }
  .btn--ghost { background: transparent; color: var(--ink); border:1px solid var(--line); }
  .row { display:flex; align-items:center; gap: 10px; flex-wrap: wrap; margin-top: 6px; }
  .notice { border-radius: 12px; padding: 13px 15px; font-size: 13.5px; line-height: 1.5; margin-bottom: 16px; border: 1px solid transparent; }
  .notice--ok { background: var(--ok-bg); color: var(--ok); border-color: #245a3c; }
  .notice--err { background: var(--err-bg); color: var(--err); border-color: #6a302a; }
  .notice--warn { background: var(--warn-bg); color: var(--warn); border-color: #5d461d; }
  .notice ul { margin: 8px 0 0; padding-left: 18px; }
  .notice strong { display:block; margin-bottom: 2px; }
  .pill { display:inline-block; padding: 2px 8px; border-radius: 999px; font-size: 11px; font-family: ui-monospace, Menlo, Consolas, monospace; border:1px solid var(--line); color: var(--muted); margin: 2px 4px 2px 0; }
  .pill--missing { color: var(--warn); border-color: #5d461d; background: var(--warn-bg); }
  .pill--ok { color: var(--ok); border-color: #245a3c; background: var(--ok-bg); }
  textarea { width:100%; min-height: 190px; padding: 12px; border-radius: 10px; border: 1px solid var(--line); background:#0c151a; color: var(--ink); font-family: ui-monospace, Menlo, Consolas, monospace; font-size: 12px; line-height: 1.5; }
  code { font-family: ui-monospace, Menlo, Consolas, monospace; font-size: 12.5px; background:#0c151a; border:1px solid var(--line); padding: 1px 5px; border-radius: 5px; }
  .foot { text-align:center; color: var(--muted); font-size: 12px; margin-top: 22px; }
  @media (max-width: 640px) { .grid { grid-template-columns: 1fr; } }
</style>
</head>
<body>
<div class="wrap">
  <div class="brand"><span class="brand__mark">S</span> Sightline</div>

  <div class="card">
    <div class="eyebrow">Database setup</div>
    <h1>Set up the Sightline database</h1>
    <p>Use this page to create the database tables and run upgrades on shared hosting. You do not need command line access. The page applies <code>web/schema.sql</code> and adds the default roles, device types and categories. Existing data stays in place.</p>
  </div>

  <?php if ($result !== null): ?>
    <div class="notice <?= $result['ok'] ? 'notice--ok' : 'notice--err' ?>">
      <strong><?= h((string) $result['title']) ?></strong>
      <?php if (!empty($result['error'])): ?>
        <?= h((string) $result['error']) ?>
      <?php endif; ?>
      <?php if (!empty($result['lines'])): ?>
        <ul>
          <?php foreach ($result['lines'] as $line): ?><li><?= h((string) $line) ?></li><?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </div>
    <?php if ($manualConfig !== null): ?>
      <div class="card">
        <h2>Create config/config.php by hand</h2>
        <p>Open your hosting file manager. Create the folder <code>config</code> in the Sightline folder if it is missing. Create the file <code>config/config.php</code> and paste this content. Keep this file private.</p>
        <textarea readonly onclick="this.select()"><?= h($manualConfig) ?></textarea>
        <div class="row"><a class="btn btn--primary" href="/">Open Sightline</a></div>
      </div>
    <?php elseif ($result['ok']): ?>
      <div class="card">
        <h2>Next step</h2>
        <p>Open Sightline in your browser. If this is a new install, the site asks you to create the first administrator account.</p>
        <div class="row">
          <a class="btn btn--primary" href="/">Open Sightline</a>
          <a class="btn btn--ghost" href="setup.php">Reload setup page</a>
        </div>
      </div>
    <?php endif; ?>
  <?php endif; ?>

  <?php if (!$configured): ?>
    <div class="card">
      <h2>New install: database settings</h2>
      <p>Enter the MySQL or MariaDB details from your hosting control panel. On shared hosting the host is often <code>localhost</code>. If the database already exists in your control panel, enter its name here. Sightline uses that database and creates the tables inside it.</p>
      <form method="post" action="setup.php" autocomplete="off">
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
        <input type="hidden" name="action" value="install">
        <div class="grid">
          <div class="field"><label for="db_host">Database host</label><input id="db_host" name="db_host" value="<?= h($old['db_host']) ?>" placeholder="localhost" required></div>
          <div class="field"><label for="db_port">Database port</label><input id="db_port" name="db_port" value="<?= h($old['db_port']) ?>" inputmode="numeric" placeholder="3306" required></div>
          <div class="field"><label for="db_name">Database name</label><input id="db_name" name="db_name" value="<?= h($old['db_name']) ?>" placeholder="sightline" required></div>
          <div class="field"><label for="db_user">Database user</label><input id="db_user" name="db_user" value="<?= h($old['db_user']) ?>" placeholder="sightline_user" required></div>
          <div class="field"><label for="db_password">Database password</label><input id="db_password" name="db_password" type="password" value="" autocomplete="new-password"><div class="hint">Leave blank only if the database user has no password.</div></div>
          <div class="field"><label for="base_url">Site URL (optional)</label><input id="base_url" name="base_url" value="<?= h($old['base_url']) ?>" placeholder="https://sightline.example.com"></div>
        </div>
        <div class="row"><button class="btn btn--primary" type="submit">Create tables and finish setup</button></div>
        <div class="hint">Sightline generates a private app key and tries to save it in <code>config/config.php</code>. If the server cannot write that file, the page shows the content to paste into the file with your hosting file manager.</div>
      </form>
    </div>
  <?php elseif ($pdo === null): ?>
    <div class="notice notice--err">
      <strong>Sightline cannot connect to the database</strong>
      The database settings in <code>config/config.php</code> did not connect. Check the host, port, database name, user and password in that file with your hosting file manager and reload this page. Error: <?= h((string) $dbError) ?>
    </div>
  <?php elseif ($userCount === 0): ?>
    <div class="card">
      <h2>Finish setup for this database</h2>
      <p>The database connects, but it has no user accounts yet. Check the settings below, then create the tables. Sightline keeps the existing app key.</p>
      <form method="post" action="setup.php" autocomplete="off">
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
        <input type="hidden" name="action" value="install">
        <div class="grid">
          <div class="field"><label for="db_host">Database host</label><input id="db_host" name="db_host" value="<?= h($old['db_host']) ?>" required></div>
          <div class="field"><label for="db_port">Database port</label><input id="db_port" name="db_port" value="<?= h($old['db_port']) ?>" inputmode="numeric" required></div>
          <div class="field"><label for="db_name">Database name</label><input id="db_name" name="db_name" value="<?= h($old['db_name']) ?>" required></div>
          <div class="field"><label for="db_user">Database user</label><input id="db_user" name="db_user" value="<?= h($old['db_user']) ?>" required></div>
          <div class="field"><label for="db_password">Database password</label><input id="db_password" name="db_password" type="password" value="" autocomplete="new-password"><div class="hint">Leave blank to keep the saved password.</div></div>
          <div class="field"><label for="base_url">Site URL (optional)</label><input id="base_url" name="base_url" value="<?= h($old['base_url']) ?>" placeholder="https://sightline.example.com"></div>
        </div>
        <div class="row"><button class="btn btn--primary" type="submit">Finish database setup</button></div>
      </form>
    </div>
  <?php elseif (!$adminUser): ?>
    <div class="card">
      <h2>Administrator sign in</h2>
      <p>This database already has user accounts. Sign in with an account that has the Administrator role to see database status and run schema updates.</p>
      <div id="login-error" class="notice notice--err" style="display:none"></div>
      <form id="setup-login" autocomplete="on">
        <div class="grid">
          <div class="field"><label for="login-email">Email address</label><input id="login-email" type="text" autocomplete="username" required></div>
          <div class="field"><label for="login-password">Password</label><input id="login-password" type="password" autocomplete="current-password" required></div>
        </div>
        <div class="row"><button class="btn btn--primary" type="submit">Sign in</button></div>
      </form>
      <div class="hint">If the sign-in fails because a new table is missing, you can still use the command line script on a server with shell access, or ask your host to run it for you.</div>
    </div>
    <script>
      document.getElementById('setup-login').addEventListener('submit', async function (event) {
        event.preventDefault();
        const box = document.getElementById('login-error');
        box.style.display = 'none';
        const res = await fetch('/api/auth/login', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ username: document.getElementById('login-email').value.trim(), password: document.getElementById('login-password').value })
        });
        let data = null;
        try { data = await res.json(); } catch (e) { data = null; }
        if (res.ok) { location.reload(); return; }
        box.textContent = (data && data.error) ? data.error : 'Sign in failed. Check the email address and password.';
        box.style.display = 'block';
      });
    </script>
  <?php else: ?>
    <div class="card">
      <h2>Database status</h2>
      <p>Signed in as <strong><?= h((string) ($adminUser['username'] ?? '')) ?></strong>. The database connects.</p>
      <p>
        Tables expected: <strong><?= count($expectedTables) ?></strong>.
        <?php if (count($missingTables) === 0): ?>
          <span class="pill pill--ok">All tables are present</span>
        <?php else: ?>
          Missing tables:
          <?php foreach ($missingTables as $table): ?><span class="pill pill--missing"><?= h((string) $table) ?></span><?php endforeach; ?>
        <?php endif; ?>
      </p>
      <p>Select <strong>Update database</strong> to apply the latest schema and default seed rows. This adds missing tables only and keeps all existing data. Run it after each Sightline update that adds new features.</p>
      <form method="post" action="setup.php">
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
        <input type="hidden" name="action" value="upgrade">
        <div class="row">
          <button class="btn btn--primary" type="submit">Update database</button>
          <a class="btn btn--ghost" href="/">Back to Sightline</a>
        </div>
      </form>
    </div>
  <?php endif; ?>

  <?php if ($configured && $pdo !== null): ?>
    <div class="card">
      <h2>Database connection</h2>
      <p>Connected to database <code><?= h((string) $config['db_name']) ?></code> on <code><?= h((string) $config['db_host']) ?>:<?= h((string) $config['db_port']) ?></code>. Settings come from <code>config/config.php</code> or server environment variables.</p>
    </div>
  <?php endif; ?>

  <div class="foot">Sightline database setup page · <a href="update.php">Update from GitHub</a> · Keep <code>setup.php</code> private or remove it after setup if you do not need future upgrades.</div>
</div>
</body>
</html>
