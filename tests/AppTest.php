<?php
declare(strict_types=1);

namespace Darky\Tests;

use Darky\Config;
use Darky\Http\App;
use Darky\Models\Listing;
use Darky\Models\Notice;
use Darky\Models\Page;
use Darky\Models\SiteIdentity;
use Darky\Vault;
use PHPUnit\Framework\TestCase;
use Pillow\Crypto;

final class AppTest extends TestCase
{
    private string $tempDir;
    private string $vaultDir;
    private string $hexKey;
    private string $binaryKey;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/darky-app-test-' . bin2hex(random_bytes(6));
        $this->vaultDir = $this->tempDir . '/vault';
        mkdir($this->vaultDir, 0755, true);

        $this->binaryKey = Crypto::generateKey();
        $this->hexKey = Crypto::keyToHex($this->binaryKey);

        $vault = new Vault($this->vaultDir);
        $vault->packIdentity(
            new SiteIdentity(
                onionAddress: 'testnodev3.onion',
                pgpFingerprint: 'ABCD 1234',
                pgpPublicKey: '-----BEGIN PGP PUBLIC KEY BLOCK-----',
                canaryDate: '2026-12-19',
                canaryStatement: 'Canary active.',
                mirrors: [['label' => 'PRIMARY', 'onion' => 'testnodev3.onion', 'status' => 'PRIMARY', 'note' => 'Main']],
            ),
            $this->binaryKey
        );

        $vault->packPage(
            new Page(
                slug: 'welcome',
                title: 'Welcome Node',
                summary: 'Pixel summary',
                order: 1,
                publishedAt: '2026-12-19',
                tags: ['tor'],
                body: "## Inside Pixels\n\nEncrypted message.",
            ),
            $this->binaryKey
        );

