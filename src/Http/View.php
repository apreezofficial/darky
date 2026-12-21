<?php
declare(strict_types=1);

namespace Darky\Http;

use Darky\Config;
use Darky\Markdown;
use Darky\Models\Drop;
use Darky\Models\Listing;
use Darky\Models\Notice;
use Darky\Models\Page;
use Darky\Models\SiteIdentity;

final class View
{
    public static function h(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * @param array{
     *     siteName: string,
     *     tagline: string,
     *     onionAddress: string,
     *     canaryDate: string,
     *     isGated: bool,
     *     isUnlocked: bool,
     *     studioAvailable?: bool,
     *     dropCount: int,
     *     activeTab: string,
     *     csrfToken: string
     * } $ctx
     */
    public static function layout(string $title, string $contentHtml, array $ctx): string
    {
        $siteName = self::h($ctx['siteName']);
        $tagline = self::h($ctx['tagline']);
        $onion = self::h($ctx['onionAddress']);
        $pageTitle = self::h($title) . ' — ' . $siteName;
        $csrf = self::h($ctx['csrfToken']);
        $tab = $ctx['activeTab'];

        $lockButton = '';
        if ($ctx['isGated'] && $ctx['isUnlocked']) {
            $lockButton = '<form method="post" action="/?action=lock" class="inline-form">'
                . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
                . '<button type="submit" class="btn btn-danger">LOCK</button>'
                . '</form>';
        }

        $gateBadge = $ctx['isGated']
            ? ($ctx['isUnlocked'] ? '<span class="pill pill-ok">GATE: UNLOCKED</span>' : '<span class="pill pill-warn">GATE: LOCKED</span>')
            : '<span class="pill pill-ok">VAULT: ONLINE</span>';

        $canaryPill = $ctx['canaryDate'] !== ''
            ? '<span class="pill pill-info">CANARY: ' . self::h($ctx['canaryDate']) . '</span>'
            : '';

        $navLink = static function (string $href, string $label, string $id) use ($tab): string {
            $cls = $tab === $id ? 'nav-item active' : 'nav-item';
            return '<a href="' . $href . '" class="' . $cls . '">[ ' . $label . ' ]</a>';
        };

        $navHtml = $navLink('/', 'INDEX', 'index')
            . $navLink('/?directory=1', 'DIRECTORY', 'directory')
            . $navLink('/?drops=1', 'DROPS (' . $ctx['dropCount'] . ')', 'drops')
            . $navLink('/?pgp=1', 'PGP &amp; CANARY', 'pgp')
            . $navLink('/?mirrors=1', 'MIRRORS', 'mirrors')
            . $navLink('/?inspect=1', 'INSPECTOR', 'inspect')
            . (!empty($ctx['studioAvailable']) ? $navLink('/?studio=1', 'STUDIO', 'studio') : '');

        return <<<HTML
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{$pageTitle}</title>
    <link rel="stylesheet" href="/assets/style.css">
</head>
<body>
<div class="shell">
    <div class="sysbar">
        <div class="sysbar-left">
            <span class="pill pill-onion">ONION: {$onion}</span>
            <span class="pill">CIPHER: XChaCha20-Poly1305 / PLW1</span>
            <span class="pill">JS: DISABLED (TOR SAFEST)</span>
        </div>
        <div class="sysbar-right">
            {$canaryPill}
            {$gateBadge}
            {$lockButton}
        </div>
    </div>

    <header class="topbar">
        <div class="brand">
            <a href="/" class="brand-name">{$siteName}</a>
            <p class="brand-tag">{$tagline}</p>
        </div>
        <nav class="nav" aria-label="Primary">
            {$navHtml}
        </nav>
    </header>

    <main class="main">
        {$contentHtml}
    </main>

    <footer class="footer">
        <span>DARKY BBS // PIXEL-BACKED STORAGE AT REST // ZERO SQL // ZERO JAVASCRIPT</span>
        <span>POWERED BY <code>pillow-php</code></span>
    </footer>
</div>
</body>
</html>
HTML;
    }

    /**
     * @param list<Page> $pages
     * @param list<Notice> $notices
     * @param list<Drop> $recentDrops
     */
    public static function index(
        Config $config,
        array $pages,
        ?SiteIdentity $identity,
        array $notices,
        array $recentDrops,
        int $rawPngCount,
        int $rawDropCount,
        int $listingCount,
    ): string {
        $totalPayload = 0;
        $totalCapacity = 0;
        foreach ($pages as $p) {
            $totalPayload += $p->payloadBytes;
            $totalCapacity += $p->capacityBytes;
        }

        $onion = $identity?->onionAddress ?: $config->onionAddress;
        $fingerprint = $identity?->pgpFingerprint ?: 'Not configured (pack drafts/identity.json)';
        $canaryBanner = '';
        if ($identity !== null && $identity->canaryStatement !== '') {
            $canaryBanner = '<div class="terminal-box canary-box">'
                . '<div class="box-title">++ WARRANT CANARY [' . self::h($identity->canaryDate) . '] ++</div>'
                . '<p>' . self::h($identity->canaryStatement) . '</p>'
                . '<div class="box-actions"><a href="/?pgp=1">View PGP Key &amp; Signed Identity Carrier &rarr;</a></div>'
                . '</div>';
        }

        $noticesHtml = '';
        if ($notices !== []) {
            $items = '';
            foreach ($notices as $n) {
                $sevClass = match ($n->severity) {
                    'ALERT' => 'pill-danger',
                    'WARN' => 'pill-warn',
                    default => 'pill-info',
                };
                $pin = $n->pinned ? '<span class="pill pill-ok">PINNED</span> ' : '';
                $items .= '<li class="notice-row">'
                    . '<div class="notice-head">'
                    . $pin . '<span class="pill ' . $sevClass . '">' . self::h($n->severity) . '</span> '
                    . '<strong>' . self::h($n->title) . '</strong>'
                    . '<span class="mono-dim">' . self::h($n->publishedAt) . ' · @' . self::h($n->author) . '</span>'
                    . '</div>'
                    . '<p>' . self::h($n->body) . '</p>'
                    . '</li>';
            }
            $noticesHtml = '<section class="terminal-box">'
                . '<div class="box-title">++ NODE BULLETINS (notices/*.png) ++</div>'
                . '<ul class="notice-list">' . $items . '</ul>'
                . '</section>';
        }

        $pagesHtml = '';
        if ($pages === []) {
            $pagesHtml = '<div class="terminal-box">'
                . '<div class="box-title">++ NO PIXEL PAGES FOUND ++</div>'
                . '<p>Run <code>composer setup</code> or <code>php bin/darky db:seed</code> to populate collections.</p>'
                . '</div>';
        } else {
            $pagesHtml .= '<div class="grid">';
            foreach ($pages as $page) {
                $slugUrl = '/?p=' . rawurlencode($page->slug);
                $carrierUrl = '/?carrier=' . rawurlencode($page->slug);
                $title = self::h($page->title);
                $summary = $page->summary !== '' ? '<p class="card-summary">' . self::h($page->summary) . '</p>' : '';
                $orderStr = str_pad((string) $page->order, 2, '0', STR_PAD_LEFT);

                $tagsHtml = '';
                foreach ($page->tags as $tag) {
                    $tagsHtml .= '<span class="tag">#' . self::h($tag) . '</span>';
                }

                $thumbHtml = '';
                if ($config->showCarriers) {
                    $thumbHtml = '<a href="' . $slugUrl . '" class="card-thumb-wrap">'
                        . '<img src="' . $carrierUrl . '" alt="Carrier PNG for ' . $title . '" class="card-thumb" loading="lazy">'
                        . '<span class="thumb-chip">' . $page->width . 'x' . $page->height . ' · ' . $page->payloadBytes . 'B</span>'
                        . '</a>';
                }

                $pagesHtml .= '<article class="card">'
                    . $thumbHtml
                    . '<div class="card-body">'
                    . '<div class="card-meta"><span>NODE [' . $orderStr . '] /' . self::h($page->slug) . '</span><span>' . self::h($page->publishedAt) . '</span></div>'
                    . '<h2 class="card-title"><a href="' . $slugUrl . '">' . $title . '</a></h2>'
                    . $summary
                    . ($tagsHtml !== '' ? '<div class="tags">' . $tagsHtml . '</div>' : '')
                    . '<div class="card-actions">'
                    . '<a href="' . $slugUrl . '" class="btn">DECRYPT PAGE</a>'
                    . ($config->showCarriers ? '<a href="' . $carrierUrl . '" class="btn btn-ghost" download="' . self::h($page->assetName) . '">RAW PNG</a>' : '')
                    . '</div>'
                    . '</div>'
                    . '</article>';
            }
            $pagesHtml .= '</div>';
        }

        $dropsPreview = '';
        if ($config->allowDrops) {
            $dropRows = '';
            foreach (array_slice($recentDrops, 0, 3) as $drop) {
                $dropRows .= '<li>'
                    . '<span class="mono-dim">[' . self::h($drop->createdAt) . ']</span> '
                    . '<strong>@' . self::h($drop->handle) . '</strong>: '
                    . '<a href="/?drops=1#' . self::h($drop->id) . '">' . self::h($drop->subject) . '</a> '
                    . '<span class="mono-dim">(' . $drop->payloadBytes . ' B in ' . self::h($drop->assetName) . ')</span>'
                    . '</li>';
            }
            if ($dropRows === '') {
                $dropRows = '<li class="mono-dim">No public drops yet. Submit the first encrypted message into PNG pixels.</li>';
            }
            $dropsPreview = '<section class="terminal-box">'
                . '<div class="box-head">'
                . '<div class="box-title">++ DEAD-DROP &amp; PIXEL BBS BOARD ++</div>'
                . '<a href="/?drops=1" class="btn btn-ghost">OPEN BOARD / SUBMIT DROP &rarr;</a>'
                . '</div>'
                . '<ul class="drop-feed-mini">' . $dropRows . '</ul>'
                . '</section>';
        }

        return '<section class="terminal-box hero-box">'
            . '<pre class="ascii-banner" aria-hidden="true">'
            . "  ____    _    ____  _  ____   __\n"
            . " |  _ \\  / \\  |  _ \\| |/ /\\ \\ / /   PIXEL-DB ONION STARTER\n"
            . " | | | |/ _ \\ | |_) | ' /  \\ V /    RECORDS ENCRYPTED INSIDE PNG PIXELS\n"
            . " | |_| / ___ \\|  _ <| . \\   | |     XChaCha20-Poly1305 + PLW1 RGB LSB\n"
            . " |____/_/   \\_\\_| \\_\\_|\\_\\  |_|     ZERO SQL · NO EXTERNAL ASSETS · ZERO JS"
            . '</pre>'
            . '<dl class="telemetry-grid">'
            . '<div><dt>ONION ADDRESS</dt><dd>' . self::h($onion) . '</dd></div>'
            . '<div><dt>PGP FINGERPRINT</dt><dd>' . self::h($fingerprint) . '</dd></div>'
            . '<div><dt>PAGES COLLECTION</dt><dd>' . count($pages) . ' / ' . $rawPngCount . ' PNGs (' . number_format($totalPayload) . ' B)</dd></div>'
            . '<div><dt>DIRECTORY / DROPS</dt><dd><a href="/?directory=1">' . $listingCount . ' listings</a> · <a href="/?drops=1">' . $rawDropCount . ' drops</a></dd></div>'
            . '</dl>'
            . '</section>'
            . $canaryBanner
            . $noticesHtml
            . '<section class="stack">'
            . '<div class="section-head"><h2>++ PUBLISHED PIXEL NODES ++</h2><span class="mono-dim">' . count($pages) . ' decrypted</span></div>'
            . $pagesHtml
            . '</section>'
            . $dropsPreview;
    }

    /**
     * @param list<Listing> $listings
     * @param list<string> $categories
     */
    public static function directory(
        Config $config,
        array $listings,
        array $categories,
        ?string $activeCategory,
        int $currentPage = 1,
        int $totalPages = 1,
    ): string {
        $filterBar = '<a href="/?directory=1" class="nav-item' . ($activeCategory === null || $activeCategory === '' ? ' active' : '') . '">[ ALL ]</a>';
        foreach ($categories as $cat) {
            $isAct = $activeCategory === $cat ? ' active' : '';
            $filterBar .= '<a href="/?directory=1&amp;category=' . rawurlencode($cat) . '" class="nav-item' . $isAct . '">[ ' . self::h(strtoupper($cat)) . ' ]</a>';
        }

        $cards = '';
        if ($listings === []) {
            $cards = '<div class="terminal-box"><p class="mono-dim">No listings matched this filter inside <code>vault/listings/*.png</code>.</p></div>';
        } else {
            $cards .= '<div class="grid">';
            foreach ($listings as $item) {
                $statusCls = $item->status === 'VERIFIED' || $item->status === 'ONLINE' ? 'pill-ok' : 'pill-warn';
                $feat = $item->featured ? '<span class="pill pill-info">FEATURED</span> ' : '';
                $meta = $item->pixelMeta;
                $carrierBtn = ($config->showCarriers && $meta !== null)
                    ? '<a href="/?model_carrier=listings&amp;id=' . rawurlencode($item->id) . '" class="btn btn-ghost" download="' . self::h($meta->assetName) . '">RAW PNG (' . $meta->payloadBytes . ' B)</a>'
                    : '';

                $cards .= '<article class="card"><div class="card-body">'
                    . '<div class="card-meta"><span>' . $feat . '<span class="pill ' . $statusCls . '">' . self::h($item->status) . '</span></span><span>[' . self::h(strtoupper($item->category)) . ']</span></div>'
                    . '<h2 class="card-title">' . self::h($item->title) . '</h2>'
                    . '<p class="card-summary">' . self::h($item->summary) . '</p>'
                    . '<div class="mono-dim">ONION: <code>' . self::h($item->onionUrl) . '</code></div>'
                    . ($item->pgpFingerprint !== '' ? '<div class="mono-dim">PGP: <code>' . self::h($item->pgpFingerprint) . '</code></div>' : '')
                    . '<div class="card-actions">' . $carrierBtn . '</div>'
                    . '</div></article>';
            }
            $cards .= '</div>';
        }

        $baseQuery = '/?directory=1' . ($activeCategory !== null && $activeCategory !== '' ? '&category=' . rawurlencode($activeCategory) : '');
        $pager = self::paginationBar($baseQuery, $currentPage, $totalPages);

        return '<div class="breadcrumb"><a href="/">&larr; CD /INDEX</a></div>'
            . '<section class="stack">'
            . '<div class="terminal-box">'
            . '<div class="box-title">++ ONION SERVICE DIRECTORY (listings/*.png) ++</div>'
            . '<p class="mono-dim">Powered by the <code>Listing</code> PixelModel collection (<code>$db->listings()->where(...)</code>). Every directory record lives inside its own encrypted PNG.</p>'
            . '<div class="nav">' . $filterBar . '</div>'
            . '</div>'
            . $cards
            . $pager
            . '</section>';
    }

    public static function page(Config $config, Page $page): string
    {
        $title = self::h($page->title);
        $rendered = $page->format === 'markdown'
            ? Markdown::render($page->body)
            : '<pre>' . self::h($page->body) . '</pre>';

        $tagsHtml = '';
        foreach ($page->tags as $tag) {
            $tagsHtml .= '<span class="tag">#' . self::h($tag) . '</span>';
        }

        $pct = $page->capacityBytes > 0
            ? number_format(($page->payloadBytes / $page->capacityBytes) * 100, 1)
            : '0.0';

        $carrierPanel = '';
        if ($config->showCarriers) {
            $carrierUrl = '/?carrier=' . rawurlencode($page->slug);
            $carrierPanel = '<aside class="terminal-box">'
                . '<div class="box-head">'
                . '<div>'
                . '<div class="box-title">++ SOURCE CARRIER PNG: ' . self::h($page->assetName) . ' ++</div>'
                . '<span class="mono-dim">This lossless image holds the encrypted payload rendered above.</span>'
                . '</div>'
                . '<a href="' . $carrierUrl . '" class="btn btn-ghost" download="' . self::h($page->assetName) . '">DOWNLOAD PNG</a>'
                . '</div>'
                . '<div class="carrier-grid">'
                . '<img src="' . $carrierUrl . '" alt="Steganographic PNG carrier for ' . $title . '" class="carrier-preview">'
                . '<dl class="telemetry">'
                . '<div><dt>DIMENSIONS</dt><dd>' . $page->width . ' x ' . $page->height . ' px</dd></div>'
                . '<div><dt>FRAME</dt><dd>PLW1 (RGB LSB)</dd></div>'
                . '<div><dt>PAYLOAD</dt><dd>' . number_format($page->payloadBytes) . ' bytes</dd></div>'
                . '<div><dt>CAPACITY</dt><dd>' . number_format($page->capacityBytes) . ' bytes (' . $pct . '% used)</dd></div>'
                . '</dl>'
                . '</div>'
                . '</aside>';
        }

        return '<div class="breadcrumb"><a href="/">&larr; CD /INDEX</a></div>'
            . '<article class="terminal-box article">'
            . '<header class="article-header">'
            . '<div class="article-meta">'
            . '<span>DATE: ' . self::h($page->publishedAt) . '</span>'
            . '<span>SLUG: <code>' . self::h($page->slug) . '</code></span>'
            . '<span>CARRIER: <code>' . self::h($page->assetName) . '</code></span>'
            . '</div>'
            . '<h1>' . $title . '</h1>'
            . ($page->summary !== '' ? '<p class="article-summary">' . self::h($page->summary) . '</p>' : '')
            . ($tagsHtml !== '' ? '<div class="tags">' . $tagsHtml . '</div>' : '')
            . '</header>'
            . '<div class="prose">' . $rendered . '</div>'
            . '</article>'
            . $carrierPanel;
    }

    public static function pgp(Config $config, ?SiteIdentity $identity): string
    {
        if ($identity === null) {
            return '<div class="breadcrumb"><a href="/">&larr; CD /INDEX</a></div>'
                . '<div class="terminal-box">'
                . '<div class="box-title">++ IDENTITY CARRIER NOT FOUND ++</div>'
                . '<p>No <code>vault/identity.png</code> carrier was found. Pack <code>drafts/identity.json</code> with <code>php bin/darky pack drafts/identity.json</code>.</p>'
                . '</div>';
        }

        $carrierHtml = '';
        if ($config->showCarriers) {
            $carrierHtml = '<div class="box-actions">'
                . '<a href="/?carrier_identity=1" class="btn btn-ghost" download="identity.png">DOWNLOAD IDENTITY.PNG (' . $identity->width . 'x' . $identity->height . ', ' . $identity->payloadBytes . ' B)</a>'
                . '</div>';
        }

        return '<div class="breadcrumb"><a href="/">&larr; CD /INDEX</a></div>'
            . '<section class="stack">'
            . '<div class="terminal-box canary-box">'
            . '<div class="box-title">++ WARRANT CANARY [' . self::h($identity->canaryDate) . '] ++</div>'
            . '<p>' . self::h($identity->canaryStatement) . '</p>'
            . ($identity->notice !== '' ? '<p class="mono-dim">' . self::h($identity->notice) . '</p>' : '')
            . '</div>'
            . '<div class="terminal-box">'
            . '<div class="box-title">++ PGP PUBLIC KEY &amp; FINGERPRINT ++</div>'
            . '<p><strong>ONION:</strong> <code>' . self::h($identity->onionAddress) . '</code><br>'
            . '<strong>FINGERPRINT:</strong> <code>' . self::h($identity->pgpFingerprint) . '</code></p>'
            . '<pre class="code-out">' . self::h($identity->pgpPublicKey) . '</pre>'
            . $carrierHtml
            . '</div>'
            . '</section>';
    }

    public static function mirrors(Config $config, ?SiteIdentity $identity): string
    {
        $mirrors = $identity?->mirrors ?? [];
        $rows = '';
        if ($mirrors === []) {
            $rows = '<tr><td colspan="4" class="mono-dim">No mirror records packed inside <code>vault/identity.png</code>.</td></tr>';
        } else {
            foreach ($mirrors as $m) {
                $statusClass = strtoupper($m['status']) === 'PRIMARY' || strtoupper($m['status']) === 'ONLINE'
                    ? 'pill-ok'
                    : 'pill-warn';
                $rows .= '<tr>'
                    . '<td>' . self::h($m['label']) . '</td>'
                    . '<td><code>' . self::h($m['onion']) . '</code></td>'
                    . '<td><span class="pill ' . $statusClass . '">' . self::h($m['status']) . '</span></td>'
                    . '<td class="mono-dim">' . self::h($m['note']) . '</td>'
                    . '</tr>';
            }
        }

        return '<div class="breadcrumb"><a href="/">&larr; CD /INDEX</a></div>'
            . '<div class="terminal-box">'
            . '<div class="box-title">++ VERIFIED ONION MIRRORS ++</div>'
            . '<p class="mono-dim">Primary node: <code>' . self::h($identity?->onionAddress ?: $config->onionAddress) . '</code>. Verify mirror lists against the node PGP key before trusting.</p>'
            . '<div class="table-wrap"><table class="bbs-table">'
            . '<thead><tr><th>NODE</th><th>ONION v3 ADDRESS</th><th>STATUS</th><th>NOTES</th></tr></thead>'
            . '<tbody>' . $rows . '</tbody>'
            . '</table></div>'
            . '</div>';
    }

    /** @param list<Drop> $drops */
    public static function drops(
        Config $config,
        array $drops,
        int $totalDropPngs,
        int $publicDropCount,
        string $csrfToken,
        ?string $notice = null,
        ?string $error = null,
        int $currentPage = 1,
        int $totalPages = 1,
    ): string {
        $noticeHtml = $notice !== null
            ? '<div class="alert alert-ok"><strong>SEALED:</strong> ' . self::h($notice) . '</div>'
            : '';
        $errorHtml = $error !== null
            ? '<div class="alert alert-err"><strong>REJECTED:</strong> ' . self::h($error) . '</div>'
            : '';

        $csrf = self::h($csrfToken);
        $formHtml = '';
        if ($config->allowDrops) {
            $formHtml = '<div class="terminal-box">'
                . '<div class="box-title">++ SUBMIT ENCRYPTED DROP / BBS POST ++</div>'
                . '<p class="mono-dim">Submitted messages are encrypted immediately with XChaCha20-Poly1305 and embedded straight into a new PNG carrier inside <code>vault/drops/</code>. No plaintext ever touches disk.</p>'
                . $noticeHtml
                . $errorHtml
                . '<form method="post" action="/?action=drop" class="stack">'
                . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
                . '<div class="form-row">'
                . '<div class="field"><label for="drop-handle">HANDLE / ALIAS (optional)</label><input id="drop-handle" type="text" name="handle" maxlength="32" placeholder="anon"></div>'
                . '<div class="field"><label for="drop-vis">VISIBILITY</label>'
                . '<select id="drop-vis" name="visibility">'
                . '<option value="board">Public Pixel BBS Board</option>'
                . '<option value="private">Private Operator Dead-Drop (CLI unpack only)</option>'
                . '</select></div>'
                . '</div>'
                . '<div class="field"><label for="drop-subject">SUBJECT</label><input id="drop-subject" type="text" name="subject" maxlength="120" placeholder="Short header..." required></div>'
                . '<div class="field"><label for="drop-message">MESSAGE (max 4000 chars)</label><textarea id="drop-message" name="message" maxlength="4000" rows="5" placeholder="Write message to seal inside PNG pixels..." required></textarea></div>'
                . '<div><button type="submit" class="btn">ENCRYPT &amp; EMBED INTO PNG</button></div>'
                . '</form>'
                . '</div>';
        } else {
            $formHtml = '<div class="terminal-box"><div class="box-title">++ SUBMISSIONS DISABLED ++</div><p class="mono-dim">Set <code>DARKY_ALLOW_DROPS=true</code> in <code>.env</code> to accept encrypted drops.</p></div>';
        }

        $feedHtml = '';
        if ($drops === []) {
            $feedHtml = '<p class="mono-dim">No public board posts decrypted. (' . $totalDropPngs . ' total carrier PNGs in <code>vault/drops/</code>, including any private operator drops.)</p>';
        } else {
            foreach ($drops as $drop) {
                $carrierLink = $config->showCarriers
                    ? '<a href="/?drop_carrier=' . rawurlencode($drop->id) . '" class="btn btn-ghost" download="' . self::h($drop->assetName) . '">RAW PNG (' . $drop->width . 'x' . $drop->height . ')</a>'
                    : '';
                $feedHtml .= '<article class="drop-item" id="' . self::h($drop->id) . '">'
                    . '<header class="drop-head">'
                    . '<div><strong>@' . self::h($drop->handle) . '</strong> &middot; <span>' . self::h($drop->subject) . '</span></div>'
                    . '<div class="mono-dim">' . self::h($drop->createdAt) . ' &middot; ' . $drop->payloadBytes . '/' . $drop->capacityBytes . ' B</div>'
                    . '</header>'
                    . '<pre class="drop-body">' . self::h($drop->message) . '</pre>'
                    . '<footer class="drop-foot">'
                    . '<span class="mono-dim">CARRIER: <code>' . self::h($drop->assetName) . '</code></span>'
                    . $carrierLink
                    . '</footer>'
                    . '</article>';
            }
        }

        $privateCount = max(0, $totalDropPngs - $publicDropCount);
        $pager = self::paginationBar('/?drops=1', $currentPage, $totalPages);

        return '<div class="breadcrumb"><a href="/">&larr; CD /INDEX</a></div>'
            . '<section class="stack">'
            . $formHtml
            . '<div class="terminal-box">'
            . '<div class="box-head">'
            . '<div class="box-title">++ PUBLIC PIXEL BBS FEED ++</div>'
            . '<span class="mono-dim">' . $publicDropCount . ' public · ' . $privateCount . ' private sealed</span>'
            . '</div>'
            . '<div class="stack">' . $feedHtml . '</div>'
            . $pager
            . '</div>'
            . '</section>';
    }

    private static function paginationBar(string $baseUrl, int $currentPage, int $totalPages): string
    {
        if ($totalPages <= 1) {
            return '';
        }
        $sep = str_contains($baseUrl, '?') ? '&amp;' : '?';
        $base = self::h($baseUrl);
        $prev = $currentPage > 1
            ? '<a href="' . $base . $sep . 'page=' . ($currentPage - 1) . '" class="nav-item">[ &larr; PREV ]</a>'
            : '<span class="nav-item disabled">[ &larr; PREV ]</span>';
        $next = $currentPage < $totalPages
            ? '<a href="' . $base . $sep . 'page=' . ($currentPage + 1) . '" class="nav-item">[ NEXT &rarr; ]</a>'
            : '<span class="nav-item disabled">[ NEXT &rarr; ]</span>';

        return '<nav class="pagination" aria-label="Pagination">'
            . $prev
            . '<span class="mono-dim">PAGE ' . $currentPage . ' / ' . $totalPages . '</span>'
            . $next
            . '</nav>';
    }

    public static function gate(int $pngCount, int $dropCount, bool $hasAuthCarrier, ?string $error, string $csrfToken): string
    {
        $errorHtml = $error !== null
            ? '<div class="alert alert-err"><strong>ACCESS DENIED:</strong> ' . self::h($error) . '</div>'
            : '';

        $label = $hasAuthCarrier
            ? 'PASSPHRASE (vault/auth.png) OR 64-CHAR HEX KEY'
            : '64-CHARACTER HEX KEY (XChaCha20-Poly1305)';
        $placeholder = $hasAuthCarrier
            ? 'Enter passphrase or 64-char hex key...'
            : 'Enter 64-char hex key...';
        $authNote = $hasAuthCarrier
            ? ' Argond2id keyring <code>vault/auth.png</code> is active.'
            : '';

        $csrf = self::h($csrfToken);
        return '<section class="gate-wrap">'
            . '<div class="terminal-box gate-card">'
            . '<div class="box-title">++ ZERO-KNOWLEDGE PIXEL GATE ++</div>'
            . '<h1>Authentication Required</h1>'
            . '<p>This node holds <strong>' . $pngCount . '</strong> encrypted page carrier(s) and <strong>' . $dropCount . '</strong> encrypted drop carrier(s). No decryption key is stored on the server.' . $authNote . '</p>'
            . $errorHtml
            . '<form method="post" action="/?action=unlock" class="stack">'
            . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
            . '<label for="gate-key">' . $label . '</label>'
            . '<input id="gate-key" type="password" name="key" autocomplete="off" spellcheck="false" placeholder="' . $placeholder . '" required>'
            . '<button type="submit" class="btn">UNLOCK PIXEL VAULT</button>'
            . '</form>'
            . '</div>'
            . '</section>';
    }

    /**
     * @param list<Page> $pages
     * @param list<Listing> $listings
     * @param list<Notice> $notices
     */
    public static function studio(
        array $pages,
        array $listings,
        array $notices,
        string $csrfToken,
        ?string $noticeMsg = null,
        ?string $errorMsg = null,
    ): string {
        $csrf = self::h($csrfToken);
        $banner = '';
        if ($noticeMsg !== null) {
            $banner .= '<div class="alert alert-ok"><strong>PACKED INTO PIXELS:</strong> ' . self::h($noticeMsg) . '</div>';
        }
        if ($errorMsg !== null) {
            $banner .= '<div class="alert alert-err"><strong>ERROR:</strong> ' . self::h($errorMsg) . '</div>';
        }

        $rows = '';
        foreach ($pages as $p) {
            $rows .= self::studioRecordRow('pages', $p->slug, $p->title, $p->assetName, $p->payloadBytes, $csrf);
        }
        foreach ($listings as $l) {
            $rows .= self::studioRecordRow('listings', $l->id, $l->title, $l->pixelMeta?->assetName ?? '', $l->pixelMeta?->payloadBytes ?? 0, $csrf);
        }
        foreach ($notices as $n) {
            $rows .= self::studioRecordRow('notices', $n->id, $n->title, $n->pixelMeta?->assetName ?? '', $n->pixelMeta?->payloadBytes ?? 0, $csrf);
        }
        if ($rows === '') {
            $rows = '<tr><td colspan="5" class="mono-dim">No records in vault collections yet.</td></tr>';
        }

        return '<div class="breadcrumb"><a href="/">&larr; CD /INDEX</a></div>'
            . '<section class="stack">'
            . '<div class="terminal-box">'
            . '<div class="box-title">++ AUTHENTICATED PIXEL STUDIO (PLUG &amp; PLAY) ++</div>'
            . '<p class="mono-dim">Create or update encrypted records directly into <code>vault/**/*.png</code>. Upload any PNG/JPEG/WebP/GIF carrier (auto-fitted to lossless PNG) or generate a procedural backdrop.</p>'
            . $banner
            . '</div>'
            . '<div class="terminal-box">'
            . '<div class="box-title">++ 1. PUBLISH ENCRYPTED PAGE (vault/pages/*.png) ++</div>'
            . '<form method="post" action="/?action=studio_page" enctype="multipart/form-data" class="stack">'
            . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
            . '<div class="form-row">'
            . '<div class="field"><label for="st-title">TITLE</label><input id="st-title" type="text" name="title" maxlength="120" required></div>'
            . '<div class="field"><label for="st-slug">SLUG (optional, auto from title)</label><input id="st-slug" type="text" name="slug" maxlength="80" placeholder="my-page"></div>'
            . '</div>'
            . '<div class="form-row">'
            . '<div class="field"><label for="st-summary">SUMMARY</label><input id="st-summary" type="text" name="summary" maxlength="240"></div>'
            . '<div class="field"><label for="st-tags">TAGS (comma-separated)</label><input id="st-tags" type="text" name="tags" placeholder="onion, guide"></div>'
            . '</div>'
            . '<div class="form-row">'
            . '<div class="field"><label for="st-style">PROCEDURAL STYLE</label><select id="st-style" name="style"><option value="obsidian">obsidian</option><option value="nebula">nebula</option><option value="horizon">horizon</option><option value="matrix">matrix</option></select></div>'
            . '<div class="field"><label for="st-carrier">CARRIER IMAGE (optional PNG/JPEG/WebP/GIF)</label><input id="st-carrier" type="file" name="carrier" accept="image/png,image/jpeg,image/webp,image/gif"></div>'
            . '</div>'
            . '<div class="field"><label for="st-body">MARKDOWN CONTENT</label><textarea id="st-body" name="body" rows="6" required placeholder="# Heading&#10;&#10;Encrypted content inside pixels..."></textarea></div>'
            . '<label class="inline-check"><input type="checkbox" name="opaque" value="1"> Use anonymized filename (<code>node-&lt;hash&gt;.png</code>)</label>'
            . '<div><button type="submit" class="btn">ENCRYPT &amp; PACK PAGE PNG</button></div>'
            . '</form>'
            . '</div>'
            . '<div class="form-row">'
            . '<div class="terminal-box">'
            . '<div class="box-title">++ 2. ADD DIRECTORY LISTING ++</div>'
            . '<form method="post" action="/?action=studio_listing" class="stack">'
            . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
            . '<div class="field"><label for="stl-title">TITLE</label><input id="stl-title" type="text" name="title" maxlength="100" required></div>'
            . '<div class="field"><label for="stl-cat">CATEGORY</label><input id="stl-cat" type="text" name="category" value="service" maxlength="40" required></div>'
            . '<div class="field"><label for="stl-onion">ONION URL</label><input id="stl-onion" type="text" name="onion_url" placeholder="xxxx.onion" maxlength="120" required></div>'
            . '<div class="field"><label for="stl-status">STATUS</label><select id="stl-status" name="status"><option value="VERIFIED">VERIFIED</option><option value="ONLINE">ONLINE</option><option value="STANDBY">STANDBY</option></select></div>'
            . '<div class="field"><label for="stl-summary">SUMMARY</label><textarea id="stl-summary" name="summary" rows="3" required></textarea></div>'
            . '<div><button type="submit" class="btn">PACK LISTING PNG</button></div>'
            . '</form>'
            . '</div>'
            . '<div class="terminal-box">'
            . '<div class="box-title">++ 3. POST NODE BULLETIN ++</div>'
            . '<form method="post" action="/?action=studio_notice" class="stack">'
            . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
            . '<div class="field"><label for="stn-title">TITLE</label><input id="stn-title" type="text" name="title" maxlength="100" required></div>'
            . '<div class="field"><label for="stn-sev">SEVERITY</label><select id="stn-sev" name="severity"><option value="INFO">INFO</option><option value="WARN">WARN</option><option value="ALERT">ALERT</option></select></div>'
            . '<div class="field"><label for="stn-body">MESSAGE</label><textarea id="stn-body" name="body" rows="4" required></textarea></div>'
            . '<label class="inline-check"><input type="checkbox" name="pinned" value="1"> Pin to top of home terminal</label>'
            . '<div><button type="submit" class="btn">PACK NOTICE PNG</button></div>'
            . '</form>'
            . '</div>'
            . '</div>'
            . '<div class="terminal-box">'
            . '<div class="box-title">++ VAULT PIXEL RECORDS ++</div>'
            . '<div class="table-wrap"><table class="bbs-table">'
            . '<thead><tr><th>COLLECTION</th><th>ID</th><th>TITLE</th><th>CARRIER PNG</th><th>ACTION</th></tr></thead>'
            . '<tbody>' . $rows . '</tbody>'
            . '</table></div>'
            . '</div>'
            . '</section>';
    }

    private static function studioRecordRow(string $collection, string $id, string $title, string $asset, int $bytes, string $csrf): string
    {
        return '<tr>'
            . '<td><code>' . self::h($collection) . '</code></td>'
            . '<td><code>' . self::h($id) . '</code></td>'
            . '<td>' . self::h($title) . '</td>'
            . '<td class="mono-dim">' . self::h($asset) . ' (' . $bytes . ' B)</td>'
            . '<td><form method="post" action="/?action=studio_delete" class="inline-form">'
            . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
            . '<input type="hidden" name="collection" value="' . self::h($collection) . '">'
            . '<input type="hidden" name="id" value="' . self::h($id) . '">'
            . '<button type="submit" class="btn btn-danger">DELETE</button>'
            . '</form></td>'
            . '</tr>';
    }

    /** @param ?array{fileSize: int, width: int, height: int, capacity: int, hasPayload: bool, decrypted: ?string, page: ?Page, decryptError: ?string} $result */
    public static function inspector(?array $result, ?string $error, string $csrfToken, string $prefillKey = ''): string
    {
        $errorHtml = $error !== null
            ? '<div class="alert alert-err"><strong>ERROR:</strong> ' . self::h($error) . '</div>'
            : '';

        $resultHtml = '';
        if ($result !== null) {
            $status = $result['hasPayload'] ? 'PLW1 PAYLOAD DETECTED' : 'NO PLW1 PAYLOAD DETECTED';
            $decryptedBlock = '';
            if ($result['decryptError'] !== null) {
                $decryptedBlock = '<div class="alert alert-err"><strong>DECRYPTION FAILED:</strong> ' . self::h($result['decryptError']) . '</div>';
            } elseif ($result['decrypted'] !== null) {
                $decryptedBlock = '<h3>DECRYPTED PAYLOAD</h3><pre class="code-out">' . self::h($result['decrypted']) . '</pre>';
            }

            $resultHtml = '<div class="terminal-box">'
                . '<div class="box-title">++ INSPECTION REPORT ++</div>'
                . '<h2>' . self::h($status) . '</h2>'
                . '<dl class="telemetry">'
                . '<div><dt>DIMENSIONS</dt><dd>' . $result['width'] . ' x ' . $result['height'] . ' px</dd></div>'
                . '<div><dt>FILE SIZE</dt><dd>' . number_format($result['fileSize']) . ' bytes</dd></div>'
                . '<div><dt>MAX CAPACITY</dt><dd>' . number_format($result['capacity']) . ' bytes</dd></div>'
                . '<div><dt>HEADER</dt><dd>' . ($result['hasPayload'] ? 'PLW1 VALID' : 'NONE') . '</dd></div>'
                . '</dl>'
                . $decryptedBlock
                . '</div>';
        }

        $csrf = self::h($csrfToken);
        $keyVal = self::h($prefillKey);

        return '<div class="breadcrumb"><a href="/">&larr; CD /INDEX</a></div>'
            . '<section class="stack">'
            . '<div class="terminal-box">'
            . '<div class="box-title">++ IMAGE PIXEL INSPECTOR ++</div>'
            . '<p class="mono-dim">Inspect any PNG, JPEG, WebP, or GIF for dimensions, capacity, and <code>PLW1</code> pixel framing. Optionally supply a hex key or passphrase to decrypt in memory without writing to disk.</p>'
            . $errorHtml
            . '<form method="post" action="/?inspect=1" enctype="multipart/form-data" class="stack">'
            . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
            . '<label for="inspect-png">IMAGE FILE (PNG / JPEG / WebP / GIF)</label>'
            . '<input id="inspect-png" type="file" name="png" accept="image/png,image/jpeg,image/webp,image/gif" required>'
            . '<div class="form-row">'
            . '<div class="field"><label for="inspect-mode">DECRYPTION MODE</label>'
            . '<select id="inspect-mode" name="auth_mode">'
            . '<option value="key">64-char Hex Key</option>'
            . '<option value="password">Passphrase (Argon2id)</option>'
            . '</select></div>'
            . '<div class="field"><label for="inspect-key">HEX KEY OR PASSPHRASE (optional)</label>'
            . '<input id="inspect-key" type="password" name="key" value="' . $keyVal . '" autocomplete="off" spellcheck="false" placeholder="Leave blank for header check only"></div>'
            . '</div>'
            . '<div><button type="submit" class="btn">INSPECT PIXELS</button></div>'
            . '</form>'
            . '</div>'
            . $resultHtml
            . '</section>';
    }

    public static function errorPage(string $heading, string $message): string
    {
        return '<div class="breadcrumb"><a href="/">&larr; CD /INDEX</a></div>'
            . '<div class="terminal-box">'
            . '<div class="box-title">++ STATUS ++</div>'
            . '<h1>' . self::h($heading) . '</h1>'
            . '<p>' . self::h($message) . '</p>'
            . '</div>';
    }
}
