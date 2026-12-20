<?php
declare(strict_types=1);

namespace Darky\Http;

final class SecurityHeaders
{
    /** @return array<string, string> */
    public static function defaults(string $contentType = 'text/html; charset=utf-8'): array
    {
        return [
            'Content-Type' => $contentType,
            'Content-Security-Policy' => "default-src 'none'; style-src 'self' 'unsafe-inline'; img-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'",
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), interest-cohort=()',
            'Cache-Control' => 'no-store, max-age=0',
            'X-Robots-Tag' => 'noindex, nofollow',
        ];
    }
}
