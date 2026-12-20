# darky

A dark web starter template & pixel-backed database framework where **pages, directory listings, node bulletins, PGP/canary identity, mirror lists, and dead-drop BBS messages** are encrypted with **XChaCha20-Poly1305** and embedded directly into lossless PNG pixels instead of plain text or SQL — powered by [`apreezofficial/pillow-php`](https://github.com/apreezofficial/pillow-php).

## Pixel Database & Starter Models

Instead of MySQL, SQLite, or Markdown files at rest, `darky` stores every record inside its own encrypted PNG inside `vault/<collection>/*.png`:

- **`Darky\Database\PixelDatabase` & `PixelQuery`**: Fluent encrypted collection API (`all()`, `find()`, `where()`, `first()`, `count()`, `paginate()`, `save()`, `delete()`).
- **Included Starter Models (`src/Models/`)**:
  - `Page` (`vault/pages/*.png`) — Markdown/text pages with slug, order, tags, and summary.
  - `Listing` (`vault/listings/*.png`) — Onion directory / hidden service / resource entries (`/?directory=1`).
  - `Notice` (`vault/notices/*.png`) — Signed bulletins & alerts displayed on the home terminal.
  - `Drop` (`vault/drops/*.png`) — Public BBS board posts & private operator dead-drops (`/?drops=1`).
  - `SiteIdentity` (`vault/identity.png`) — `.onion` address, PGP fingerprint & public key, Warrant Canary, and mirror list (`/?pgp=1`, `/?mirrors=1`).

```php
$db = $vault->db($binaryKey);

// Query verified listings stored in PNG pixels
$verified = $db->listings()->where(['status' => 'VERIFIED']);

// Save a new encrypted listing into vault/listings/
$db->listings()->save(new \Darky\Models\Listing(
    id: 'my-node',
    title: 'My Onion Node',
    category: 'service',
    onionUrl: 'examplev3.onion',
    summary: 'Stored only in PNG pixels.',
));
```

Scaffold your own model in one command:

```sh
php bin/darky make:model Thread
```

## Features

- **Classic `.onion` Terminal BBS UI (Strictly Zero-JS)**:
  - Works out of the box in **Tor Browser Safest mode** (JavaScript disabled) and terminal browsers (`lynx`/`w3m`).
  - Zero external fonts, CDNs, or third-party requests.
  - Hardened HTTP headers (`Content-Security-Policy: default-src 'none'`, `Referrer-Policy: no-referrer`, `X-Frame-Options: DENY`, `Cache-Control: no-store`).
- **Zero-Knowledge Key Gate (`DARKY_GATE=true`)**:
  - Leave `DARKY_KEY` blank on the server; visitors unlock the node using the 64-character hex key, verified cryptographically by decrypting the pixel vault.

## Requirements

- PHP 8.2+ with `ext-gd` and `ext-sodium`
- Composer

## Quickstart

```sh
composer install
composer setup
composer serve
```

Then open `http://127.0.0.1:8080`.

`composer setup` creates `.env`, generates a fresh 256-bit `DARKY_KEY`, packs `drafts/identity.json`, `drafts/listings.json`, `drafts/notices.json`, `drafts/*.md`, and seeds an initial BBS drop into `vault/`.

## CLI Usage (`bin/darky`)

```sh
# Generate a new 32-byte (64 hex chars) key (add --write to update .env)
php bin/darky keygen --write

# Seed all pixel collections from drafts/
php bin/darky db:seed

# Show PNG counts, payload bytes, and capacity per collection
php bin/darky db:status

# Scaffold a new PixelModel class in src/Models/
php bin/darky make:model Vendor

# Pack a single draft or identity.json (use --opaque for anonymized node-<hash>.png filenames)
php bin/darky pack drafts/01-welcome.md --opaque

# Inspect a PNG's dimensions, capacity, and PLW1 header (decrypts if key available)
php bin/darky inspect vault/pages/01-welcome.png

# Unpack a carrier PNG back into Markdown with frontmatter
php bin/darky unpack vault/pages/01-welcome.png

# List decrypted pages, identity carrier, and collection totals
php bin/darky list

# Decrypt all dead-drops & BBS posts (including private operator drops)
php bin/darky drops
```

## Deploying Behind Tor (v3 Onion Service)

1. Edit `drafts/identity.json` with your real `.onion` v3 address, PGP public key, signed canary, and mirrors.
2. Pack with anonymized filenames:
   ```sh
   php bin/darky build --opaque
   ```
3. Remove `drafts/` on the production server so only encrypted `vault/**/*.png` carriers exist on disk.
4. Bind PHP strictly to loopback (`127.0.0.1:8080`) and point Tor's `HiddenServicePort` at it (see [`tor/torrc.example`](tor/torrc.example)).

## Running Tests

```sh
composer test
```

## Security Notes & Limitations

- Built on [`pillow-php`](https://github.com/apreezofficial/pillow-php): sequential RGB LSB embedding provides authenticated confidentiality of the embedded payload, **not** statistical undetectability against dedicated steganalysis.
- Always keep carrier images as **lossless PNGs**; resizing, JPEG/WebP conversion, or image optimization proxies will destroy embedded payloads.
- Do not commit `.env` or private plaintext drafts to public repositories.