        $db = $vault->db($this->binaryKey);
        $db->listings()->save(new Listing('svc-alpha', 'Alpha Service', 'service', 'alpha.onion', 'Service description', status: 'VERIFIED', featured: true));
        $db->notices()->save(new Notice('launch-msg', 'Node Bulletin', 'INFO', 'Pixel database operational', pinned: true));
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempDir);
    }

    public function testOnionStarterRoutesDirectoryAndDropsWorkflow(): void
    {
        $config = new Config(
            rootDir: $this->tempDir,
            siteName: 'TEST DARKY',
            tagline: 'Tagline',
            onionAddress: 'fallback.onion',
            keyHex: $this->hexKey,
            gateEnabled: false,
            vaultDir: $this->vaultDir,
            showCarriers: true,
        );
        $vault = new Vault($this->vaultDir);
        $app = new App($config, $vault);
        $session = [];

        $index = $app->handle('GET', '/', session: $session);
        $this->assertSame(200, $index->status);
        $this->assertArrayHasKey('Content-Security-Policy', $index->headers);
        $this->assertSame('nosniff', $index->headers['X-Content-Type-Options']);
        $this->assertSame('DENY', $index->headers['X-Frame-Options']);
        $this->assertSame('no-referrer', $index->headers['Referrer-Policy']);
        $this->assertStringContainsString('Welcome Node', $index->body);
        $this->assertStringContainsString('Node Bulletin', $index->body);
        $this->assertStringContainsString('testnodev3.onion', $index->body);
        $this->assertStringContainsString('Canary active.', $index->body);

        $directory = $app->handle('GET', '/', query: ['directory' => '1'], session: $session);
        $this->assertSame(200, $directory->status);
        $this->assertStringContainsString('Alpha Service', $directory->body);

        $listingCarrier = $app->handle('GET', '/', query: ['model_carrier' => 'listings', 'id' => 'svc-alpha'], session: $session);
        $this->assertSame(200, $listingCarrier->status);
        $this->assertSame('image/png', $listingCarrier->headers['Content-Type']);

        $pgp = $app->handle('GET', '/', query: ['pgp' => '1'], session: $session);
        $this->assertSame(200, $pgp->status);
        $this->assertStringContainsString('ABCD 1234', $pgp->body);

        $mirrors = $app->handle('GET', '/', query: ['mirrors' => '1'], session: $session);
        $this->assertSame(200, $mirrors->status);
        $this->assertStringContainsString('testnodev3.onion', $mirrors->body);

        $idCarrier = $app->handle('GET', '/', query: ['carrier_identity' => '1'], session: $session);
        $this->assertSame(200, $idCarrier->status);
        $this->assertSame('image/png', $idCarrier->headers['Content-Type']);

        // Submit public board drop and private operator drop
        $csrf = $session['_csrf'];
        $postBoard = $app->handle(
            'POST',
            '/',
            query: ['action' => 'drop'],
            post: [
                '_csrf' => $csrf,
                'handle' => 'cipher',
                'subject' => 'Board Hello',
                'visibility' => 'board',
                'message' => 'Stored in PNG pixels!',
            ],
            session: $session,
        );
        $this->assertSame(303, $postBoard->status);

        $postPrivate = $app->handle(
            'POST',
            '/',
            query: ['action' => 'drop'],
            post: [
                '_csrf' => $csrf,
                'handle' => 'source',
                'subject' => 'Hidden Tip',
                'visibility' => 'private',
                'message' => 'Secret operator tip',
            ],
            session: $session,
        );
        $this->assertSame(303, $postPrivate->status);

        $dropsPage = $app->handle('GET', '/', query: ['drops' => '1'], session: $session);
        $this->assertSame(200, $dropsPage->status);
        $this->assertStringContainsString('Board Hello', $dropsPage->body);
        $this->assertStringNotContainsString('Secret operator tip', $dropsPage->body);

        $allDrops = $vault->loadDrops($this->binaryKey, includePrivate: true);
        $this->assertCount(2, $allDrops);
    }

    public function testGateModeBlocksUntilValidKeySubmitted(): void
    {
        $config = new Config(
            rootDir: $this->tempDir,
            siteName: 'GATED DARKY',
            tagline: 'Tagline',
            onionAddress: 'gated.onion',
            keyHex: '',
            gateEnabled: true,
            vaultDir: $this->vaultDir,
            showCarriers: true,
        );
        $vault = new Vault($this->vaultDir);
        $app = new App($config, $vault);
        $session = [];

        $locked = $app->handle('GET', '/', session: $session);
        $this->assertSame(200, $locked->status);
        $this->assertStringContainsString('Authentication Required', $locked->body);
        $this->assertStringNotContainsString('Welcome Node', $locked->body);

        $carrierBlocked = $app->handle('GET', '/', query: ['carrier' => 'welcome'], session: $session);
        $this->assertSame(403, $carrierBlocked->status);

        $csrf = $session['_csrf'];
        $wrongHex = Crypto::keyToHex(Crypto::generateKey());
        $badUnlock = $app->handle('POST', '/', query: ['action' => 'unlock'], post: ['_csrf' => $csrf, 'key' => $wrongHex], session: $session);
        $this->assertSame(403, $badUnlock->status);
        $this->assertArrayNotHasKey('darky_key', $session);

        $goodUnlock = $app->handle('POST', '/', query: ['action' => 'unlock'], post: ['_csrf' => $csrf, 'key' => $this->hexKey], session: $session);
        $this->assertSame(303, $goodUnlock->status);
        $this->assertSame($this->hexKey, $session['darky_key']);

        $unlocked = $app->handle('GET', '/', session: $session);
        $this->assertSame(200, $unlocked->status);
        $this->assertStringContainsString('Welcome Node', $unlocked->body);

        $lockRes = $app->handle('POST', '/', query: ['action' => 'lock'], post: ['_csrf' => $csrf], session: $session);
        $this->assertSame(303, $lockRes->status);
        $this->assertArrayNotHasKey('darky_key', $session);
    }

    public function testUnknownRouteReturns404AndDirectoryPaginationWorks(): void
    {
        $vault = new Vault($this->vaultDir);
        $db = $vault->db($this->binaryKey);
        for ($i = 1; $i <= 7; $i++) {
            $db->listings()->save(new Listing("extra-{$i}", "Extra Node {$i}", 'service', "e{$i}.onion", 'Item'));
        }

        $config = new Config(
            rootDir: $this->tempDir,
            siteName: 'TEST DARKY',
            tagline: 'Tagline',
            onionAddress: 'testnodev3.onion',
            keyHex: $this->hexKey,
            gateEnabled: false,
            vaultDir: $this->vaultDir,
            showCarriers: true,
        );
        $app = new App($config, $vault);
        $session = [];

        $notFound = $app->handle('GET', '/does-not-exist', session: $session);
        $this->assertSame(404, $notFound->status);
        $this->assertStringContainsString('Route Not Found', $notFound->body);

        $dirPage1 = $app->handle('GET', '/', query: ['directory' => '1', 'page' => '1'], session: $session);
        $this->assertSame(200, $dirPage1->status);
        $this->assertStringContainsString('PAGE 1 / 2', $dirPage1->body);

        $dirPage2 = $app->handle('GET', '/', query: ['directory' => '1', 'page' => '2'], session: $session);
        $this->assertSame(200, $dirPage2->status);
        $this->assertStringContainsString('PAGE 2 / 2', $dirPage2->body);
    }

    public function testInspectorDecryptsPasswordEncryptedPng(): void
    {
        $pwPng = $this->tempDir . '/pw-inspect.png';
        $img = imagecreatetruecolor(96, 96);
        imagefill($img, 0, 0, imagecolorallocate($img, 20, 30, 40));
        imagepng($img, $pwPng);

        \Pillow\Steganography::open($pwPng)
            ->fitCapacity(64)
            ->encryptWithPassword('inspector-passphrase-ok', 'my-secret-pass')
            ->save($pwPng);

        $config = new Config(
            rootDir: $this->tempDir,
            siteName: 'TEST DARKY',
            tagline: 'Tagline',
            onionAddress: 'testnodev3.onion',
            keyHex: $this->hexKey,
            gateEnabled: false,
            vaultDir: $this->vaultDir,
            showCarriers: true,
        );
        $app = new App($config, new Vault($this->vaultDir));
        $session = [];
        $app->handle('GET', '/', query: ['inspect' => '1'], session: $session);

        $res = $app->handle(
            'POST',
            '/',
            query: ['inspect' => '1'],
            post: [
                '_csrf' => $session['_csrf'],
                'auth_mode' => 'password',
                'key' => 'my-secret-pass',
            ],
            files: [
                'png' => [
                    'tmp_name' => $pwPng,
                    'error' => UPLOAD_ERR_OK,
                ],
            ],
            session: $session,
        );

        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('PLW1 PAYLOAD DETECTED', $res->body);
        $this->assertStringContainsString('inspector-passphrase-ok', $res->body);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->removeDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
