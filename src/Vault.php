<?php
declare(strict_types=1);

namespace Darky;

use Darky\Database\PixelDatabase;
use Darky\Database\PixelQuery;
use Darky\Models\Drop;
use Darky\Models\Listing;
use Darky\Models\Notice;
use Darky\Models\Page;
use Darky\Models\SiteIdentity;
use Pillow\Crypto;
use Pillow\Steganography;

final class Vault
{
    public function __construct(private readonly string $vaultDir) {}

    public function vaultDir(): string
    {
        return $this->vaultDir;
    }

    public function db(string $binaryKey): PixelDatabase
    {
        return new PixelDatabase($this->vaultDir, $binaryKey);
    }

    public function dropsDir(): string
    {
        return $this->vaultDir . '/drops';
    }

    public function pagesDir(): string
    {
        return $this->vaultDir . '/pages';
    }

    public function listingsDir(): string
    {
        return $this->vaultDir . '/listings';
    }

    public function noticesDir(): string
    {
        return $this->vaultDir . '/notices';
    }

    public function identityPath(): string
    {
        return $this->vaultDir . '/identity.png';
    }

    public function authPath(): string
    {
        return $this->vaultDir . '/auth.png';
    }

    public function hasAuthCarrier(): bool
    {
        return is_file($this->authPath()) && is_readable($this->authPath());
    }

    /**
     * Seals the 32-byte vault key inside vault/auth.png using Argon2id + XChaCha20-Poly1305.
     *
     * @return array{path: string, width: int, height: int, capacity: int}
     */
    public function packAuthKey(
        string $binaryKey,
        string $passphrase,
        ?string $carrierImagePath = null,
        string $style = 'matrix',
    ): array {
        if (strlen($passphrase) < 8) {
            throw new \InvalidArgumentException('Passphrase must be at least 8 characters long.');
        }
        $hexKey = Crypto::keyToHex($binaryKey);
        $envelope = json_encode(['kind' => 'auth', 'version' => 1, 'key' => $hexKey], JSON_THROW_ON_ERROR);

        if ($carrierImagePath !== null) {
            $carrier = Steganography::open($carrierImagePath)->fitCapacity(strlen($envelope) + 32);
        } else {
            $pngBytes = CarrierGenerator::generatePngBytes(strlen($envelope) + 32, $style);
            $carrier = Steganography::fromString($pngBytes);
        }

        $this->ensureDir($this->vaultDir);
        $carrier->encryptWithPassword($envelope, $passphrase)->save($this->authPath());

        return [
            'path' => $this->authPath(),
            'width' => $carrier->width(),
            'height' => $carrier->height(),
            'capacity' => $carrier->capacity(),
        ];
    }

    /**
     * Unlocks the 32-byte binary vault key from vault/auth.png using the operator passphrase.
     */
    public function unlockWithPassphrase(string $passphrase): string
    {
        if (!$this->hasAuthCarrier()) {
            throw new \RuntimeException('No auth.png keyring found in vault.');
        }
        $carrier = Steganography::open($this->authPath());
        $plaintext = $carrier->decryptWithPassword($passphrase);
        $decoded = json_decode($plaintext, true);
        if (!is_array($decoded) || ($decoded['kind'] ?? '') !== 'auth' || !is_string($decoded['key'] ?? null)) {
            throw new \RuntimeException('Invalid auth.png payload.');
        }
        return Crypto::keyFromHex($decoded['key']);
    }

    /** True when the vault holds any encrypted carrier besides auth.png. */
    public function hasRecords(): bool
    {
        return is_file($this->identityPath())
            || $this->listPngPaths() !== []
            || $this->globPngs($this->listingsDir()) !== []
            || $this->globPngs($this->noticesDir()) !== []
            || $this->listDropPngPaths() !== [];
    }

    /** Fails before anything is written if $binaryKey does not open the existing records. */
    public function assertKeyMatches(string $binaryKey): void
    {
        try {
            $this->loadIdentity($binaryKey);
            $this->loadAll($binaryKey);
            $this->loadListings($binaryKey);
            $this->loadNotices($binaryKey);
            $this->loadDrops($binaryKey, includePrivate: true);
        } catch (\RuntimeException $e) {
            throw new \RuntimeException('This key does not open the existing vault. Nothing was changed.', 0, $e);
        }
    }

