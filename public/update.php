<?php
// Browser page that updates the PHP site directly from GitHub. No download is needed.
// Open https://your-site/update.php in a browser and sign in as an administrator.
// The page downloads the latest branch archive on the server, replaces app files,
// keeps config/ and logs/ in place, and applies database schema updates.

declare(strict_types=1);

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Cache-Control: no-store');
header('Content-Type: text/html; charset=utf-8');

require_once __DIR__ . '/web-files-check.php';
sightline_check_php_version();
sightline_check_web_files(['bootstrap.php', 'setup_web.php', 'updater.php', 'schema.sql']);

require_once __DIR__ . '/../web/bootstrap.php';
require_once __DIR__ . '/../web/setup_web.php';
require_once __DIR__ . '/../web/updater.php';

session_name('sightline_setup');
if (session_status() !== PHP_SESSION_ACTIVE) {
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
$pdo = null;
$dbError = null;
try {
    $pdo = db();
} catch (Throwable $e) {
    $dbError = $e->getMessage();
}

$adminUser = null;
if ($pdo) {
    try {
        $candidate = current_user();
        if ($candidate && in_array('users.manage', $candidate['permissions'] ?? [], true)) {
            $adminUser = $candidate;
        }
    } catch (Throwable $e) {
        $adminUser = null;
    }
}

$result = null;
$latest = null;
$latestError = null;
$state = null;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    $postedCsrf = (string) ($_POST['csrf'] ?? '');
    if (!hash_equals($csrf, $postedCsrf)) {
        $result = ['ok' => false, 'title' => 'Request expired', 'error' => 'Reload this page and try again.'];
    } elseif ($action === 'update') {
        if (!$adminUser) {
            $result = ['ok' => false, 'title' => 'Administrator sign-in required', 'error' => 'Sign in with an administrator account, then try the update again.'];
        } elseif (!$pdo) {
            $result = ['ok' => false, 'title' => 'Database not reachable', 'error' => $dbError ?: 'Sightline cannot connect to the database.'];
        } else {
            try {
                $run = web_update_run($pdo, $root);
                $result = ['ok' => true, 'title' => 'Update complete', 'run' => $run];
            } catch (Throwable $e) {
                $result = ['ok' => false, 'title' => 'Update failed', 'error' => $e->getMessage()];
            }
        }
    }
}

if ($pdo && $adminUser) {
    $state = web_update_state();
    if ($result !== null && ($result['ok'] ?? false) && is_array($result['run'] ?? null)) {
        $run = $result['run'];
        $latest = [
            'sha' => $run['sha'], 'shortSha' => $run['shortSha'], 'message' => $run['message'],
            'committedAt' => $run['committedAt'], 'url' => $run['url'],
        ];
        $state = ['sha' => $run['sha'], 'shortSha' => $run['shortSha'], 'version' => $run['version'], 'updatedAt' => $run['updatedAt']];
    } else {
        try {
            $latest = web_update_latest(isset($_GET['check']), 8);
        } catch (Throwable $e) {
            $latestError = $e->getMessage();
        }
    }
}

