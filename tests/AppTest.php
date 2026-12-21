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

    public function testPassphraseGateRateLimitingTtlAndStudioWorkflow(): void
    {
        $vault = new Vault($this->vaultDir);
        $vault->packAuthKey($this->binaryKey, 'operator-secret-phrase');

        $rlDir = $this->tempDir . '/ratelimit';
        $limiter = new \Darky\Http\RateLimiter($rlDir, maxAttempts: 2, lockoutSeconds: 60);

        $config = new Config(
            rootDir: $this->tempDir,
            siteName: 'SEALED DARKY',
            tagline: 'Tagline',
            onionAddress: 'sealed.onion',
            keyHex: '',
            gateEnabled: true,
            vaultDir: $this->vaultDir,
            showCarriers: true,
            studioEnabled: true,
            sessionTtl: 60,
        );

        $app = new App($config, $vault, $limiter);
        $session = [];
        $app->handle('GET', '/', session: $session, clientId: 'client-1');
        $csrf = $session['_csrf'];

        // 2 failed unlock attempts trigger rate-limit lockout (429 on 3rd)
        $fail1 = $app->handle('POST', '/', query: ['action' => 'unlock'], post: ['_csrf' => $csrf, 'key' => 'wrong-1'], session: $session, clientId: 'client-1');
        $this->assertSame(403, $fail1->status);
        $fail2 = $app->handle('POST', '/', query: ['action' => 'unlock'], post: ['_csrf' => $csrf, 'key' => 'wrong-2'], session: $session, clientId: 'client-1');
        $this->assertSame(403, $fail2->status);
        $lockedOut = $app->handle('POST', '/', query: ['action' => 'unlock'], post: ['_csrf' => $csrf, 'key' => 'operator-secret-phrase'], session: $session, clientId: 'client-1');
        $this->assertSame(429, $lockedOut->status);

        // Fresh client unlocks cleanly with Argon2id passphrase
        $unlock = $app->handle('POST', '/', query: ['action' => 'unlock'], post: ['_csrf' => $csrf, 'key' => 'operator-secret-phrase'], session: $session, clientId: 'client-2');
        $this->assertSame(303, $unlock->status);
        $this->assertSame($this->hexKey, $session['darky_key']);

        // Studio accessible only when authenticated in gate mode
        $studioGet = $app->handle('GET', '/', query: ['studio' => '1'], session: $session, clientId: 'client-2');
        $this->assertSame(200, $studioGet->status);
        $this->assertStringContainsString('AUTHENTICATED PIXEL STUDIO', $studioGet->body);

        // Publish page, listing, and notice via Studio
        $pubPage = $app->handle(
            'POST',
            '/',
            query: ['action' => 'studio_page'],
            post: ['_csrf' => $csrf, 'title' => 'Studio Dispatch', 'summary' => 'From studio', 'tags' => 'plug,play', 'body' => '# Live from pixels'],
            session: $session,
            clientId: 'client-2',
        );
        $this->assertSame(303, $pubPage->status);
        $this->assertNotNull($vault->findBySlug('studio-dispatch', $this->binaryKey));

        $pubListing = $app->handle(
            'POST',
            '/',
            query: ['action' => 'studio_listing'],
            post: ['_csrf' => $csrf, 'title' => 'Studio Service', 'category' => 'tools', 'onion_url' => 'tools.onion', 'summary' => 'Tool listing'],
            session: $session,
            clientId: 'client-2',
        );
        $this->assertSame(303, $pubListing->status);

        $pubNotice = $app->handle(
            'POST',
            '/',
            query: ['action' => 'studio_notice'],
            post: ['_csrf' => $csrf, 'title' => 'Studio Alert', 'severity' => 'ALERT', 'body' => 'Heads up', 'pinned' => '1'],
            session: $session,
            clientId: 'client-2',
        );
        $this->assertSame(303, $pubNotice->status);

        // Delete the created page via Studio
        $delPage = $app->handle(
            'POST',
            '/',
            query: ['action' => 'studio_delete'],
            post: ['_csrf' => $csrf, 'collection' => 'pages', 'id' => 'studio-dispatch'],
            session: $session,
            clientId: 'client-2',
        );
        $this->assertSame(303, $delPage->status);
        $this->assertNull($vault->findBySlug('studio-dispatch', $this->binaryKey));

        // Idle session timeout auto-locks vault
        $session['darky_last_seen'] = time() - 3600;
        $timedOut = $app->handle('GET', '/', session: $session, clientId: 'client-2');
        $this->assertSame(200, $timedOut->status);
        $this->assertArrayNotHasKey('darky_key', $session);
        $this->assertStringContainsString('Session timed out', $timedOut->body);

        // Ungated server mode must forbid Studio
        $ungatedApp = new App(new Config(
            rootDir: $this->tempDir,
            siteName: 'PUBLIC DARKY',
            tagline: 'Tagline',
            onionAddress: 'public.onion',
            keyHex: $this->hexKey,
            gateEnabled: false,
            vaultDir: $this->vaultDir,
            showCarriers: true,
            studioEnabled: true,
        ), $vault);
        $ungatedSession = [];
        $forbiddenStudio = $ungatedApp->handle('GET', '/', query: ['studio' => '1'], session: $ungatedSession);
        $this->assertSame(403, $forbiddenStudio->status);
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
