<?php
declare(strict_types=1);

namespace Darky\Http;

final class Response
{
    /** @param array<string, string> $headers */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body = '',
        public readonly ?string $filePath = null,
    ) {}

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header("{$name}: {$value}");
        }
        if ($this->filePath !== null && is_file($this->filePath)) {
            readfile($this->filePath);
            return;
        }
        echo $this->body;
    }
}
