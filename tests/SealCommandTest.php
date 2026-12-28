<?php
declare(strict_types=1);

namespace Darky\Tests;

use Darky\Vault;
use PHPUnit\Framework\TestCase;

final class SealCommandTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $project = dirname(__DIR__);
        $this->root = sys_get_temp_dir() . '/darky-seal-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/bin', 0755, true);
        mkdir($this->root . '/drafts');
        mkdir($this->root . '/vault');
        copy($project . '/bin/darky', $this->root . '/bin/darky');
        copy($project . '/.env.example', $this->root . '/.env.example');
        copy($project . '/drafts/01-welcome.md', $this->root . '/drafts/01-welcome.md');
        copy($project . '/drafts/identity.json', $this->root . '/drafts/identity.json');
        symlink($project . '/vendor', $this->root . '/vendor');
    }

    protected function tearDown(): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->root);
    }

    private function darky(string ...$args): int
    {
        exec(implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, $this->root . '/bin/darky', ...$args])) . ' 2>&1', $out, $code);
        return $code;
    }

    public function testRerunningSetupOrSealNeverBreaksASealedVault(): void
    {
        $this->assertSame(0, $this->darky('setup'));
        $this->assertSame(0, $this->darky('seal', '--passphrase=first-pass-123'));

        $before = $this->snapshot();
        $this->assertSame(1, $this->darky('setup'));
        $this->assertSame(1, $this->darky('setup', '--force'));
        $this->assertSame(1, $this->darky('seal'));
        $this->assertSame(1, $this->darky('seal', '--passphrase=wrong-pass-123'));
        $this->assertSame(1, $this->darky('seal', '--passphrase=first-pass-123', '--key=' . str_repeat('ab', 32)));
        $this->assertSame(1, $this->darky('pack', 'drafts/identity.json', '--key=' . str_repeat('ab', 32)));
        $this->assertSame($before, $this->snapshot());

        $this->assertSame(0, $this->darky('seal', '--passphrase=first-pass-123'));
        $vault = new Vault($this->root . '/vault');
        $vault->assertKeyMatches($vault->unlockWithPassphrase('first-pass-123'));
    }

    /** @return array<string, string> */
    private function snapshot(): array
    {
        $files = array_merge([$this->root . '/.env'], glob($this->root . '/vault/*.png') ?: [], glob($this->root . '/vault/*/*.png') ?: []);
        return array_combine($files, array_map(static fn (string $f): string => (string) md5_file($f), $files));
    }
}
