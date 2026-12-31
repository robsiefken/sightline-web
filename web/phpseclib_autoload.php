<?php
// Minimal autoloader for the bundled phpseclib 3 library in vendor/phpseclib (MIT license).
// The PHP site has no Composer dependency. Used for SSH inventory scans.

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    $prefix = 'phpseclib3\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = dirname(__DIR__) . '/vendor/phpseclib/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});
