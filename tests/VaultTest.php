<?php
declare(strict_types=1);

namespace Darky\Tests;

use Darky\Models\Page;
use Darky\Models\SiteIdentity;
use Darky\Vault;
use PHPUnit\Framework\TestCase;
use Pillow\Crypto;

final class VaultTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/darky-vault-test-' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempDir);
    }

    public function testPackInspectAndUnpackRoundTrip(): void
    {
        $key = Crypto::generateKey();
        $vault = new Vault($this->tempDir);

        $page = new Page(
            slug: 'signal-node',
            title: 'Signal Node Alpha',
            summary: 'Encrypted inside PNG pixels.',
            order: 2,
            publishedAt: '2026-12-19',
            tags: ['onion', 'crypto'],
            body: "# Hello\n\nSecret body inside pixels.",
        );

        $packed = $vault->packPage($page, $key, style: 'matrix');
        $this->assertFileExists($packed['path']);
        $this->assertGreaterThan(0, $packed['capacity']);
        $this->assertGreaterThan(0, $packed['payloadBytes']);

        $inspectedWithoutKey = $vault->inspect($packed['path']);
        $this->assertTrue($inspectedWithoutKey['hasPayload']);
        $this->assertNull($inspectedWithoutKey['decrypted']);
        $this->assertNull($inspectedWithoutKey['page']);

        $inspectedWithKey = $vault->inspect($packed['path'], $key);
        $this->assertNotNull($inspectedWithKey['page']);
        $this->assertSame('signal-node', $inspectedWithKey['page']->slug);
        $this->assertSame('Signal Node Alpha', $inspectedWithKey['page']->title);

        $unpacked = $vault->unpack($packed['path'], $key);
        $this->assertSame($page->slug, $unpacked->slug);
        $this->assertSame($page->title, $unpacked->title);
        $this->assertSame($page->body, $unpacked->body);
        $this->assertSame(['onion', 'crypto'], $unpacked->tags);
    }

    public function testIdentityAndDropsRoundTrip(): void
    {
        $key = Crypto::generateKey();
        $vault = new Vault($this->tempDir);

        $identity = new SiteIdentity(
            onionAddress: 'demo1234.onion',
            pgpFingerprint: 'DEAD BEEF',
            pgpPublicKey: '---PGP---',
            canaryDate: '2026-12-19',
            canaryStatement: 'No warrants received.',
            mirrors: [['label' => 'M1', 'onion' => 'm1.onion', 'status' => 'PRIMARY', 'note' => 'Main']],
        );

        $vault->packIdentity($identity, $key);
        $loadedId = $vault->loadIdentity($key);
        $this->assertNotNull($loadedId);
        $this->assertSame('demo1234.onion', $loadedId->onionAddress);
        $this->assertSame('DEAD BEEF', $loadedId->pgpFingerprint);
        $this->assertCount(1, $loadedId->mirrors);

        $this->assertSame([], $vault->loadAll($key));

        $vault->packDrop('alice', 'Public Note', 'Hello board', false, $key);
        $vault->packDrop('bob', 'Secret Tip', 'Operator only', true, $key);

        $publicDrops = $vault->loadDrops($key, includePrivate: false);
        $this->assertCount(1, $publicDrops);
        $this->assertSame('alice', $publicDrops[0]->handle);

        $allDrops = $vault->loadDrops($key, includePrivate: true);
        $this->assertCount(2, $allDrops);
    }

    public function testOpaqueFilenamesAndSorting(): void
    {
        $key = Crypto::generateKey();
        $vault = new Vault($this->tempDir);

        $p2 = new Page('second', 'Second', '', 20, '2026-12-19', [], 'Two');
        $p1 = new Page('first', 'First', '', 1, '2026-12-19', [], 'One');

        $res2 = $vault->packPage($p2, $key, opaque: true);
        $res1 = $vault->packPage($p1, $key, opaque: true);

        $this->assertStringStartsWith('node-', basename($res2['path']));
        $this->assertStringStartsWith('node-', basename($res1['path']));
        $this->assertStringNotContainsString('second', basename($res2['path']));

        $loaded = $vault->loadAll($key);
        $this->assertCount(2, $loaded);
        $this->assertSame('first', $loaded[0]->slug);
        $this->assertSame('second', $loaded[1]->slug);
    }

    public function testWrongKeyFailsAuthentication(): void
    {
        $keyA = Crypto::generateKey();
        $keyB = Crypto::generateKey();
        $vault = new Vault($this->tempDir);

        $page = new Page('secret', 'Secret', '', 1, '2026-12-19', [], 'Classified');
        $res = $vault->packPage($page, $keyA);

        $this->expectException(\RuntimeException::class);
        $vault->unpack($res['path'], $keyB);
    }

    public function testDraftFrontmatterParsing(): void
    {
        $draftPath = $this->tempDir . '/07-hello-world.md';
        file_put_contents($draftPath, <<<MD
---
title: Hello World
summary: First dispatch
tags: alpha, beta
---

Body text here.
MD);

        $page = Page::fromDraftFile($draftPath);
        $this->assertSame('hello-world', $page->slug);
        $this->assertSame('Hello World', $page->title);
        $this->assertSame(7, $page->order);
        $this->assertSame(['alpha', 'beta'], $page->tags);
        $this->assertSame('Body text here.', $page->body);
    }

    public function testTinyJpegCarrierAutoFitsAndPasswordInspectWorks(): void
    {
        $jpegPath = $this->tempDir . '/tiny-carrier.jpg';
        $img = imagecreatetruecolor(16, 16);
        imagefill($img, 0, 0, imagecolorallocate($img, 40, 80, 120));
        imagejpeg($img, $jpegPath, 90);

        $key = Crypto::generateKey();
        $vault = new Vault($this->tempDir);

        $page = new Page(
            slug: 'jpeg-fit',
            title: 'JPEG Auto-Fitted Page',
            summary: 'Embedded from a tiny 16x16 JPEG carrier.',
            order: 1,
            publishedAt: '2026-12-20',
            tags: ['jpeg'],
            body: str_repeat('Pixel payload test. ', 20),
        );

        $packed = $vault->packPage($page, $key, carrierPngPath: $jpegPath);
        $this->assertGreaterThan(16, $packed['width']);
        $this->assertFileExists($packed['path']);

        $unpacked = $vault->unpack($packed['path'], $key);
        $this->assertSame('jpeg-fit', $unpacked->slug);
        $this->assertSame($page->body, $unpacked->body);

        // Password-encrypted PNG inspection via pillow-php v1.0
        $pwPng = $this->tempDir . '/pw-carrier.png';
        \Pillow\Steganography::open($jpegPath)
            ->fitCapacity(64)
            ->encryptWithPassword('secret-passphrase-payload', 'correct-horse-battery')
            ->save($pwPng);

        $inspected = $vault->inspect($pwPng, password: 'correct-horse-battery');
        $this->assertTrue($inspected['hasPayload']);
        $this->assertSame('secret-passphrase-payload', $inspected['decrypted']);
        $this->assertNull($inspected['decryptError']);
    }

    public function testAuthKeyringRoundTripAndPurgeDrafts(): void
    {
        $key = Crypto::generateKey();
        $vault = new Vault($this->tempDir);

        $auth = $vault->packAuthKey($key, 'strong-operator-passphrase');
        $this->assertFileExists($auth['path']);
        $this->assertTrue($vault->hasAuthCarrier());

        $recovered = $vault->unlockWithPassphrase('strong-operator-passphrase');
        $this->assertSame($key, $recovered);

        $drafts = $this->tempDir . '/drafts';
        mkdir($drafts, 0755, true);
        file_put_contents($drafts . '/.gitkeep', '');
        file_put_contents($drafts . '/01-test.md', '# secret');
        file_put_contents($drafts . '/identity.json', '{}');

        $purged = $vault->purgePlaintextDrafts($drafts);
        $this->assertSame(2, $purged);
        $this->assertFileExists($drafts . '/.gitkeep');
        $this->assertFileDoesNotExist($drafts . '/01-test.md');
        $this->assertFileDoesNotExist($drafts . '/identity.json');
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
