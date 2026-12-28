<?php
declare(strict_types=1);

namespace Darky\Tests;

use Darky\Config;
use Darky\Http\App;
use Darky\Http\RateLimiter;
use Darky\Vault;
use PHPUnit\Framework\TestCase;
use Pillow\Crypto;

final class ImageLimitTest extends TestCase
{
    private string $dir;
    private string $key;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/darky-limit-' . bin2hex(random_bytes(6));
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

    private function inspect(string $file): \Darky\Http\Response
    {
        $session = ['_csrf' => str_repeat('c', 64)];
        return $this->app(true)->handle('POST', '/inspect', [], ['_csrf' => $session['_csrf']], [
            'png' => ['error' => UPLOAD_ERR_OK, 'size' => filesize($file), 'tmp_name' => $file],
        ], $session);
    }

    public function testInspectorRejectsHugeDimensionsBeforeDecoding(): void
    {
        // Only the header is needed: the size check must run before the image is decoded.
        $ihdr = 'IHDR' . pack('NNCCCCC', 20000, 20000, 8, 2, 0, 0, 0);
        $huge = $this->dir . '/huge.png';
        file_put_contents($huge, "\x89PNG\r\n\x1a\n" . pack('N', 13) . $ihdr . pack('N', crc32($ihdr)));
        $response = $this->inspect($huge);
        $this->assertSame(400, $response->status);
        $this->assertStringContainsString('16 megapixels', $response->body);

        $normal = $this->dir . '/normal.png';
        imagepng(imagecreatetruecolor(100, 100), $normal);
        $this->assertSame(200, $this->inspect($normal)->status);
    }
}