    /**
     * Deletes plaintext .md and .json files inside $draftsDir while preserving .gitkeep.
     */
    public function purgePlaintextDrafts(string $draftsDir): int
    {
        if (!is_dir($draftsDir)) {
            return 0;
        }
        $deleted = 0;
        foreach (array_merge(glob($draftsDir . '/*.md') ?: [], glob($draftsDir . '/*.json') ?: []) as $file) {
            if (is_file($file) && @unlink($file)) {
                $deleted++;
            }
        }
        return $deleted;
    }

    /**
     * Encrypts and embeds a Page into vault/pages/ (or custom output path).
     *
     * @return array{path: string, width: int, height: int, capacity: int, payloadBytes: int}
     */
    public function packPage(
        Page $page,
        string $binaryKey,
        ?string $carrierPngPath = null,
        string $style = 'obsidian',
        ?string $outputPath = null,
        bool $opaque = false,
    ): array {
        if ($outputPath !== null) {
            return $this->embedJson($page->toPayloadArray(), $binaryKey, $outputPath, $carrierPngPath, $style);
        }

        $filename = $opaque
            ? null
            : sprintf('%02d-%s.png', max(0, min(99, $page->order)), Page::sanitizeSlug($page->slug));

        $saved = $this->db($binaryKey)->pages()->save($page, $style, $opaque, $carrierPngPath, $filename);
        $meta = $saved->pixelMeta;
        return [
            'path' => $meta?->assetPath ?? '',
            'width' => $meta?->width ?? 0,
            'height' => $meta?->height ?? 0,
            'capacity' => $meta?->capacityBytes ?? 0,
            'payloadBytes' => $meta?->payloadBytes ?? 0,
        ];
    }

    /**
     * Encrypts and embeds SiteIdentity (onion address, PGP key, canary, mirrors) into vault/identity.png.
     *
     * @return array{path: string, width: int, height: int, capacity: int, payloadBytes: int}
     */
    public function packIdentity(
        SiteIdentity $identity,
        string $binaryKey,
        ?string $carrierPngPath = null,
        string $style = 'matrix',
    ): array {
        $this->ensureDir($this->vaultDir);
        return $this->embedJson(
            $identity->toPayloadArray(),
            $binaryKey,
            $this->identityPath(),
            $carrierPngPath,
            $style
        );
    }

    public function loadIdentity(string $binaryKey): ?SiteIdentity
    {
        return $this->db($binaryKey)->identity();
    }

    /**
     * Encrypts and embeds a dead-drop / BBS post straight into a new PNG inside vault/drops/.
     *
     * @return array{drop: Drop, path: string, width: int, height: int, capacity: int, payloadBytes: int}
     */
    public function packDrop(
        string $handle,
        string $subject,
        string $message,
        bool $isPrivate,
        string $binaryKey,
        string $style = 'obsidian',
    ): array {
        $id = 'drop-' . gmdate('YmdHis') . '-' . bin2hex(random_bytes(4));
        $drop = new Drop(
            id: $id,
            handle: trim($handle) !== '' ? trim($handle) : 'anon',
            subject: trim($subject) !== '' ? trim($subject) : 'Untitled Drop',
            message: trim($message),
            isPrivate: $isPrivate,
            createdAt: gmdate('Y-m-d\TH:i:s\Z'),
        );

        $saved = $this->db($binaryKey)->drops()->save($drop, $style, false, null, $id . '.png');
        $meta = $saved->pixelMeta;

        return [
            'drop' => $saved,
            'path' => $meta?->assetPath ?? '',
            'width' => $meta?->width ?? 0,
            'height' => $meta?->height ?? 0,
            'capacity' => $meta?->capacityBytes ?? 0,
            'payloadBytes' => $meta?->payloadBytes ?? 0,
        ];
    }

    /** @return list<string> */
    public function listDropPngPaths(): array
    {
        return $this->globPngs($this->dropsDir());
    }

    /** @return list<Drop> */
    public function loadDrops(string $binaryKey, bool $includePrivate = false): array
    {
        $drops = $this->db($binaryKey)->drops()->all();
        if (!$includePrivate) {
            $drops = array_values(array_filter($drops, static fn (Drop $d): bool => !$d->isPrivate));
        }
        usort($drops, static fn (Drop $a, Drop $b): int => strcmp($b->createdAt, $a->createdAt));
        return $drops;
    }

