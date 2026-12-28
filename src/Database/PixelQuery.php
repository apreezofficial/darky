<?php
declare(strict_types=1);

namespace Darky\Database;

use Darky\CarrierGenerator;
use Pillow\Steganography;

/**
 * Fluent encrypted repository over a collection of PNG pixel carriers.
 *
 * @template T of PixelModel
 */
final class PixelQuery
{
    /** @param class-string<T> $modelClass */
    public function __construct(
        private readonly string $collectionDir,
        private readonly string $modelClass,
        private readonly string $binaryKey,
    ) {}

    public function directory(): string
    {
        return $this->collectionDir;
    }

    /** @return list<string> */
    public function rawFiles(): array
    {
        if (!is_dir($this->collectionDir)) {
            return [];
        }
        $files = glob($this->collectionDir . '/*.png');
        if ($files === false) {
            return [];
        }
        sort($files, SORT_STRING);
        return array_values(array_filter($files, 'is_file'));
    }

    public function countRawFiles(): int
    {
        return count($this->rawFiles());
    }

    /** @return list<T> */
    public function all(): array
    {
        $records = [];
        $decryptedCount = 0;
        $authError = null;
        $rejected = [];
        $expectedCollection = ($this->modelClass)::collection();

        foreach ($this->rawFiles() as $path) {
            try {
                $carrier = Steganography::open($path);
            } catch (\RuntimeException) {
                self::warnSkipped($path);
                continue;
            }
            if (!$carrier->hasPayload()) {
                self::warnSkipped($path);
                continue;
            }
            try {
                $plaintext = $carrier->decrypt($this->binaryKey);
            } catch (\RuntimeException $e) {
                $authError ??= $e;
                $rejected[] = $path;
                continue;
            }
            $decryptedCount++;
            $decoded = json_decode($plaintext, true);
            if (!is_array($decoded)) {
                continue;
            }
            if (isset($decoded['_collection']) && $decoded['_collection'] !== $expectedCollection) {
                continue;
            }

            /** @var T $model */
            $model = ($this->modelClass)::fromArray($decoded);
            $records[] = $model->withPixelMeta(new PixelMeta(
                assetName: basename($path),
                assetPath: $path,
                width: $carrier->width(),
                height: $carrier->height(),
                capacityBytes: $carrier->capacity(),
                payloadBytes: strlen($plaintext),
            ));
        }

        // Nothing decrypted: the key is wrong, not the files.
        if ($authError !== null && $decryptedCount === 0) {
            throw $authError;
        }
        array_map(self::warnSkipped(...), $rejected);

        return $records;
    }

    public static function warnSkipped(string $path): void
    {
        error_log('[darky] skipped unreadable carrier: ' . basename($path));
    }

    /** @return ?T */
    public function find(string $id): ?PixelModel
    {
        $target = PixelModel::sanitizeId($id);
        foreach ($this->all() as $record) {
            if ($record->recordId() === $target) {
                return $record;
            }
        }
        return null;
    }

    /**
     * Filter records by attribute map or predicate closure.
     *
     * @param array<string, mixed>|callable(T): bool $criteria
     * @return list<T>
     */
    public function where(array|callable $criteria): array
    {
        $all = $this->all();
        if (is_callable($criteria)) {
            return array_values(array_filter($all, $criteria));
        }

        return array_values(array_filter($all, static function (PixelModel $item) use ($criteria): bool {
            $data = $item->toArray();
            foreach ($criteria as $field => $expected) {
                $actual = $data[$field] ?? null;
                if ($actual !== $expected) {
                    return false;
                }
            }
            return true;
        }));
    }

    /**
     * @param array<string, mixed>|callable(T): bool $criteria
     * @return ?T
     */
    public function first(array|callable $criteria): ?PixelModel
    {
        $matches = $this->where($criteria);
        return $matches[0] ?? null;
    }

    /** @param ?callable(T): bool $predicate */
    public function count(?callable $predicate = null): int
    {
        if ($predicate === null) {
            return count($this->all());
        }
        return count($this->where($predicate));
    }

    /**
     * @param ?callable(T, T): int $sorter
     * @return array{items: list<T>, total: int, page: int, perPage: int, pages: int}
     */
    public function paginate(int $page = 1, int $perPage = 10, ?callable $sorter = null): array
    {
        $items = $this->all();
        if ($sorter !== null) {
            usort($items, $sorter);
        }

        $total = count($items);
        $perPage = max(1, $perPage);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($pages, $page));
        $offset = ($page - 1) * $perPage;

        return [
            'items' => array_slice($items, $offset, $perPage),
            'total' => $total,
            'page' => $page,
            'perPage' => $perPage,
            'pages' => $pages,
        ];
    }

    /**
     * Encrypts and embeds a PixelModel into a lossless PNG in this collection.
     *
     * @param T $model
     * @return T
     */
    public function save(
        PixelModel $model,
        string $style = 'obsidian',
        bool $opaque = false,
        ?string $carrierImagePath = null,
        ?string $filename = null,
        bool $fitCarrier = true,
    ): PixelModel {
        $payload = $model->toArray();
        $payload['_collection'] = ($this->modelClass)::collection();
        $payload['_version'] = $payload['_version'] ?? 1;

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

        if (!is_dir($this->collectionDir) && !mkdir($this->collectionDir, 0755, true) && !is_dir($this->collectionDir)) {
            throw new \RuntimeException("Unable to create collection directory: {$this->collectionDir}");
        }

        // Replace existing carrier if record id already exists on disk
        $existing = $this->find($model->recordId());
        if ($existing !== null && $existing->pixelMeta !== null && is_file($existing->pixelMeta->assetPath)) {
            @unlink($existing->pixelMeta->assetPath);
        }

        $targetName = $filename ?? (
            $opaque
                ? 'node-' . substr(hash('sha256', $model->recordId() . random_bytes(16)), 0, 12) . '.png'
                : PixelModel::sanitizeId($model->recordId()) . '.png'
        );
        $dest = $this->collectionDir . '/' . $targetName;

        $carrier->encrypt($json, $this->binaryKey)->save($dest);

        return $model->withPixelMeta(new PixelMeta(
            assetName: basename($dest),
            assetPath: $dest,
            width: $carrier->width(),
            height: $carrier->height(),
            capacityBytes: $carrier->capacity(),
            payloadBytes: $payloadBytes,
        ));
    }

    public function delete(string $id): bool
    {
        $existing = $this->find($id);
        if ($existing === null || $existing->pixelMeta === null) {
            return false;
        }
        return is_file($existing->pixelMeta->assetPath) && @unlink($existing->pixelMeta->assetPath);
    }
}
