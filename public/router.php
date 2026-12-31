<?php
// Router for the PHP built-in web server:
//   php -S 0.0.0.0:8080 -t public public/router.php
// Existing static files are served directly; everything else goes to index.php.

declare(strict_types=1);

$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
$file = __DIR__ . $path;
if ($path !== '/' && is_file($file)) {
    return false;
}
require __DIR__ . '/index.php';
