<?php
declare(strict_types=1);

namespace Darky\Database;

final class PixelMeta
{
    public function __construct(
        public readonly string $assetName = '',
        public readonly string $assetPath = '',
        public readonly int $width = 0,
        public readonly int $height = 0,
        public readonly int $capacityBytes = 0,
        public readonly int $payloadBytes = 0,
    ) {}

    public function utilizationPercent(): float
    {
        if ($this->capacityBytes <= 0) {
            return 0.0;
        }
        return round(($this->payloadBytes / $this->capacityBytes) * 100, 1);
    }
}
