<?php
declare(strict_types=1);

namespace Darky\Database;

abstract class PixelModel
{
    public ?PixelMeta $pixelMeta = null;

    abstract public static function collection(): string;

    abstract public function recordId(): string;

    /** @return array<string, mixed> */
    abstract public function toArray(): array;

    abstract public static function fromArray(array $data): static;

    public function withPixelMeta(PixelMeta $meta): static
    {
        $clone = clone $this;
        $clone->pixelMeta = $meta;
        return $clone;
    }

    public static function sanitizeId(string $value): string
    {
        $clean = strtolower(trim($value));
        $clean = preg_replace('/[^a-z0-9_-]+/', '-', $clean) ?? '';
        $clean = trim($clean, '-_');
        return $clean !== '' ? $clean : 'record-' . bin2hex(random_bytes(4));
    }
}
