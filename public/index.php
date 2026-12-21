<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Darky\Config;
use Darky\Http\App;
use Darky\Vault;

$rootDir = dirname(__DIR__);
$config = Config::load($rootDir);
$vault = new Vault($config->vaultDir);
$app = new App($config, $vault);

@header_remove('X-Powered-By');

// Start a hardened session when gate mode is active or for CSRF/inspector protection.
if (session_status() === PHP_SESSION_NONE) {
    session_cache_limiter('');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    ini_set('session.use_strict_mode', '1');
    session_name('darky_sid');
    session_start();
}

$session = $_SESSION;
$uriPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$path = is_string($uriPath) && $uriPath !== '' ? $uriPath : '/';
$clientId = (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');

$response = $app->handle(
    method: (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
    path: $path,
    query: $_GET,
    post: $_POST,
    files: $_FILES,
    session: $session,
    clientId: $clientId,
);

$shouldRegenerate = !empty($session['_regenerate']);
unset($session['_regenerate']);
$_SESSION = $session;

if ($shouldRegenerate && session_status() === PHP_SESSION_ACTIVE) {
    session_regenerate_id(true);
}

$response->send();
