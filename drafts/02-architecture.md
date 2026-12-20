---
slug: architecture
title: Pixel Storage & Crypto Architecture
summary: Inside the PLW1 steganographic frame format, carrier sizing, and zero-knowledge key-gate mode.
order: 2
published_at: 2026-12-19
tags: architecture, cryptography, plw1
---

# Inside the Pixel Pipeline

Darky builds directly on `apreezofficial/pillow-php`, pairing `Pillow\Crypto` (libsodium XChaCha20-Poly1305 AEAD) with `Pillow\Steganography` (`PLW1` lossless RGB LSB embedding).

## Frame Layout

1. **Envelope**: Page metadata and content are serialized to canonical UTF-8 JSON.
2. **Encryption**: `Pillow\Crypto::encrypt()` prepends a fresh 24-byte random nonce and seals the JSON with `pillow-php:v1` associated data and a 16-byte Poly1305 authentication tag.
3. **Steganography**: `Pillow\Steganography` writes an 8-byte `PLW1` header + big-endian length followed by the encrypted bytes across the LSBs of R, G, and B channels.

## Server Modes

- **Server-Decrypted Vault (`DARKY_GATE=false`)**: The server holds `DARKY_KEY` in `.env` (outside version control) and decrypts `vault/*.png` on demand while keeping disk storage free of plaintext documents.
- **Zero-Knowledge Gate (`DARKY_GATE=true`)**: Leave `DARKY_KEY` blank on the server. Visitors authenticate by submitting the 64-character hex key, which is validated directly by decrypting the PNG pixels—no password hash is stored anywhere.

> Note: Sequential RGB LSB embedding provides authenticated confidentiality of the content, not statistical undetectability against dedicated steganalysis. Never recompress carrier PNGs to JPEG or WebP.
