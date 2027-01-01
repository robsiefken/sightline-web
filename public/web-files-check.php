<?php
// Shared startup checks and error page for public pages.

declare(strict_types=1);

function sightline_error_page(string $title, string $heading, string $body): void
{
    http_response_code(500);
    echo <<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{$title}</title>
<style>body{margin:0;padding:32px;font-family:system-ui,-apple-system,"Segoe UI",sans-serif;background:#0b1318;color:#eef3f1;line-height:1.6}main{max-width:720px;margin:0 auto;background:#121d24;border:1px solid #24343d;border-radius:14px;padding:24px}h1{margin:0 0 12px;font-size:24px}p{margin:0 0 12px;color:#cfdadb}code,pre{font-family:ui-monospace,Menlo,Consolas,monospace;background:#0c151a;border:1px solid #24343d;border-radius:6px}code{padding:1px 5px}pre{padding:12px;overflow:auto}</style>
</head>
<body>
<main>
<h1>{$heading}</h1>
{$body}
</main>
</body>
</html>
HTML;
    exit;
}

function sightline_check_php_version(int $versionId = PHP_VERSION_ID, string $version = PHP_VERSION): void
{
    if ($versionId >= 80100) {
        return;
    }

    $currentVersion = htmlspecialchars($version, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $body = <<<HTML
<p>This server is running PHP <code>{$currentVersion}</code>.</p>
<p>Sightline needs PHP 8.1 or newer. Ask your hosting provider or open MultiPHP Manager in cPanel and set this domain to PHP 8.1 or newer. Then reload this page.</p>
HTML;
    sightline_error_page('Sightline: PHP version error', 'Sightline needs PHP 8.1 or newer', $body);
}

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

    $missingText = htmlspecialchars(implode(', ', $missing), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $body = <<<HTML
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
HTML;
    sightline_error_page('Sightline: folder layout error', 'Sightline cannot start', $body);
}
