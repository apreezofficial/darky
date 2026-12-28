<?php
declare(strict_types=1);

namespace Darky\Tests;

use Darky\Config;
use Darky\Http\App;
use Darky\Http\RateLimiter;
use Darky\Vault;
use PHPUnit\Framework\TestCase;
use Pillow\Crypto;

final class Utf8InputTest extends TestCase
{
    private string $dir;
    private string $key;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/darky-utf8-' . bin2hex(random_bytes(6));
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

    public function testDropFieldsAreCutOnCharacterBoundariesAndBadBytesDoNotCrash(): void
    {
        $session = ['_csrf' => str_repeat('c', 64)];
        $response = $this->app()->handle('POST', '/', ['action' => 'drop'], [
            '_csrf' => $session['_csrf'],
            'handle' => str_repeat('a', 31) . '😀',
            'subject' => "bad \xFF byte",
            'message' => str_repeat('a', 3999) . 'é',
        ], [], $session);

        $this->assertSame(303, $response->status);
        $drop = (new Vault($this->dir))->loadDrops($this->key)[0];
        $this->assertSame(str_repeat('a', 31), $drop->handle);
        $this->assertSame("bad \u{FFFD} byte", $drop->subject);
        $this->assertSame(str_repeat('a', 3999), $drop->message);
    }
}
