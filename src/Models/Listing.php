<?php
declare(strict_types=1);

namespace Darky\Models;

use Darky\Database\PixelModel;

/**
 * Starter model for onion directory / hidden service / resource listings stored inside PNG pixels.
 */
final class Listing extends PixelModel
{
    public function __construct(
        public readonly string $id,
        public readonly string $title,
        public readonly string $category,
        public readonly string $onionUrl,
        public readonly string $summary,
        public readonly string $pgpFingerprint = '',
        public readonly string $status = 'ONLINE',
        public readonly bool $featured = false,
        public readonly string $createdAt = '',
    ) {}

    public static function collection(): string
    {
        return 'listings';
    }

    public function recordId(): string
    {
        return $this->id;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'kind' => 'listing',
            'id' => $this->id,
            'title' => $this->title,
            'category' => $this->category,
            'onion_url' => $this->onionUrl,
            'summary' => $this->summary,
            'pgp_fingerprint' => $this->pgpFingerprint,
            'status' => $this->status,
            'featured' => $this->featured,
            'created_at' => $this->createdAt,
        ];
    }

    public static function fromArray(array $data): static
    {
        return new self(
            id: self::sanitizeId((string) ($data['id'] ?? $data['title'] ?? 'listing')),
            title: trim((string) ($data['title'] ?? 'Untitled Listing')),
            category: strtolower(trim((string) ($data['category'] ?? 'service'))) ?: 'service',
            onionUrl: trim((string) ($data['onion_url'] ?? '')),
            summary: trim((string) ($data['summary'] ?? '')),
            pgpFingerprint: trim((string) ($data['pgp_fingerprint'] ?? '')),
            status: strtoupper(trim((string) ($data['status'] ?? 'ONLINE'))) ?: 'ONLINE',
            featured: (bool) ($data['featured'] ?? false),
            createdAt: trim((string) ($data['created_at'] ?? gmdate('Y-m-d'))),
        );
    }
}
