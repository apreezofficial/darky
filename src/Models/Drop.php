<?php
declare(strict_types=1);

namespace Darky\Models;

use Darky\Database\PixelMeta;
use Darky\Database\PixelModel;

final class Drop extends PixelModel
{
    public function __construct(
        public readonly string $id,
        public readonly string $handle,
        public readonly string $subject,
        public readonly string $message,
        public readonly bool $isPrivate,
        public readonly string $createdAt,
        public readonly string $assetName = '',
        public readonly string $assetPath = '',
        public readonly int $width = 0,
        public readonly int $height = 0,
        public readonly int $capacityBytes = 0,
        public readonly int $payloadBytes = 0,
    ) {}

    public static function collection(): string
    {
        return 'drops';
    }

    public function recordId(): string
    {
        return $this->id;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->toPayloadArray();
    }

    public static function fromArray(array $data): static
    {
        return self::fromPayloadArray($data);
    }

    public function withPixelMeta(PixelMeta $meta): static
    {
        $hydrated = new self(
            id: $this->id,
            handle: $this->handle,
            subject: $this->subject,
            message: $this->message,
            isPrivate: $this->isPrivate,
            createdAt: $this->createdAt,
            assetName: $meta->assetName,
            assetPath: $meta->assetPath,
            width: $meta->width,
            height: $meta->height,
            capacityBytes: $meta->capacityBytes,
            payloadBytes: $meta->payloadBytes,
        );
        $hydrated->pixelMeta = $meta;
        return $hydrated;
    }

    /** @return array<string, mixed> */
    public function toPayloadArray(): array
    {
        return [
            'kind' => 'drop',
            'version' => 1,
            'id' => $this->id,
            'handle' => $this->handle,
            'subject' => $this->subject,
            'message' => $this->message,
            'private' => $this->isPrivate,
            'created_at' => $this->createdAt,
        ];
    }

    public static function fromPayloadArray(
        array $data,
        string $assetName = '',
        string $assetPath = '',
        int $width = 0,
        int $height = 0,
        int $capacityBytes = 0,
        int $payloadBytes = 0,
    ): self {
        $drop = new self(
            id: self::sanitizeId((string) ($data['id'] ?? 'drop')),
            handle: trim((string) ($data['handle'] ?? 'anon')) ?: 'anon',
            subject: trim((string) ($data['subject'] ?? 'Untitled Drop')) ?: 'Untitled Drop',
            message: trim((string) ($data['message'] ?? '')),
            isPrivate: (bool) ($data['private'] ?? false),
            createdAt: trim((string) ($data['created_at'] ?? '')),
            assetName: $assetName,
            assetPath: $assetPath,
            width: $width,
            height: $height,
            capacityBytes: $capacityBytes,
            payloadBytes: $payloadBytes,
        );
        $drop->pixelMeta = new PixelMeta($assetName, $assetPath, $width, $height, $capacityBytes, $payloadBytes);
        return $drop;
    }
}
