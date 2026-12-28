<?php
declare(strict_types=1);

namespace Darky\Http;

/**
 * Lightweight file-backed sliding-window rate limiter for gate unlock attempts.
 */
final class RateLimiter
{
    public function __construct(
        private readonly string $storageDir,
        private readonly int $maxAttempts = 5,
        private readonly int $lockoutSeconds = 60,
    ) {}

    public function check(string $bucketKey): ?int
    {
        $data = $this->readState($bucketKey);
        $now = time();
        if ($data['locked_until'] > $now) {
            return $data['locked_until'] - $now;
        }
        return null;
    }

    public function recordFailure(string $bucketKey): ?int
    {
        $data = $this->readState($bucketKey);
        $now = time();

        if ($data['locked_until'] > $now) {
            return $data['locked_until'] - $now;
        }

        if ($now - $data['first_at'] > $this->lockoutSeconds) {
            $data = ['attempts' => 0, 'first_at' => $now, 'locked_until' => 0];
        }

        $data['attempts']++;
        if ($data['attempts'] >= $this->maxAttempts) {
            $data['locked_until'] = $now + $this->lockoutSeconds;
        }

        $this->writeState($bucketKey, $data);
        return $data['locked_until'] > $now ? $this->lockoutSeconds : null;
    }

    public function clear(string $bucketKey): void
    {
        $path = $this->pathFor($bucketKey);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    /**
     * Remembers a browser that has unlocked the vault, so other visitors sharing its IP
     * (everyone, behind Tor) cannot lock it out.
     */
    public function trustDevice(): string
    {
        $token = bin2hex(random_bytes(32));
        if (!is_dir($this->storageDir)) {
            @mkdir($this->storageDir, 0700, true);
        }
        @touch($this->devicePath($token));
        return $token;
    }

    public function isTrustedDevice(string $token): bool
    {
        return preg_match('/^[0-9a-f]{64}$/', $token) === 1 && is_file($this->devicePath($token));
    }

    private function devicePath(string $token): string
    {
        return rtrim($this->storageDir, '/') . '/darky-device-' . hash('sha256', $token);
    }

    /** @return array{attempts: int, first_at: int, locked_until: int} */
    private function readState(string $bucketKey): array
    {
        $path = $this->pathFor($bucketKey);
        if (!is_file($path)) {
            return ['attempts' => 0, 'first_at' => time(), 'locked_until' => 0];
        }
        $raw = @file_get_contents($path);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            return ['attempts' => 0, 'first_at' => time(), 'locked_until' => 0];
        }
        return [
            'attempts' => (int) ($decoded['attempts'] ?? 0),
            'first_at' => (int) ($decoded['first_at'] ?? time()),
            'locked_until' => (int) ($decoded['locked_until'] ?? 0),
        ];
    }

    /** @param array{attempts: int, first_at: int, locked_until: int} $state */
    private function writeState(string $bucketKey, array $state): void
    {
        if (!is_dir($this->storageDir)) {
            @mkdir($this->storageDir, 0700, true);
        }
        @file_put_contents($this->pathFor($bucketKey), json_encode($state), LOCK_EX);
    }

    private function pathFor(string $bucketKey): string
    {
        return rtrim($this->storageDir, '/') . '/darky-rl-' . hash('sha256', $bucketKey) . '.json';
    }
}