    public function findDropById(string $id, string $binaryKey, bool $includePrivate = false): ?Drop
    {
        $target = Page::sanitizeSlug($id);
        foreach ($this->loadDrops($binaryKey, $includePrivate) as $drop) {
            if ($drop->id === $target) {
                return $drop;
            }
        }
        return null;
    }

    /** @return list<Listing> */
    public function loadListings(string $binaryKey, ?string $category = null): array
    {
        $listings = $this->db($binaryKey)->listings()->all();
        if ($category !== null && $category !== '') {
            $cat = strtolower(trim($category));
            $listings = array_values(array_filter($listings, static fn (Listing $l): bool => $l->category === $cat));
        }
        usort($listings, static function (Listing $a, Listing $b): int {
            $feat = ($b->featured ? 1 : 0) <=> ($a->featured ? 1 : 0);
            return $feat !== 0 ? $feat : strcmp($a->title, $b->title);
        });
        return $listings;
    }

    /** @return list<Notice> */
    public function loadNotices(string $binaryKey): array
    {
        $notices = $this->db($binaryKey)->notices()->all();
        usort($notices, static function (Notice $a, Notice $b): int {
            $pin = ($b->pinned ? 1 : 0) <=> ($a->pinned ? 1 : 0);
            return $pin !== 0 ? $pin : strcmp($b->publishedAt, $a->publishedAt);
        });
        return $notices;
    }

    /**
     * Inspects an image without requiring a key, optionally decrypting with $binaryKey or $password.
     *
     * @return array{
     *     path: string,
     *     fileSize: int,
     *     width: int,
     *     height: int,
     *     capacity: int,
     *     hasPayload: bool,
     *     decrypted: ?string,
     *     page: ?Page,
     *     decryptError: ?string
     * }
     */
    public function inspect(string $imagePath, ?string $binaryKey = null, ?string $password = null): array
    {
        $carrier = Steganography::open($imagePath);
        $hasPayload = $carrier->hasPayload();
        $decrypted = null;
        $page = null;
        $decryptError = null;

        if ($hasPayload && ($binaryKey !== null || ($password !== null && $password !== ''))) {
            try {
                $decrypted = $binaryKey !== null
                    ? $carrier->decrypt($binaryKey)
                    : $carrier->decryptWithPassword((string) $password);
                $decoded = json_decode($decrypted, true);
                if (is_array($decoded) && isset($decoded['slug'], $decoded['body']) && ($decoded['kind'] ?? 'page') === 'page') {
                    $page = Page::fromPayloadArray(
                        data: $decoded,
                        assetName: basename($imagePath),
                        assetPath: $imagePath,
                        width: $carrier->width(),
                        height: $carrier->height(),
                        capacityBytes: $carrier->capacity(),
                        payloadBytes: strlen($decrypted),
                    );
                }
            } catch (\Throwable $e) {
                $decryptError = $e->getMessage();
            }
        }

        return [
            'path' => $imagePath,
            'fileSize' => (int) (@filesize($imagePath) ?: 0),
            'width' => $carrier->width(),
            'height' => $carrier->height(),
            'capacity' => $carrier->capacity(),
            'hasPayload' => $hasPayload,
            'decrypted' => $decrypted,
            'page' => $page,
            'decryptError' => $decryptError,
        ];
    }

    public function unpack(string $pngPath, ?string $binaryKey = null, ?string $password = null): Page
    {
        $carrier = Steganography::open($pngPath);
        if (!$carrier->hasPayload()) {
            throw new \RuntimeException("No PLW1 steganographic payload found in {$pngPath}.");
        }

        if ($binaryKey !== null) {
            $plaintext = $carrier->decrypt($binaryKey);
        } elseif ($password !== null && $password !== '') {
            $plaintext = $carrier->decryptWithPassword($password);
        } else {
            throw new \InvalidArgumentException('A binary key or password is required to unpack.');
        }

        $decoded = json_decode($plaintext, true);
        if (!is_array($decoded) || !isset($decoded['body'])) {
            throw new \RuntimeException("Decrypted payload in {$pngPath} is not a valid Darky page envelope.");
        }

        return Page::fromPayloadArray(
            data: $decoded,
            assetName: basename($pngPath),
            assetPath: $pngPath,
            width: $carrier->width(),
            height: $carrier->height(),
            capacityBytes: $carrier->capacity(),
            payloadBytes: strlen($plaintext),
        );
    }

