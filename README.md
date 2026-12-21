# darky

> a dark web starter template with an encrypted, pixel-backed database.

**darky** is an experimental php starter kit for building privacy-focused `.onion` websites. instead of storing website content in conventional plaintext files or sql databases, it stores encrypted records inside lossless png images.

powered by [pillow-php](https://github.com/apreezofficial/pillow-php).

## what's inside?

- a terminal-inspired website interface with zero javascript and no external assets.
- an image-backed database with collections, models and a fluent query api.
- starter models for pages, directory listings, announcements, site identity and bulletin board messages.
- authenticated encryption using XChaCha20-Poly1305 and Argon2id passphrase keyrings (`vault/auth.png`).
- an optional zero-knowledge access gate with rate limiting, idle session timeout, and an authenticated plug-and-play pixel studio (`/?studio=1`).
- a command-line toolkit (`bin/darky`) for sealing vaults, purging plaintext drafts, scaffolding models, and inspecting image carriers.
- sample tor, nginx, and apache configurations plus a phpunit test suite.

## how it works

website records are serialized, encrypted and embedded into png pixels. the application reads and decrypts those records when rendering pages. the browser receives ordinary html; the image-backed storage applies to content at rest, not every part of the website.

## requirements

- php 8.2 or newer
- gd and sodium extensions
- composer

## getting started

```sh
git clone https://github.com/apreezofficial/darky.git
cd darky
composer install
composer setup
composer serve
```

open `http://127.0.0.1:8080` to explore the local starter site.

to seal the vault so no encryption key or plaintext drafts sit on disk (only encrypted `.png` images in `vault/`):

```sh
php bin/darky seal --passphrase="your-strong-passphrase" --purge-drafts --opaque
```

once sealed, visitors see only the access gate until an authenticated operator unlocks the node with the passphrase (via `vault/auth.png`) or 64-char hex key, unlocking the site and the plug-and-play studio (`/?studio=1`).

## project structure

| directory | purpose |
| --- | --- |
| `src/` | application logic, database and models |
| `public/` | web entry point and interface |
| `drafts/` | source content for local development |
| `vault/` | encrypted png-backed records |
| `bin/` | command-line toolkit |
| `tor/` | example tor configuration |
| `tests/` | automated tests |

## testing

```sh
composer test
```

## security and limitations

darky is an experimental project for exploring privacy-oriented web development, encryption and image-backed storage. it is not an audited anonymity or security solution. pixel embedding does not guarantee undetectability, and encrypted storage does not protect content after decryption or against a compromised server. image transformations may corrupt embedded records. keep encryption keys and private drafts out of version control.

## license

mit (as declared in `composer.json`).
