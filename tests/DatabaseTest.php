<?php
declare(strict_types=1);

namespace Darky\Tests;

use Darky\Database\PixelDatabase;
use Darky\Models\Listing;
use Darky\Models\Notice;
use PHPUnit\Framework\TestCase;
use Pillow\Crypto;

final class DatabaseTest extends TestCase
{
    private string $vaultDir;
    private PixelDatabase $db;

    protected function setUp(): void
    {
        $this->vaultDir = sys_get_temp_dir() . '/darky-db-test-' . bin2hex(random_bytes(6));
        mkdir($this->vaultDir, 0755, true);
        $this->db = new PixelDatabase($this->vaultDir, Crypto::generateKey());
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->vaultDir);
    }

    public function testListingCrudQueryAndPagination(): void
    {
        $listings = $this->db->listings();

        $listings->save(new Listing('n1', 'Node One', 'service', 'n1.onion', 'First', status: 'VERIFIED', featured: true));
        $listings->save(new Listing('n2', 'Node Two', 'forum', 'n2.onion', 'Second', status: 'ONLINE', featured: false));
        $listings->save(new Listing('n3', 'Node Three', 'service', 'n3.onion', 'Third', status: 'VERIFIED', featured: false));

        $this->assertSame(3, $listings->count());
        $this->assertCount(2, $listings->where(['category' => 'service']));
        $this->assertCount(2, $listings->where(['status' => 'VERIFIED']));
        $this->assertSame('Node One', $listings->find('n1')?->title);

        $page1 = $listings->paginate(1, 2);
        $this->assertSame(3, $page1['total']);
        $this->assertSame(2, $page1['pages']);
        $this->assertCount(2, $page1['items']);

        $this->assertTrue($listings->delete('n2'));
        $this->assertFalse($listings->delete('non-existent'));
        $this->assertSame(2, $listings->count());
    }

    public function testNoticesAndDatabaseStats(): void
    {
        $this->db->notices()->save(new Notice('a1', 'Alert', 'ALERT', 'Important message', pinned: true));
        $this->db->listings()->save(new Listing('l1', 'Dir', 'resource', 'dir.onion', 'Summary'));

        $pinned = $this->db->notices()->first(['pinned' => true]);
        $this->assertNotNull($pinned);
        $this->assertSame('ALERT', $pinned->severity);

        $stats = $this->db->stats();
        $this->assertSame(1, $stats['notices']['records']);
        $this->assertSame(1, $stats['listings']['records']);
        $this->assertGreaterThan(0, $stats['listings']['payloadBytes']);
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
