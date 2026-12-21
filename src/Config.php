<?php
declare(strict_types=1);

namespace Darky;

use Pillow\Crypto;

final class Config
{
    public function __construct(
        public readonly string $rootDir,
        public readonly string $siteName,
        public readonly string $tagline,
        public readonly string $onionAddress,
        public readonly string $keyHex,
        public readonly bool $gateEnabled,
        public readonly string $vaultDir,
        public readonly bool $showCarriers,
        public readonly bool $allowDrops = true,
        public readonly int $maxDrops = 100,
        public readonly bool $studioEnabled = true,
        public readonly int $sessionTtl = 1800,
    ) {}

    public static function load(string $rootDir): self
    {
        $rootDir = rtrim($rootDir, '/\\');
        $envFile = $rootDir . '/.env';
        $fileVars = is_file($envFile) && is_readable($envFile)
            ? self::parseEnvFile($envFile)
            : [];

        $get = static function (string $key, string $default = '') use ($fileVars): string {
            $envVal = getenv($key);
            if (is_string($envVal) && $envVal !== '') {
                return $envVal;
            }
            if (isset($_ENV[$key]) && is_string($_ENV[$key]) && $_ENV[$key] !== '') {
                return $_ENV[$key];
            }
            return $fileVars[$key] ?? $default;
        };

        $vaultSetting = $get('DARKY_VAULT_DIR', 'vault');
        $vaultDir = str_starts_with($vaultSetting, '/')
            ? rtrim($vaultSetting, '/')
            : $rootDir . '/' . trim($vaultSetting, '/');

        return new self(
            rootDir: $rootDir,
            siteName: $get('DARKY_SITE_NAME', 'DARKY // ONION NODE'),
            tagline: $get('DARKY_TAGLINE', 'Zero-plaintext dark web starter powered by PNG pixel steganography.'),
            onionAddress: $get('DARKY_ONION_ADDRESS', 'unconfigured.onion'),
            keyHex: trim($get('DARKY_KEY', '')),
            gateEnabled: self::toBool($get('DARKY_GATE', 'false')),
            vaultDir: $vaultDir,
            showCarriers: self::toBool($get('DARKY_SHOW_CARRIERS', 'true')),
            allowDrops: self::toBool($get('DARKY_ALLOW_DROPS', 'true')),
            maxDrops: max(1, (int) $get('DARKY_MAX_DROPS', '100')),
            studioEnabled: self::toBool($get('DARKY_STUDIO', 'true')),
            sessionTtl: max(60, (int) $get('DARKY_SESSION_TTL', '1800')),
        );
    }

    public function hasServerKey(): bool
    {
        return $this->keyHex !== '';
    }

    public function serverBinaryKey(): ?string
    {
        if (!$this->hasServerKey()) {
            return null;
        }
        return Crypto::keyFromHex($this->keyHex);
    }

    /** @return array<string, string> */
    public static function parseEnvFile(string $path): array
    {
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return [];
        }

        $vars = [];
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            $pos = strpos($trimmed, '=');
            if ($pos === false) {
                continue;
            }
            $name = trim(substr($trimmed, 0, $pos));
            $value = trim(substr($trimmed, $pos + 1));

            if (
                strlen($value) >= 2 &&
                (($value[0] === '"' && $value[-1] === '"') || ($value[0] === "'" && $value[-1] === "'"))
            ) {
                $value = substr($value, 1, -1);
            }
            if ($name !== '') {
                $vars[$name] = $value;
            }
        }
        return $vars;
    }

    private static function toBool(string $value): bool
    {
        return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
    }
}
