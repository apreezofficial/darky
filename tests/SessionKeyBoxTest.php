<?php
declare(strict_types=1);

namespace Darky\Tests;

use Darky\Http\SessionKeyBox;
use PHPUnit\Framework\TestCase;
use Pillow\Crypto;

final class SessionKeyBoxTest extends TestCase
{
    public function testKeyIsNotStoredInPlainTextAndNeedsTheCookieSecret(): void
    {
        $vaultKey = Crypto::keyToHex(Crypto::generateKey());
        $secret = Crypto::keyToHex(Crypto::generateKey());

        $stored = SessionKeyBox::seal(['darky_key' => $vaultKey, '_csrf' => 'x'], $secret);
        $this->assertStringNotContainsString($vaultKey, serialize($stored));
        $this->assertArrayNotHasKey('darky_key', $stored);

        $this->assertSame(['_csrf' => 'x', 'darky_key' => $vaultKey], SessionKeyBox::open($stored, $secret));
        foreach (['', 'junk', Crypto::keyToHex(Crypto::generateKey())] as $wrong) {
            $this->assertSame(['_csrf' => 'x'], SessionKeyBox::open($stored, $wrong));
        }
    }
}
