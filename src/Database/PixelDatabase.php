<?php
declare(strict_types=1);

namespace Darky\Database;

use Darky\Models\Drop;
use Darky\Models\Listing;
use Darky\Models\Notice;
use Darky\Models\Page;
use Darky\Models\SiteIdentity;
use Pillow\Steganography;

final class PixelDatabase
{
    public function __construct(
        private readonly string $vaultDir,
        private readonly string $binaryKey,
    ) {}

    public function vaultDir(): string
    {
        return $this->vaultDir;
    }

    /**
     * @template T of PixelModel
     * @param class-string<T> $modelClass
     * @return PixelQuery<T>
     */
    public function collection(string $modelClass): PixelQuery
    {
        $dir = $this->vaultDir . '/' . $modelClass::collection();
        return new PixelQuery($dir, $modelClass, $this->binaryKey);
    }

    /** @return PixelQuery<Page> */
    public function pages(): PixelQuery
    {
        return $this->collection(Page::class);
    }

    /** @return PixelQuery<Drop> */
    public function drops(): PixelQuery
    {
        return $this->collection(Drop::class);
    }

    /** @return PixelQuery<Listing> */
    public function listings(): PixelQuery
    {
        return $this->collection(Listing::class);
    }

    /** @return PixelQuery<Notice> */
    public function notices(): PixelQuery
    {
        return $this->collection(Notice::class);
    }

    public function identityPath(): string
    {
        return $this->vaultDir . '/identity.png';
    }

    public function identity(): ?SiteIdentity
    {
        $path = $this->identityPath();
        if (!is_file($path)) {
            return null;
        }
        try {
            $carrier = Steganography::open($path);
        } catch (\RuntimeException) {
            PixelQuery::warnSkipped($path);
            return null;
        }
        if (!$carrier->hasPayload()) {
            return null;
        }
        $plaintext = $carrier->decrypt($this->binaryKey);
        $decoded = json_decode($plaintext, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded) || ($decoded['kind'] ?? '') !== 'identity') {
            throw new \RuntimeException('Invalid identity payload inside identity.png.');
        }

        return SiteIdentity::fromPayloadArray(
            data: $decoded,
            assetPath: $path,
            width: $carrier->width(),
            height: $carrier->height(),
            capacityBytes: $carrier->capacity(),
            payloadBytes: strlen($plaintext),
        );
    }

    /**
     * Summarizes storage utilization across all pixel collections.
     *
     * @return array<string, array{files: int, records: int, payloadBytes: int, capacityBytes: int}>
     */
    public function stats(): array
    {
        $classes = [
            Page::class,
            Listing::class,
            Notice::class,
            Drop::class,
        ];

        $out = [];
        foreach ($classes as $cls) {
            $q = $this->collection($cls);
            $records = $q->all();
            $payload = 0;
            $cap = 0;
            foreach ($records as $r) {
                $payload += $r->pixelMeta?->payloadBytes ?? 0;
                $cap += $r->pixelMeta?->capacityBytes ?? 0;
            }
            $out[$cls::collection()] = [
                'files' => $q->countRawFiles(),
                'records' => count($records),
                'payloadBytes' => $payload,
                'capacityBytes' => $cap,
            ];
        }
        return $out;
    }
}
