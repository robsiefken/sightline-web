<?php
// Shared check for public pages that need files in the ../web folder.

declare(strict_types=1);

function sightline_check_web_files(array $requiredFiles): void
{
    $missing = [];
    foreach ($requiredFiles as $file) {
        if (!is_file(__DIR__ . '/../web/' . $file)) {
            $missing[] = 'web/' . $file;
        }
    }
    if (!$missing) {
        return;
    }

    http_response_code(500);
    $missingText = htmlspecialchars(implode(', ', $missing), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    echo <<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Sightline: folder layout error</title>
<style>body{margin:0;padding:32px;font-family:system-ui,-apple-system,"Segoe UI",sans-serif;background:#0b1318;color:#eef3f1;line-height:1.6}main{max-width:720px;margin:0 auto;background:#121d24;border:1px solid #24343d;border-radius:14px;padding:24px}h1{margin:0 0 12px;font-size:24px}p{margin:0 0 12px;color:#cfdadb}code,pre{font-family:ui-monospace,Menlo,Consolas,monospace;background:#0c151a;border:1px solid #24343d;border-radius:6px}code{padding:1px 5px}pre{padding:12px;overflow:auto}</style>
</head>
<body>
<main>
<h1>Sightline cannot start</h1>
<p>This page cannot find required files in the <code>web</code> folder.</p>
<p><strong>Missing files:</strong> <code>{$missingText}</code></p>
<p>This usually means only the files inside <code>public</code> were uploaded, or the site document root points to the wrong folder. Upload the complete <code>sightline-web</code> folder. Keep <code>setup.php</code> and <code>update.php</code> in <code>sightline-web/public</code>, and point the site document root to <code>sightline-web/public</code>.</p>
<pre>sightline-web/
  public/
    setup.php
    index.php
    update.php
  web/
    bootstrap.php
    setup_web.php
    updater.php
    schema.sql</pre>
</main>
</body>
</html>
HTML;
    exit;
}
