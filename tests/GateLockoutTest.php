<?php
declare(strict_types=1);

namespace Darky\Tests;

use Darky\Config;
use Darky\Http\App;
use Darky\Http\RateLimiter;
use Darky\Vault;
use PHPUnit\Framework\TestCase;
use Pillow\Crypto;

final class GateLockoutTest extends TestCase
{
    private string $dir;
    private string $key;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/darky-lockout-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0755, true);
        $this->key = Crypto::generateKey();
    }

    protected function tearDown(): void
    {
        foreach (array_merge(glob($this->dir . '/*/*') ?: [], glob($this->dir . '/*') ?: []) as $path) {
            is_dir($path) ? rmdir($path) : unlink($path);
        }
        rmdir($this->dir);
    }

    private function app(bool $gate = false): App
    {
        return new App(new Config(
            rootDir: $this->dir,
            siteName: 'T',
            tagline: 'T',
            onionAddress: 't.onion',
            keyHex: $gate ? '' : Crypto::keyToHex($this->key),
            gateEnabled: $gate,
            vaultDir: $this->dir,
            showCarriers: true,
        ), new Vault($this->dir), new RateLimiter($this->dir, 2, 60));
    }

    private function unlock(string $secret, string $client): int
    {
        $session = ['_csrf' => str_repeat('c', 64)];
        return $this->app(true)->handle('POST', '/', ['action' => 'unlock'], ['_csrf' => $session['_csrf'], 'key' => $secret], [], $session, $client)->status;
    }

    public function testStrangersCannotLockOutTheOwner(): void
    {
        $vault = new Vault($this->dir);
        $vault->packAuthKey($this->key, 'owner-passphrase');
        $vault->packDrop('a', 'b', 'c', false, $this->key);

        $limiter = new RateLimiter($this->dir);
        $token = $limiter->trustDevice();
        $this->assertTrue($limiter->isTrustedDevice($token));
        $this->assertFalse($limiter->isTrustedDevice(str_repeat('0', 64)));
        $this->assertFalse($limiter->isTrustedDevice('../x'));

        $this->assertSame(403, $this->unlock('wrong-1', '127.0.0.1'));
        $this->assertSame(403, $this->unlock('wrong-2', '127.0.0.1'));
        $this->assertSame(429, $this->unlock('owner-passphrase', '127.0.0.1'));

        $this->assertSame(303, $this->unlock('owner-passphrase', 'device:' . $token));
        $this->assertSame(403, $this->unlock(Crypto::keyToHex(Crypto::generateKey()), '127.0.0.1'));
        $this->assertSame(303, $this->unlock(Crypto::keyToHex($this->key), '127.0.0.1'));
    }
}
