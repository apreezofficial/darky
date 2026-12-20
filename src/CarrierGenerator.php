<?php
declare(strict_types=1);

namespace Darky;

final class CarrierGenerator
{
    public const STYLES = ['obsidian', 'nebula', 'horizon', 'matrix'];

    /**
     * Generates a lossless truecolor PNG sized to hold at least $payloadBytes of plaintext.
     *
     * Pillow\Steganography capacity = intdiv(width * height * 3, 8) - 48.
     */
    public static function generatePngBytes(int $payloadBytes, string $style = 'obsidian'): string
    {
        if (!in_array($style, self::STYLES, true)) {
            $style = 'obsidian';
        }

        // Add comfortable headroom so carrier size is never tight and doesn't leak exact byte lengths.
        $targetCapacity = max(4096, (int) ceil($payloadBytes * 1.65) + 1024);
        $neededPixels = (int) ceil((($targetCapacity + 48) * 8) / 3);

        // 16:10 aspect ratio starting from at least 320x200
        $height = max(200, (int) ceil(sqrt($neededPixels / 1.6)));
        $width = max(320, (int) ceil($height * 1.6));

        // Round up to multiples of 8 for clean geometry
        $width = (int) (ceil($width / 8) * 8);
        $height = (int) (ceil($height / 8) * 8);

        $img = imagecreatetruecolor($width, $height);
        if ($img === false) {
            throw new \RuntimeException('Failed to allocate carrier GD image.');
        }

        imagealphablending($img, false);
        imagesavealpha($img, true);

        $seed = random_int(1, 99999);
        self::paintBackdrop($img, $width, $height, $style, $seed);

        ob_start();
        try {
            $ok = imagepng($img);
            $bytes = ob_get_contents();
        } finally {
            ob_end_clean();
        }

        if (!$ok || !is_string($bytes) || $bytes === '') {
            throw new \RuntimeException('Failed to encode generated carrier PNG.');
        }

        return $bytes;
    }

    private static function paintBackdrop(\GdImage $img, int $width, int $height, string $style, int $seed): void
    {
        [$c1, $c2, $accent] = match ($style) {
            'nebula' => [[10, 12, 24], [32, 18, 56], [124, 58, 237]],
            'horizon' => [[9, 14, 20], [16, 40, 56], [14, 165, 233]],
            'matrix' => [[6, 14, 10], [12, 34, 22], [34, 197, 94]],
            default => [[8, 10, 14], [22, 26, 36], [148, 163, 184]],
        };

        $phaseA = ($seed % 360) * 0.01745;
        $phaseB = (($seed * 7) % 360) * 0.01745;

        for ($y = 0; $y < $height; $y++) {
            $ty = $y / max(1, $height - 1);
            $wave = 0.5 + 0.5 * sin($ty * 4.2 + $phaseA);

            for ($x = 0; $x < $width; $x++) {
                $tx = $x / max(1, $width - 1);
                $mix = 0.55 * $ty + 0.25 * $tx + 0.20 * $wave * cos($tx * 3.5 + $phaseB);
                $mix = max(0.0, min(1.0, $mix));

                // Subtle organic grain so LSBs blend naturally into textured gradients
                $grain = (($x * 73856093 ^ $y * 19349663 ^ $seed * 83492791) & 7) - 3;

                $r = (int) round($c1[0] + ($c2[0] - $c1[0]) * $mix);
                $g = (int) round($c1[1] + ($c2[1] - $c1[1]) * $mix);
                $b = (int) round($c1[2] + ($c2[2] - $c1[2]) * $mix);

                // Faint topographic contour lines
                $contour = abs(sin(($tx * 6.0 + $ty * 4.0) * M_PI + $phaseA));
                if ($contour < 0.035) {
                    $r = (int) round($r * 0.75 + $accent[0] * 0.25);
                    $g = (int) round($g * 0.75 + $accent[1] * 0.25);
                    $b = (int) round($b * 0.75 + $accent[2] * 0.25);
                }

                // Subtle grid tick every 32px
                if (($x % 32 === 0 && $y % 8 === 0) || ($y % 32 === 0 && $x % 8 === 0)) {
                    $r += 6;
                    $g += 6;
                    $b += 8;
                }

                $r = max(0, min(255, $r + $grain));
                $g = max(0, min(255, $g + $grain));
                $b = max(0, min(255, $b + $grain));

                imagesetpixel($img, $x, $y, ($r << 16) | ($g << 8) | $b);
            }
        }
    }
}
