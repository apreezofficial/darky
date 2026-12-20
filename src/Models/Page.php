<?php
declare(strict_types=1);

namespace Darky\Models;

use Darky\Database\PixelMeta;
use Darky\Database\PixelModel;

final class Page extends PixelModel
{
    /** @param list<string> $tags */
    public function __construct(
        public readonly string $slug,
        public readonly string $title,
        public readonly string $summary,
        public readonly int $order,
        public readonly string $publishedAt,
        public readonly array $tags,
        public readonly string $body,
        public readonly string $format = 'markdown',
        public readonly string $assetName = '',
        public readonly string $assetPath = '',
        public readonly int $width = 0,
        public readonly int $height = 0,
        public readonly int $capacityBytes = 0,
        public readonly int $payloadBytes = 0,
    ) {}

    public static function collection(): string
    {
        return 'pages';
    }

    public function recordId(): string
    {
        return $this->slug;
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
            slug: $this->slug,
            title: $this->title,
            summary: $this->summary,
            order: $this->order,
            publishedAt: $this->publishedAt,
            tags: $this->tags,
            body: $this->body,
            format: $this->format,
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
            'kind' => 'page',
            'version' => 1,
            'slug' => $this->slug,
            'title' => $this->title,
            'summary' => $this->summary,
            'order' => $this->order,
            'published_at' => $this->publishedAt,
            'tags' => array_values($this->tags),
            'format' => $this->format,
            'body' => $this->body,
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
        $slug = self::sanitizeSlug((string) ($data['slug'] ?? 'untitled'));
        $title = trim((string) ($data['title'] ?? $slug));
        $summary = trim((string) ($data['summary'] ?? ''));
        $order = (int) ($data['order'] ?? 100);
        $publishedAt = trim((string) ($data['published_at'] ?? ''));
        $format = (string) ($data['format'] ?? 'markdown');
        if (!in_array($format, ['markdown', 'text'], true)) {
            $format = 'markdown';
        }
        $body = (string) ($data['body'] ?? '');

        $rawTags = $data['tags'] ?? [];
        $tags = [];
        if (is_array($rawTags)) {
            foreach ($rawTags as $tag) {
                $t = trim((string) $tag);
                if ($t !== '') {
                    $tags[] = $t;
                }
            }
        }

        $page = new self(
            slug: $slug,
            title: $title !== '' ? $title : $slug,
            summary: $summary,
            order: $order,
            publishedAt: $publishedAt,
            tags: $tags,
            body: $body,
            format: $format,
            assetName: $assetName,
            assetPath: $assetPath,
            width: $width,
            height: $height,
            capacityBytes: $capacityBytes,
            payloadBytes: $payloadBytes,
        );
        $page->pixelMeta = new PixelMeta($assetName, $assetPath, $width, $height, $capacityBytes, $payloadBytes);
        return $page;
    }

    public static function fromDraftFile(string $path): self
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new \RuntimeException("Unable to read draft file: {$path}");
        }

        $raw = (string) file_get_contents($path);
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $baseName = pathinfo($path, PATHINFO_FILENAME);

        if ($ext === 'json') {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($decoded)) {
                throw new \RuntimeException("Draft JSON must decode to an object: {$path}");
            }
            $decoded['slug'] ??= self::defaultSlugFromFilename($baseName);
            return self::fromPayloadArray($decoded);
        }

        [$meta, $body] = self::parseFrontmatter($raw);

        $defaultOrder = 100;
        if (preg_match('/^(\d+)[-_]/', $baseName, $m) === 1) {
            $defaultOrder = (int) $m[1];
        }

        $slug = (string) ($meta['slug'] ?? self::defaultSlugFromFilename($baseName));
        $title = (string) ($meta['title'] ?? ucwords(str_replace('-', ' ', $slug)));
        $summary = (string) ($meta['summary'] ?? '');
        $order = isset($meta['order']) ? (int) $meta['order'] : $defaultOrder;
        $publishedAt = (string) ($meta['published_at'] ?? gmdate('Y-m-d'));
        $format = (string) ($meta['format'] ?? 'markdown');

        $tags = [];
        if (isset($meta['tags'])) {
            $rawTags = trim((string) $meta['tags'], "[] \t\n\r");
            foreach (explode(',', $rawTags) as $part) {
                $t = trim($part, " \t\"'");
                if ($t !== '') {
                    $tags[] = $t;
                }
            }
        }

        return self::fromPayloadArray([
            'slug' => $slug,
            'title' => $title,
            'summary' => $summary,
            'order' => $order,
            'published_at' => $publishedAt,
            'tags' => $tags,
            'format' => $format,
            'body' => ltrim($body, "\r\n"),
        ]);
    }

    public static function sanitizeSlug(string $value): string
    {
        return self::sanitizeId($value);
    }

    private static function defaultSlugFromFilename(string $baseName): string
    {
        $withoutPrefix = preg_replace('/^\d+[-_]+/', '', $baseName) ?? $baseName;
        return self::sanitizeSlug($withoutPrefix);
    }

    /** @return array{0: array<string, string>, 1: string} */
    private static function parseFrontmatter(string $raw): array
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $raw);
        if (!preg_match('/\A---\n(.*?)\n---\n?(.*)\z/s', $normalized, $matches)) {
            return [[], $normalized];
        }

        $meta = [];
        foreach (explode("\n", $matches[1]) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $colon = strpos($line, ':');
            if ($colon === false) {
                continue;
            }
            $key = strtolower(trim(substr($line, 0, $colon)));
            $val = trim(substr($line, $colon + 1));
            if (
                strlen($val) >= 2 &&
                (($val[0] === '"' && $val[-1] === '"') || ($val[0] === "'" && $val[-1] === "'"))
            ) {
                $val = substr($val, 1, -1);
            }
            $meta[$key] = $val;
        }

        return [$meta, $matches[2]];
    }
}
