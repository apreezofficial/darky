---
slug: welcome
title: Signal in the Pixels
summary: How Darky replaces plain-text pages and databases with authenticated XChaCha20-Poly1305 pixel payloads.
order: 1
published_at: 2026-12-19
tags: overview, pillow-php, steganography
---

# Welcome to Darky

Every page you are reading right now was **not** loaded from an HTML file, a Markdown document on the server, or a SQL database.

Instead, its entire payload—title, route slug, tags, metadata, and Markdown body—was encrypted with **XChaCha20-Poly1305** and embedded bit-by-bit into the least significant bits of a lossless PNG image inside `vault/`.

## Why Pixel Storage?

- **Zero plaintext at rest**: Inspecting `vault/` only reveals PNG image files. Without the 32-byte key, the embedded ciphertext is indistinguishable from random noise.
- **Zero-JS Tor compatibility**: Rendering happens server-side in PHP with strict Content Security Policy (`default-src 'none'`), so everything works in **Tor Browser Safest mode** with JavaScript completely disabled.
- **Portable carriers**: You can download any carrier PNG on this site and inspect or decrypt it offline using `php bin/darky inspect` or the built-in [Pixel Inspector](/?inspect=1).

## Quick Authoring Loop

```sh
# 1. Write or edit a draft in drafts/
# 2. Pack all drafts into encrypted PNG carriers in vault/
php bin/darky build --opaque

# 3. Remove plaintext drafts from production servers before deploying
```

Proceed to [Pixel Architecture](/?p=architecture) or [Tor Onion Deployment](/?p=tor-deployment) to explore the rest of the template.
