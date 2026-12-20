---
slug: tor-deployment
title: Deploying as a Tor Onion Service
summary: Checklist for running Darky behind a v3 .onion hidden service with zero external leaks.
order: 3
published_at: 2026-12-19
tags: tor, onion, hardening
---

# Deploying on Tor (v3 Hidden Service)

Darky is designed from the ground up to avoid common hidden-service fingerprinting and deanonymization leaks.

## Built-In Protections

- **Zero external origins**: No third-party fonts, CDNs, scripts, or external images.
- **Zero JavaScript**: Works in Tor Browser **Safest** security level without warnings or degraded features.
- **Hardened HTTP headers**: Strict `Content-Security-Policy`, `Referrer-Policy: no-referrer`, `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`, and `Cache-Control: no-store`.
- **Opaque carrier filenames**: Pack with `--opaque` so even filenames in `vault/` (`node-a9c31f02e4b1.png`) do not leak page slugs.

## Sample `torrc` Binding

Bind your PHP server strictly to `127.0.0.1` so it is never exposed on public network interfaces:

```sh
php -S 127.0.0.1:8080 -t public public/router.php
```

Then configure Tor (see `tor/torrc.example`):

```text
HiddenServiceDir /var/lib/tor/darky_service/
HiddenServiceVersion 3
HiddenServicePort 80 127.0.0.1:8080
```

Before deploying to production, delete or exclude `drafts/` on the server so only the encrypted `vault/*.png` carriers exist on disk.
