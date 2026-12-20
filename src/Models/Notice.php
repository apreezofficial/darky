<?php
declare(strict_types=1);

namespace Darky\Models;

use Darky\Database\PixelModel;

/**
 * Starter model for signed node bulletins, alerts, and changelog notices stored inside PNG pixels.
 */
final class Notice extends PixelModel
{
    public function __construct(
        public readonly string $id,
        public readonly string $title,
        public readonly string $severity,
        public readonly string $body,
        public readonly string $author = 'sysop',
        public readonly bool $pinned = false,
        public readonly string $publishedAt = '',
    ) {}

    public static function collection(): string
    {
        return 'notices';
    }

    public function recordId(): string
    {
        return $this->id;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'kind' => 'notice',
            'id' => $this->id,
            'title' => $this->title,
            'severity' => $this->severity,
            'body' => $this->body,
            'author' => $this->author,
            'pinned' => $this->pinned,
            'published_at' => $this->publishedAt,
        ];
    }

    public static function fromArray(array $data): static
    {
        $severity = strtoupper(trim((string) ($data['severity'] ?? 'INFO')));
        if (!in_array($severity, ['INFO', 'WARN', 'ALERT'], true)) {
            $severity = 'INFO';
        }

        return new self(
            id: self::sanitizeId((string) ($data['id'] ?? $data['title'] ?? 'notice')),
            title: trim((string) ($data['title'] ?? 'Notice')),
            severity: $severity,
            body: trim((string) ($data['body'] ?? '')),
            author: trim((string) ($data['author'] ?? 'sysop')) ?: 'sysop',
            pinned: (bool) ($data['pinned'] ?? false),
            publishedAt: trim((string) ($data['published_at'] ?? gmdate('Y-m-d'))),
        );
    }
}