$upToDate = $latest !== null && is_array($state) && ($state['sha'] ?? '') !== '' && ($state['sha'] ?? '') === ($latest['sha'] ?? '');
$repo = web_update_repo();
$branch = web_update_branch();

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
<title>Update Sightline · GitHub</title>
<style>
  :root { --bg:#0b1318; --panel:#121d24; --line:#24343d; --ink:#eef3f1; --muted:#9aa9ad; --accent:#c7ee5a; --accent-ink:#16200a; --ok:#b9efc9; --ok-bg:#153324; --err:#ffd1cb; --err-bg:#3b1a17; --warn:#ffe2a8; --warn-bg:#3b2c12; --info:#cfe6ff; --info-bg:#142b3a; }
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
  .notice--info { background: var(--info-bg); color: var(--info); border-color: #274b63; }
  .notice ul { margin: 8px 0 0; padding-left: 18px; }
  .notice strong { display:block; margin-bottom: 2px; }
  .meta { display:grid; grid-template-columns: 150px 1fr; gap: 7px 12px; font-size: 13.5px; margin: 8px 0 4px; }
  .meta dt { color: var(--muted); }
  .meta dd { margin: 0; word-break: break-word; }
  code { font-family: ui-monospace, Menlo, Consolas, monospace; font-size: 12.5px; background:#0c151a; border:1px solid var(--line); padding: 1px 5px; border-radius: 5px; }
  a { color: var(--accent); }
  .foot { text-align:center; color: var(--muted); font-size: 12px; margin-top: 22px; }
  @media (max-width: 640px) { .grid { grid-template-columns: 1fr; } .meta { grid-template-columns: 1fr; gap: 2px; } .meta dd { margin-bottom: 8px; } }
</style>
</head>
<body>
<div class="wrap">
  <div class="brand"><span class="brand__mark">S</span> Sightline</div>

  <div class="card">
    <div class="eyebrow">Update from GitHub</div>
    <h1>Update Sightline directly from GitHub</h1>
    <p>This page gets the latest files from <code><?= h($repo) ?></code> branch <code><?= h($branch) ?></code> on the server. You do not need to download a file or use a command line. The update keeps <code>config/config.php</code> and <code>logs/</code>, replaces the app files and applies database schema changes without removing data.</p>
  </div>

  <?php if ($pdo === null): ?>
    <div class="notice notice--err">
      <strong>Database not reachable</strong>
      <?= h((string) ($dbError ?: 'Sightline is not set up yet.')) ?>
      Open <a href="setup.php">setup.php</a> to set up the database first.
    </div>
  <?php elseif (!$adminUser): ?>
    <div class="card">
      <h2>Administrator sign in</h2>
      <p>Sign in with an account that has the Administrator role to update Sightline.</p>
      <div id="login-error" class="notice notice--err" style="display:none"></div>
      <form id="update-login" autocomplete="on">
        <div class="grid">
          <div class="field"><label for="login-email">Email address</label><input id="login-email" type="text" autocomplete="username" required></div>
          <div class="field"><label for="login-password">Password</label><input id="login-password" type="password" autocomplete="current-password" required></div>
        </div>
        <div class="row"><button class="btn btn--primary" type="submit">Sign in</button></div>
      </form>
      <div class="hint">Other accounts cannot update the site. Ask an administrator to sign in.</div>
    </div>
    <script>
      document.getElementById('update-login').addEventListener('submit', async function (event) {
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
    <?php if ($result !== null): ?>
      <div class="notice <?= $result['ok'] ? 'notice--ok' : 'notice--err' ?>">
        <strong><?= h((string) $result['title']) ?></strong>
        <?php if (!empty($result['error'])): ?>
          <?= h((string) $result['error']) ?>
        <?php elseif (!empty($result['run'])): $run = $result['run']; ?>
          <ul>
            <li>Installed commit <code><?= h((string) $run['shortSha']) ?></code><?= $run['version'] ? ' (version ' . h((string) $run['version']) . ')' : '' ?> from branch <code><?= h($branch) ?></code>.</li>
            <li>Replaced or added <?= (int) $run['files'] ?> app files.</li>
            <li>Applied <?= (int) $run['schemaStatements'] ?> database schema statements. Existing data was kept.</li>
          </ul>
          <p style="margin-top:10px; color:inherit">Select <strong>Reload Sightline</strong> to open the new version.</p>
        <?php endif; ?>
      </div>
      <?php if (($result['ok'] ?? false) && !empty($result['run'])): ?>
        <div class="card">
          <div class="row">
            <a class="btn btn--primary" href="/">Reload Sightline</a>
            <a class="btn btn--ghost" href="update.php">Open update page again</a>
          </div>
        </div>
      <?php endif; ?>
    <?php endif; ?>

    <?php if ($latestError !== null): ?>
      <div class="notice notice--warn">
        <strong>Could not check GitHub</strong>
        <?= h($latestError) ?>
        <a href="update.php?check=1">Try again</a>
      </div>
    <?php endif; ?>

    <div class="card">
      <h2>Version status</h2>
      <dl class="meta">
        <dt>Installed version</dt><dd><strong><?= h(SIGHTLINE_VERSION) ?></strong></dd>
        <dt>Installed from GitHub</dt>
        <dd>
          <?php if (is_array($state) && !empty($state['sha'])): ?>
            <code><?= h((string) ($state['shortSha'] ?? substr((string) $state['sha'], 0, 7))) ?></code>
            <?php if (!empty($state['updatedAt'])): ?> · <?= h((string) $state['updatedAt']) ?><?php endif; ?>
          <?php else: ?>
            Not recorded yet. Run an update to record the installed commit.
          <?php endif; ?>
        </dd>
        <dt>Latest on GitHub</dt>
        <dd>
          <?php if ($latest !== null): ?>
            <code><?= h((string) $latest['shortSha']) ?></code>
            <?php if (!empty($latest['message'])): ?> · <?= h((string) $latest['message']) ?><?php endif; ?>
            <?php if (!empty($latest['committedAt'])): ?> · <?= h((string) $latest['committedAt']) ?><?php endif; ?>
            <br><a href="<?= h((string) $latest['url']) ?>" target="_blank" rel="noreferrer">View commit on GitHub</a>
          <?php else: ?>
            Not checked.
          <?php endif; ?>
        </dd>
      </dl>

      <?php if ($latest !== null): ?>
        <?php if ($upToDate): ?>
          <div class="notice notice--ok" style="margin-top:14px">
            <strong>You have the latest version from GitHub</strong>
            The installed commit matches branch <code><?= h($branch) ?></code>. Select <strong>Check and update again</strong> to check GitHub and replace the app files with the same version. This can repair changed files.
          </div>
          <form method="post" action="update.php" onsubmit="return confirm('Update Sightline now? The server will download the latest files from GitHub and apply database changes.')">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
            <input type="hidden" name="action" value="update">
            <div class="row">
              <button class="btn btn--ghost" type="submit">Check and update again</button>
              <a class="btn btn--ghost" href="/">Back to Sightline</a>
            </div>
          </form>
        <?php else: ?>
          <div class="notice notice--info" style="margin-top:14px">
            <strong><?= is_array($state) && !empty($state['sha']) ? 'A newer version is on GitHub' : 'Update available on GitHub' ?></strong>
            Select <strong>Update now</strong> to install commit <code><?= h((string) $latest['shortSha']) ?></code> directly on the server. Do not close this page while the update runs.
          </div>
          <form method="post" action="update.php" onsubmit="return confirm('Update Sightline now? The server will download the latest files from GitHub and apply database changes.')">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
            <input type="hidden" name="action" value="update">
            <div class="row">
              <button class="btn btn--primary" type="submit">Update now</button>
              <a class="btn btn--ghost" href="update.php?check=1">Check again</a>
              <a class="btn btn--ghost" href="/">Back to Sightline</a>
            </div>
          </form>
        <?php endif; ?>
      <?php else: ?>
        <div class="row" style="margin-top:10px"><a class="btn btn--ghost" href="update.php?check=1">Check again</a></div>
      <?php endif; ?>
    </div>

    <div class="card">
      <h2>What the update does</h2>
      <p>It downloads the latest <code><?= h($branch) ?></code> archive of <code><?= h($repo) ?></code> from GitHub on the server. It backs up the files it replaces, so if a step fails it can restore the old files. It never changes <code>config/config.php</code> or your logs. It runs the database schema and adds default rows when they are missing.</p>
      <p class="hint">The app folder must be writable by PHP, and PHP needs the curl extension plus either ZipArchive or zlib. If the update fails with a permission error, check the folder owner and file permissions in your hosting control panel. Keep this page private because it can change site files.</p>
    </div>
  <?php endif; ?>

  <div class="foot">Sightline update page · <a href="setup.php">Database setup</a> · <a href="/">Open Sightline</a></div>
</div>
</body>
</html>