    /**
     * Lists raw PNG files for pages (both vault/pages/*.png and legacy vault/*.png).
     *
     * @return list<string>
     */
    public function listPngPaths(): array
    {
        $topLevel = array_filter(
            $this->globPngs($this->vaultDir),
            static fn (string $path): bool => !in_array(basename($path), ['auth.png', 'identity.png'], true)
        );

        return array_values(array_unique(array_merge(
            $this->globPngs($this->pagesDir()),
            $topLevel
        )));
    }

    /**
     * Decrypts and returns all Darky pages stored inside PNG pixels.
     *
     * @return list<Page>
     */
    public function loadAll(string $binaryKey): array
    {
        $pages = $this->db($binaryKey)->pages()->all();
        $seenSlugs = [];
        foreach ($pages as $p) {
            $seenSlugs[$p->slug] = true;
        }

        // Backward-compatibility: also scan top-level vault/*.png (excluding system carriers)
        foreach ($this->globPngs($this->vaultDir) as $path) {
            if (in_array(basename($path), ['auth.png', 'identity.png'], true)) {
                continue;
            }
            try {
                $carrier = Steganography::open($path);
            } catch (\RuntimeException) {
                PixelQuery::warnSkipped($path);
                continue;
            }
            if (!$carrier->hasPayload()) {
                continue;
            }
            $plaintext = $carrier->decrypt($binaryKey);
            $decoded = json_decode($plaintext, true);
            if (!is_array($decoded)) {
                continue;
            }
            $kind = (string) ($decoded['kind'] ?? 'page');
            if ($kind !== 'page' || !isset($decoded['body'])) {
                continue;
            }
            $page = Page::fromPayloadArray(
                data: $decoded,
                assetName: basename($path),
                assetPath: $path,
                width: $carrier->width(),
                height: $carrier->height(),
                capacityBytes: $carrier->capacity(),
                payloadBytes: strlen($plaintext),
            );
            if (!isset($seenSlugs[$page->slug])) {
                $pages[] = $page;
                $seenSlugs[$page->slug] = true;
            }
        }

        usort($pages, static function (Page $a, Page $b): int {
            $cmp = $a->order <=> $b->order;
            if ($cmp !== 0) {
                return $cmp;
            }
            $cmp = strcmp($b->publishedAt, $a->publishedAt);
            if ($cmp !== 0) {
                return $cmp;
            }
            return strcmp($a->title, $b->title);
        });

        return $pages;
    }

    public function findBySlug(string $slug, string $binaryKey): ?Page
    {
        $target = Page::sanitizeSlug($slug);
        foreach ($this->loadAll($binaryKey) as $page) {
            if ($page->slug === $target) {
                return $page;
            }
        }
        return null;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{path: string, width: int, height: int, capacity: int, payloadBytes: int}
     */
    private function embedJson(
        array $payload,
        string $binaryKey,
        string $dest,
        ?string $carrierImagePath,
        string $style,
        bool $fitCarrier = true,
    ): array {
        $json = json_encode(
            $payload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );
        $payloadBytes = strlen($json);

        if ($carrierImagePath !== null) {
            $carrier = Steganography::open($carrierImagePath);
            if ($fitCarrier) {
                $carrier->fitCapacity($payloadBytes);
            } elseif ($payloadBytes > $carrier->capacity()) {
                $capacity = $carrier->capacity();
                throw new \LengthException(
                    "Carrier image capacity ({$capacity} bytes) is smaller than payload ({$payloadBytes} bytes)."
                );
            }
        } else {
            $pngBytes = CarrierGenerator::generatePngBytes($payloadBytes, $style);
            $carrier = Steganography::fromString($pngBytes);
        }

        $this->ensureDir(dirname($dest));
        $carrier->encrypt($json, $binaryKey)->save($dest);

        return [
            'path' => $dest,
            'width' => $carrier->width(),
            'height' => $carrier->height(),
            'capacity' => $carrier->capacity(),
            'payloadBytes' => $payloadBytes,
        ];
    }

    /** @return list<string> */
    private function globPngs(string $dir): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        $files = glob($dir . '/*.png');
        if ($files === false) {
            return [];
        }
        sort($files, SORT_STRING);
        return array_values(array_filter($files, 'is_file'));
    }

    private function ensureDir(string $dir): void
    {
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException("Unable to create directory: {$dir}");
        }
    }
}
