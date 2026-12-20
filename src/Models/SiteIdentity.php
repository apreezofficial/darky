<?php
declare(strict_types=1);

namespace Darky\Models;

final class SiteIdentity
{
    /**
     * @param list<array{label: string, onion: string, status: string, note: string}> $mirrors
     */
    public function __construct(
        public readonly string $onionAddress,
        public readonly string $pgpFingerprint,
        public readonly string $pgpPublicKey,
        public readonly string $canaryDate,
        public readonly string $canaryStatement,
        public readonly array $mirrors,
        public readonly string $notice = '',
        public readonly string $assetPath = '',
        public readonly int $width = 0,
        public readonly int $height = 0,
        public readonly int $capacityBytes = 0,
        public readonly int $payloadBytes = 0,
    ) {}

    /** @return array<string, mixed> */
    public function toPayloadArray(): array
    {
        return [
            'kind' => 'identity',
            'version' => 1,
            'onion_address' => $this->onionAddress,
            'pgp_fingerprint' => $this->pgpFingerprint,
            'pgp_public_key' => $this->pgpPublicKey,
            'canary_date' => $this->canaryDate,
            'canary_statement' => $this->canaryStatement,
            'mirrors' => $this->mirrors,
            'notice' => $this->notice,
        ];
    }

    public static function fromPayloadArray(
        array $data,
        string $assetPath = '',
        int $width = 0,
        int $height = 0,
        int $capacityBytes = 0,
        int $payloadBytes = 0,
    ): self {
        $mirrors = [];
        if (isset($data['mirrors']) && is_array($data['mirrors'])) {
            foreach ($data['mirrors'] as $m) {
                if (!is_array($m)) {
                    continue;
                }
                $mirrors[] = [
                    'label' => trim((string) ($m['label'] ?? 'Mirror')),
                    'onion' => trim((string) ($m['onion'] ?? '')),
                    'status' => trim((string) ($m['status'] ?? 'ONLINE')),
                    'note' => trim((string) ($m['note'] ?? '')),
                ];
            }
        }

        return new self(
            onionAddress: trim((string) ($data['onion_address'] ?? '')),
            pgpFingerprint: trim((string) ($data['pgp_fingerprint'] ?? '')),
            pgpPublicKey: trim((string) ($data['pgp_public_key'] ?? '')),
            canaryDate: trim((string) ($data['canary_date'] ?? '')),
            canaryStatement: trim((string) ($data['canary_statement'] ?? '')),
            mirrors: $mirrors,
            notice: trim((string) ($data['notice'] ?? '')),
            assetPath: $assetPath,
            width: $width,
            height: $height,
            capacityBytes: $capacityBytes,
            payloadBytes: $payloadBytes,
        );
    }

    public static function fromJsonFile(string $path): self
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new \RuntimeException("Unable to read identity file: {$path}");
        }
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new \RuntimeException("Identity JSON must decode to an object: {$path}");
        }
        return self::fromPayloadArray($decoded);
    }
}
