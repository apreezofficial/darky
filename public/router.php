<?php
declare(strict_types=1);

$uriPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$path = is_string($uriPath) ? $uriPath : '/';

// Serve only safe static assets directly from public/assets/
if (str_starts_with($path, '/assets/')) {
    $file = __DIR__ . $path;
    $real = realpath($file);
    $assetsRoot = realpath(__DIR__ . '/assets');
    if ($real !== false && $assetsRoot !== false && str_starts_with($real, $assetsRoot . DIRECTORY_SEPARATOR) && is_file($real)) {
        return false;
    }
}

require __DIR__ . '/index.php';
