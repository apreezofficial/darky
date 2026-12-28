<?php
declare(strict_types=1);

namespace Darky\Tests;

use Darky\Config;
use Darky\Http\App;
use Darky\Http\RateLimiter;
use Darky\Vault;
use PHPUnit\Framework\TestCase;
use Pillow\Crypto;

final class DamagedCarrierTest extends TestCase
{
    private string $dir;
    private string $key;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/darky-damaged-' . bin2hex(random_bytes(6));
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

    public function testOneDamagedFileDoesNotTakeDownTheSiteButAWrongKeyStillFails(): void
    {
        $log = ini_set('error_log', $this->dir . '/log.txt');
        try {
            $vault = new Vault($this->dir);
            $good = $vault->packDrop('a', 'Good drop', 'c', false, $this->key);
            mkdir($this->dir . '/other');
            $other = (new Vault($this->dir . '/other'))->packDrop('a', 'Other key', 'c', false, Crypto::generateKey());
            rename($other['path'], $this->dir . '/drops/other.png');
            rmdir($this->dir . '/other/drops');
            file_put_contents($this->dir . '/drops/broken.png', substr((string) file_get_contents($good['path']), 0, 200));
            file_put_contents($this->dir . '/identity.png', 'junk');
            file_put_contents($this->dir . '/broken-page.png', 'junk');

            $session = [];
            $home = $this->app()->handle('GET', '/', session: $session);
            $this->assertSame(200, $home->status);
            $this->assertStringContainsString('Good drop', $home->body);
            $this->assertStringContainsString('broken.png', (string) file_get_contents($this->dir . '/log.txt'));

            $this->expectException(\RuntimeException::class);
            $vault->loadDrops(Crypto::generateKey());
        } finally {
            ini_set('error_log', (string) $log);
        }
    }
}
