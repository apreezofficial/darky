<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Darky\Config;
use Darky\Http\App;
use Darky\Http\RateLimiter;
use Darky\Http\SessionKeyBox;
use Darky\Vault;
use Pillow\Crypto;

$rootDir = dirname(__DIR__);
$config = Config::load($rootDir);
$vault = new Vault($config->vaultDir);
$rateLimiter = new RateLimiter(sys_get_temp_dir());
$app = new App($config, $vault, $rateLimiter);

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

$cookieSecret = $_COOKIE[SessionKeyBox::COOKIE] ?? '';
$cookieSecret = is_string($cookieSecret) ? $cookieSecret : '';
$session = SessionKeyBox::open($_SESSION, $cookieSecret);
$uriPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$path = is_string($uriPath) && $uriPath !== '' ? $uriPath : '/';
$deviceToken = $_COOKIE['darky_dev'] ?? '';
$isTrustedDevice = is_string($deviceToken) && $rateLimiter->isTrustedDevice($deviceToken);
$clientId = $isTrustedDevice
    ? 'device:' . $deviceToken
    : (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');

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

// The session file only ever holds the encrypted key; its secret goes to the browser.
if (isset($session['darky_key'])) {
    if ($shouldRegenerate || !SessionKeyBox::isValidSecret($cookieSecret)) {
        $cookieSecret = Crypto::keyToHex(Crypto::generateKey());
        setcookie(SessionKeyBox::COOKIE, $cookieSecret, ['path' => '/', 'httponly' => true, 'samesite' => 'Strict']);
    }
    $session = SessionKeyBox::seal($session, $cookieSecret);
    if ($shouldRegenerate && !$isTrustedDevice) {
        setcookie('darky_dev', $rateLimiter->trustDevice(), ['expires' => time() + 30 * 86400, 'path' => '/', 'httponly' => true, 'samesite' => 'Strict']);
    }
} elseif ($cookieSecret !== '') {
    setcookie(SessionKeyBox::COOKIE, '', ['expires' => 1, 'path' => '/', 'httponly' => true, 'samesite' => 'Strict']);
}
$_SESSION = $session;

if ($shouldRegenerate && session_status() === PHP_SESSION_ACTIVE) {
    session_regenerate_id(true);
}

$response->send();
