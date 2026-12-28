<?php
declare(strict_types=1);

namespace Darky\Http;

use Darky\Config;
use Darky\Models\Listing;
use Darky\Models\Notice;
use Darky\Models\Page;
use Darky\Models\SiteIdentity;
use Darky\Vault;
use Pillow\Crypto;

final class App
{
    private const MAX_UPLOAD_BYTES = 5 * 1024 * 1024;

    /** Decoded images cost about 4 bytes per pixel, however small the file is. */
    private const MAX_IMAGE_PIXELS = 16_000_000;

    private readonly RateLimiter $rateLimiter;

    public function __construct(
        private readonly Config $config,
        private readonly Vault $vault,
        ?RateLimiter $rateLimiter = null,
    ) {
        $this->rateLimiter = $rateLimiter ?? new RateLimiter(sys_get_temp_dir());
    }

    /**
     * Handles an HTTP request without touching global superglobals directly.
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed> $post
     * @param array<string, mixed> $files
     * @param array<string, mixed> $session
     */
    public function handle(
        string $method,
        string $path,
        array $query = [],
        array $post = [],
        array $files = [],
        array &$session = [],
        string $clientId = 'local',
    ): Response {
        $method = strtoupper($method);
        $csrfToken = $this->ensureCsrfToken($session);

        // Enforce idle session timeout in gate mode
        $expiredNotice = null;
        if ($this->isGateActive() && isset($session['darky_key'])) {
            $lastSeen = (int) ($session['darky_last_seen'] ?? 0);
            if ($lastSeen > 0 && (time() - $lastSeen) > $this->config->sessionTtl) {
                unset($session['darky_key'], $session['darky_last_seen']);
                $session['_regenerate'] = true;
                $expiredNotice = 'Session timed out due to inactivity. Please unlock again.';
            } else {
                $session['darky_last_seen'] = time();
            }
        }

        $action = (string) ($query['action'] ?? '');
        $isInspect = isset($query['inspect']) || $path === '/inspect';
        $isDirectory = isset($query['directory']) || $path === '/directory';
        $isDrops = isset($query['drops']) || $path === '/drops';
        $isPgp = isset($query['pgp']) || $path === '/pgp';
        $isMirrors = isset($query['mirrors']) || $path === '/mirrors';
        $isStudio = isset($query['studio']) || $path === '/studio';
        $isIdentityCarrier = isset($query['carrier_identity']) || $path === '/carrier/identity.png';

        $carrierSlug = isset($query['carrier']) ? (string) $query['carrier'] : null;
        if ($carrierSlug === null && preg_match('#^/carrier/([a-z0-9_-]+)\.png$#i', $path, $m)) {
            $carrierSlug = $m[1];
        }

        $dropCarrierId = isset($query['drop_carrier']) ? (string) $query['drop_carrier'] : null;
        if ($dropCarrierId === null && preg_match('#^/drop-carrier/([a-z0-9_-]+)\.png$#i', $path, $m)) {
            $dropCarrierId = $m[1];
        }

        $modelCarrierCol = isset($query['model_carrier']) ? (string) $query['model_carrier'] : null;
        $modelCarrierId = isset($query['id']) ? (string) $query['id'] : null;

        $pageSlug = isset($query['p']) ? (string) $query['p'] : null;
        if ($pageSlug === null && preg_match('#^/p/([a-z0-9_-]+)$#i', $path, $m)) {
            $pageSlug = $m[1];
        }

        // POST actions
        if ($method === 'POST') {
            $submittedCsrf = (string) ($post['_csrf'] ?? '');
            if (!hash_equals($csrfToken, $submittedCsrf)) {
                return $this->htmlResponse(
                    403,
                    'Forbidden',
                    View::errorPage('Invalid Session Token', 'Please reload the page and try again.'),
                    $csrfToken,
                    $session,
                    null,
                    'index'
                );
            }

            if ($action === 'lock' || $path === '/lock') {
                unset($session['darky_key'], $session['darky_last_seen']);
                $session['_regenerate'] = true;
                return $this->redirect('/');
            }

            if ($action === 'unlock' || $path === '/unlock') {
                return $this->handleUnlock($post, $session, $csrfToken, $clientId);
            }

            if ($isInspect) {
                return $this->handleInspect($post, $files, $csrfToken, $session);
            }

            if ($action === 'drop' || $isDrops) {
                return $this->handleDropSubmit($post, $session, $csrfToken);
            }

            if (str_starts_with($action, 'studio_')) {
                return $this->handleStudioPost($action, $post, $files, $session, $csrfToken);
            }
        }

        if ($isInspect) {
            return $this->htmlResponse(
                200,
                'Pixel Inspector',
                View::inspector(null, null, $csrfToken),
                $csrfToken,
                $session,
                null,
                'inspect'
            );
        }

        $activeKey = $this->resolveActiveKey($session);
        if ($activeKey === null) {
            if ($carrierSlug !== null || $dropCarrierId !== null || $modelCarrierCol !== null || $isIdentityCarrier) {
                return new Response(403, SecurityHeaders::defaults('text/plain; charset=utf-8'), 'Vault locked.');
            }
            $pngCount = count($this->vault->listPngPaths());
            $dropCount = count($this->vault->listDropPngPaths());
            return $this->htmlResponse(
                200,
                'Unlock Vault',
                View::gate($pngCount, $dropCount, $this->vault->hasAuthCarrier(), $expiredNotice, $csrfToken),
                $csrfToken,
                $session,
                null,
                'index'
            );
        }

        try {
            $identity = $this->vault->loadIdentity($activeKey);

            // Serve raw lossless carrier PNGs
            if ($isIdentityCarrier) {
                if (!$this->config->showCarriers || $identity === null || !is_file($identity->assetPath)) {
                    return new Response(404, SecurityHeaders::defaults('text/plain; charset=utf-8'), 'Identity carrier not found.');
                }
                $headers = SecurityHeaders::defaults('image/png');
                $headers['Content-Disposition'] = 'inline; filename="identity.png"';
                return new Response(200, $headers, filePath: $identity->assetPath);
            }

            if ($carrierSlug !== null) {
                if (!$this->config->showCarriers) {
                    return new Response(404, SecurityHeaders::defaults('text/plain; charset=utf-8'), 'Carrier downloads disabled.');
                }
                $page = $this->vault->findBySlug($carrierSlug, $activeKey);
                if ($page === null || !is_file($page->assetPath)) {
                    return new Response(404, SecurityHeaders::defaults('text/plain; charset=utf-8'), 'Carrier PNG not found.');
                }
                $headers = SecurityHeaders::defaults('image/png');
                $headers['Content-Disposition'] = 'inline; filename="' . basename($page->assetPath) . '"';
                return new Response(200, $headers, filePath: $page->assetPath);
            }

            if ($dropCarrierId !== null) {
                if (!$this->config->showCarriers) {
                    return new Response(404, SecurityHeaders::defaults('text/plain; charset=utf-8'), 'Carrier downloads disabled.');
                }
                $drop = $this->vault->findDropById($dropCarrierId, $activeKey, includePrivate: false);
                if ($drop === null || !is_file($drop->assetPath)) {
                    return new Response(404, SecurityHeaders::defaults('text/plain; charset=utf-8'), 'Drop carrier PNG not found.');
                }
                $headers = SecurityHeaders::defaults('image/png');
                $headers['Content-Disposition'] = 'inline; filename="' . basename($drop->assetPath) . '"';
                return new Response(200, $headers, filePath: $drop->assetPath);
            }

            if ($modelCarrierCol === 'listings' && $modelCarrierId !== null) {
                if (!$this->config->showCarriers) {
                    return new Response(404, SecurityHeaders::defaults('text/plain; charset=utf-8'), 'Carrier downloads disabled.');
                }
                $listing = $this->vault->db($activeKey)->listings()->find($modelCarrierId);
                $assetPath = $listing?->pixelMeta?->assetPath ?? '';
                if ($listing === null || $assetPath === '' || !is_file($assetPath)) {
                    return new Response(404, SecurityHeaders::defaults('text/plain; charset=utf-8'), 'Listing carrier PNG not found.');
                }
                $headers = SecurityHeaders::defaults('image/png');
                $headers['Content-Disposition'] = 'inline; filename="' . basename($assetPath) . '"';
                return new Response(200, $headers, filePath: $assetPath);
            }

            // Authenticated Studio (only accessible when Gate is enabled + unlocked)
            if ($isStudio) {
                if (!$this->isStudioAvailable($session)) {
                    return $this->htmlResponse(
                        403,
                        'Studio Disabled',
                        View::errorPage('Studio Access Denied', 'Pixel Studio requires DARKY_GATE=true, DARKY_STUDIO=true, and an authenticated session.'),
                        $csrfToken,
                        $session,
                        $identity,
                        'index'
                    );
                }

                $pages = $this->vault->loadAll($activeKey);
                $listings = $this->vault->loadListings($activeKey);
                $notices = $this->vault->loadNotices($activeKey);
                $noticeMsg = isset($query['saved']) ? (string) $query['saved'] : null;

                return $this->htmlResponse(
                    200,
                    'Pixel Studio',
                    View::studio($pages, $listings, $notices, $csrfToken, $noticeMsg),
                    $csrfToken,
                    $session,
                    $identity,
                    'studio'
                );
            }

            // Standard HTML routes
            if ($isDirectory) {
                $allListings = $this->vault->loadListings($activeKey);
                $categories = array_values(array_unique(array_map(static fn (Listing $l): string => $l->category, $allListings)));
                sort($categories, SORT_STRING);
                $activeCat = isset($query['category']) ? trim((string) $query['category']) : null;
                $filtered = $activeCat !== null && $activeCat !== ''
                    ? $this->vault->loadListings($activeKey, $activeCat)
                    : $allListings;

                $perPage = 6;
                $totalPages = max(1, (int) ceil(count($filtered) / $perPage));
                $currentPage = max(1, min($totalPages, (int) ($query['page'] ?? 1)));
                $pagedListings = array_slice($filtered, ($currentPage - 1) * $perPage, $perPage);

                return $this->htmlResponse(
                    200,
                    'Onion Directory',
                    View::directory($this->config, $pagedListings, $categories, $activeCat, $currentPage, $totalPages),
                    $csrfToken,
                    $session,
                    $identity,
                    'directory'
                );
            }

            if ($isPgp) {
                return $this->htmlResponse(
                    200,
                    'PGP & Warrant Canary',
                    View::pgp($this->config, $identity),
                    $csrfToken,
                    $session,
                    $identity,
                    'pgp'
                );
            }

            if ($isMirrors) {
                return $this->htmlResponse(
                    200,
                    'Onion Mirrors',
                    View::mirrors($this->config, $identity),
                    $csrfToken,
                    $session,
                    $identity,
                    'mirrors'
                );
            }

            if ($isDrops) {
                $drops = $this->vault->loadDrops($activeKey, includePrivate: false);
                $totalDrops = count($this->vault->listDropPngPaths());
                $notice = isset($query['sealed']) ? (string) $query['sealed'] : null;

                $perPage = 10;
                $totalPages = max(1, (int) ceil(count($drops) / $perPage));
                $currentPage = max(1, min($totalPages, (int) ($query['page'] ?? 1)));
                $pagedDrops = array_slice($drops, ($currentPage - 1) * $perPage, $perPage);

                return $this->htmlResponse(
                    200,
                    'Dead-Drop & BBS',
                    View::drops($this->config, $pagedDrops, $totalDrops, count($drops), $csrfToken, $notice, null, $currentPage, $totalPages),
                    $csrfToken,
                    $session,
                    $identity,
                    'drops',
                    count($drops)
                );
            }

            if ($pageSlug !== null) {
                $page = $this->vault->findBySlug($pageSlug, $activeKey);
                if ($page === null) {
                    return $this->htmlResponse(
                        404,
                        'Not Found',
                        View::errorPage('Page Not Found', "No encrypted pixel node matched slug '{$pageSlug}'."),
                        $csrfToken,
                        $session,
                        $identity,
                        'index'
                    );
                }
                return $this->htmlResponse(
                    200,
                    $page->title,
                    View::page($this->config, $page),
                    $csrfToken,
                    $session,
                    $identity,
                    'index'
                );
            }

            if ($path !== '/' && $path !== '/index.php') {
                return $this->htmlResponse(
                    404,
                    'Not Found',
                    View::errorPage('Route Not Found', "No endpoint exists at '{$path}'."),
                    $csrfToken,
                    $session,
                    $identity,
                    'index'
                );
            }

            $pages = $this->vault->loadAll($activeKey);
            $notices = $this->vault->loadNotices($activeKey);
            $listings = $this->vault->loadListings($activeKey);
            $drops = $this->vault->loadDrops($activeKey, includePrivate: false);
            $rawCount = count($this->vault->listPngPaths());
            $rawDropCount = count($this->vault->listDropPngPaths());

            return $this->htmlResponse(
                200,
                'Index',
                View::index($this->config, $pages, $identity, $notices, $drops, $rawCount, $rawDropCount, count($listings)),
                $csrfToken,
                $session,
                $identity,
                'index',
                count($drops)
            );
        } catch (\Throwable $e) {
            if ($this->isGateActive()) {
                unset($session['darky_key'], $session['darky_last_seen']);
                $pngCount = count($this->vault->listPngPaths());
                $dropCount = count($this->vault->listDropPngPaths());
                return $this->htmlResponse(
                    403,
                    'Unlock Vault',
                    View::gate($pngCount, $dropCount, $this->vault->hasAuthCarrier(), $e->getMessage(), $csrfToken),
                    $csrfToken,
                    $session,
                    null,
                    'index'
                );
            }
            return $this->htmlResponse(
                500,
                'Vault Error',
                View::errorPage('Decryption Error', $e->getMessage()),
                $csrfToken,
                $session,
                null,
                'index'
            );
        }
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $session
     */
    private function handleUnlock(array $post, array &$session, string $csrfToken, string $clientId): Response
    {
        $pngPaths = $this->vault->listPngPaths();
        $dropPaths = $this->vault->listDropPngPaths();
        $hasAuth = $this->vault->hasAuthCarrier();

        $secret = trim((string) ($post['key'] ?? ''));
        // A full 256-bit key cannot be guessed, so it always works, even during a lockout.
        $isHexKey = preg_match('/^[0-9a-fA-F]{64}$/', $secret) === 1;

        $retryAfter = $isHexKey ? null : $this->rateLimiter->check($clientId);
        if ($retryAfter !== null) {
            return $this->htmlResponse(
                429,
                'Rate Limited',
                View::gate(count($pngPaths), count($dropPaths), $hasAuth, "Too many failed unlock attempts. Try again in {$retryAfter}s, or use your 64-character backup key.", $csrfToken),
                $csrfToken,
                $session,
                null,
                'index'
            );
        }

        try {
            if ($isHexKey) {
                $binaryKey = Crypto::keyFromHex($secret);
            } elseif ($hasAuth && $secret !== '') {
                $binaryKey = $this->vault->unlockWithPassphrase($secret);
            } else {
                throw new \InvalidArgumentException(
                    $hasAuth
                        ? 'Enter your passphrase or a 64-character hexadecimal key.'
                        : 'Expected a 64-character hexadecimal key.'
                );
            }

            $this->vault->loadIdentity($binaryKey);
            $this->vault->loadAll($binaryKey);
            $this->vault->loadListings($binaryKey);
            $this->vault->loadNotices($binaryKey);
            $this->vault->loadDrops($binaryKey, includePrivate: true);
        } catch (\Throwable $e) {
            $lockedOut = $isHexKey ? null : $this->rateLimiter->recordFailure($clientId);
            $msg = $lockedOut !== null
                ? "Too many failed attempts. Locked for {$lockedOut}s."
                : $e->getMessage();

            return $this->htmlResponse(
                403,
                'Unlock Vault',
                View::gate(count($pngPaths), count($dropPaths), $hasAuth, $msg, $csrfToken),
                $csrfToken,
                $session,
                null,
                'index'
            );
        }

        $this->rateLimiter->clear($clientId);
        $session['darky_key'] = Crypto::keyToHex($binaryKey);
        $session['darky_last_seen'] = time();
        $session['_regenerate'] = true;
        return $this->redirect('/');
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $files
     * @param array<string, mixed> $session
     */
    private function handleStudioPost(string $action, array $post, array $files, array $session, string $csrfToken): Response
    {
        if (!$this->isStudioAvailable($session)) {
            return $this->htmlResponse(
                403,
                'Studio Access Denied',
                View::errorPage('Studio Access Denied', 'Authenticate at the Gate to use Pixel Studio.'),
                $csrfToken,
                $session,
                null,
                'index'
            );
        }

        $activeKey = $this->resolveActiveKey($session);
        assert($activeKey !== null);
        $identity = $this->vault->loadIdentity($activeKey);

        try {
            if ($action === 'studio_page') {
                $title = self::clip(trim((string) ($post['title'] ?? '')), 120);
                $rawSlug = trim((string) ($post['slug'] ?? ''));
                $slug = Page::sanitizeSlug($rawSlug !== '' ? $rawSlug : $title);
                $summary = self::clip(trim((string) ($post['summary'] ?? '')), 240);
                $style = (string) ($post['style'] ?? 'obsidian');
                $opaque = !empty($post['opaque']);
                $body = (string) ($post['body'] ?? '');

                if ($title === '' || trim($body) === '') {
                    throw new \InvalidArgumentException('Page title and body are required.');
                }

                $tags = [];
                foreach (explode(',', (string) ($post['tags'] ?? '')) as $t) {
                    $clean = trim($t);
                    if ($clean !== '') {
                        $tags[] = $clean;
                    }
                }

                $carrierPath = null;
                $carrierFile = $files['carrier'] ?? null;
                if (is_array($carrierFile) && ($carrierFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    if (($carrierFile['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
                        throw new \RuntimeException('Carrier upload failed.');
                    }
                    $size = (int) ($carrierFile['size'] ?? 0);
                    if ($size > self::MAX_UPLOAD_BYTES) {
                        throw new \RuntimeException('Carrier image exceeds 5 MB limit.');
                    }
                    $tmp = (string) ($carrierFile['tmp_name'] ?? '');
                    if ($tmp === '' || !is_file($tmp)) {
                        throw new \RuntimeException('Uploaded carrier could not be read.');
                    }
                    self::assertImageDimensions($tmp);
                    $carrierPath = $tmp;
                }

                $page = new Page(
                    slug: $slug,
                    title: $title,
                    summary: $summary,
                    order: count($this->vault->loadAll($activeKey)) + 1,
                    publishedAt: gmdate('Y-m-d'),
                    tags: $tags,
                    body: $body,
                );
                $res = $this->vault->packPage($page, $activeKey, $carrierPath, $style, opaque: $opaque);
                return $this->redirect('/?studio=1&saved=' . rawurlencode("Page '{$slug}' packed into " . basename($res['path']) . " ({$res['width']}x{$res['height']} px)."));
            }

            if ($action === 'studio_listing') {
                $title = self::clip(trim((string) ($post['title'] ?? '')), 100);
                $category = strtolower(self::clip(trim((string) ($post['category'] ?? 'service')), 40)) ?: 'service';
                $onion = self::clip(trim((string) ($post['onion_url'] ?? '')), 120);
                $status = strtoupper(self::clip(trim((string) ($post['status'] ?? 'ONLINE')), 20)) ?: 'ONLINE';
                $summary = self::clip(trim((string) ($post['summary'] ?? '')), 300);
                if ($title === '' || $onion === '' || $summary === '') {
                    throw new \InvalidArgumentException('Title, onion URL, and summary are required.');
                }
                $listing = new Listing(
                    id: Page::sanitizeSlug($title) . '-' . bin2hex(random_bytes(2)),
                    title: $title,
                    category: $category,
                    onionUrl: $onion,
                    summary: $summary,
                    status: $status,
                    createdAt: gmdate('Y-m-d'),
                );
                $saved = $this->vault->db($activeKey)->listings()->save($listing, 'horizon');
                return $this->redirect('/?studio=1&saved=' . rawurlencode("Listing '{$saved->id}' packed into " . ($saved->pixelMeta?->assetName ?? 'PNG') . '.'));
            }

            if ($action === 'studio_notice') {
                $title = self::clip(trim((string) ($post['title'] ?? '')), 100);
                $severity = (string) ($post['severity'] ?? 'INFO');
                $body = self::clip(trim((string) ($post['body'] ?? '')), 1000);
                $pinned = !empty($post['pinned']);
                if ($title === '' || $body === '') {
                    throw new \InvalidArgumentException('Notice title and message are required.');
                }
                $notice = Notice::fromArray([
                    'id' => Page::sanitizeSlug($title) . '-' . bin2hex(random_bytes(2)),
                    'title' => $title,
                    'severity' => $severity,
                    'body' => $body,
                    'pinned' => $pinned,
                    'published_at' => gmdate('Y-m-d'),
                ]);
                $saved = $this->vault->db($activeKey)->notices()->save($notice, 'matrix');
                return $this->redirect('/?studio=1&saved=' . rawurlencode("Notice '{$saved->id}' packed into " . ($saved->pixelMeta?->assetName ?? 'PNG') . '.'));
            }

            if ($action === 'studio_delete') {
                $col = (string) ($post['collection'] ?? '');
                $id = (string) ($post['id'] ?? '');
                $db = $this->vault->db($activeKey);
                $deleted = match ($col) {
                    'pages' => $db->pages()->delete($id),
                    'listings' => $db->listings()->delete($id),
                    'notices' => $db->notices()->delete($id),
                    default => throw new \InvalidArgumentException('Unsupported collection.'),
                };
                if (!$deleted) {
                    throw new \RuntimeException("Record '{$id}' not found in {$col}.");
                }
                return $this->redirect('/?studio=1&saved=' . rawurlencode("Deleted '{$id}' from {$col}."));
            }

            throw new \InvalidArgumentException('Unknown studio action.');
        } catch (\Throwable $e) {
            return $this->htmlResponse(
                400,
                'Pixel Studio',
                View::studio(
                    $this->vault->loadAll($activeKey),
                    $this->vault->loadListings($activeKey),
                    $this->vault->loadNotices($activeKey),
                    $csrfToken,
                    null,
                    $e->getMessage()
                ),
                $csrfToken,
                $session,
                $identity,
                'studio'
            );
        }
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $session
     */
    private function handleDropSubmit(array $post, array $session, string $csrfToken): Response
    {
        $activeKey = $this->resolveActiveKey($session);
        if ($activeKey === null) {
            return $this->htmlResponse(
                403,
                'Unlock Vault',
                View::gate(count($this->vault->listPngPaths()), count($this->vault->listDropPngPaths()), $this->vault->hasAuthCarrier(), 'Unlock vault before submitting a drop.', $csrfToken),
                $csrfToken,
                $session,
                null,
                'index'
            );
        }

        $identity = $this->vault->loadIdentity($activeKey);
        $drops = $this->vault->loadDrops($activeKey, includePrivate: false);
        $totalDrops = count($this->vault->listDropPngPaths());

        if (!$this->config->allowDrops) {
            return $this->htmlResponse(
                403,
                'Dead-Drop & BBS',
                View::drops($this->config, $drops, $totalDrops, count($drops), $csrfToken, null, 'Drop submissions are disabled.'),
                $csrfToken,
                $session,
                $identity,
                'drops',
                count($drops)
            );
        }

        if ($totalDrops >= $this->config->maxDrops) {
            return $this->htmlResponse(
                429,
                'Dead-Drop & BBS',
                View::drops($this->config, $drops, $totalDrops, count($drops), $csrfToken, null, 'Vault drop capacity limit reached.'),
                $csrfToken,
                $session,
                $identity,
                'drops',
                count($drops)
            );
        }

        $handle = self::clip(trim((string) ($post['handle'] ?? 'anon')), 32);
        $subject = self::clip(trim((string) ($post['subject'] ?? '')), 120);
        $message = self::clip(trim((string) ($post['message'] ?? '')), 4000);
        $isPrivate = ((string) ($post['visibility'] ?? 'board')) === 'private';

        if ($subject === '' || $message === '') {
            return $this->htmlResponse(
                400,
                'Dead-Drop & BBS',
                View::drops($this->config, $drops, $totalDrops, count($drops), $csrfToken, null, 'Subject and message are required.'),
                $csrfToken,
                $session,
                $identity,
                'drops',
                count($drops)
            );
        }

        $packed = $this->vault->packDrop(
            handle: $handle,
            subject: $subject,
            message: $message,
            isPrivate: $isPrivate,
            binaryKey: $activeKey,
            style: $isPrivate ? 'obsidian' : 'horizon',
        );

        $drop = $packed['drop'];
        $noticeText = $isPrivate
            ? "Private operator drop sealed into {$drop->assetName} ({$drop->width}x{$drop->height} px). Hidden from public board; decrypt with `php bin/darky drops`."
            : "Board post embedded into {$drop->assetName} ({$drop->width}x{$drop->height} px, {$drop->payloadBytes} B).";

        return $this->redirect('/?drops=1&sealed=' . rawurlencode($noticeText));
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $files
     * @param array<string, mixed> $session
     */
    private function handleInspect(array $post, array $files, string $csrfToken, array $session): Response
    {
        $keyInput = trim((string) ($post['key'] ?? ''));
        $authMode = (string) ($post['auth_mode'] ?? 'key');
        $file = $files['png'] ?? null;

        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return $this->htmlResponse(
                400,
                'Pixel Inspector',
                View::inspector(null, 'Please choose a valid image file to inspect.', $csrfToken, $keyInput),
                $csrfToken,
                $session,
                null,
                'inspect'
            );
        }

        if ((int) ($file['size'] ?? 0) > self::MAX_UPLOAD_BYTES) {
            return $this->htmlResponse(
                400,
                'Pixel Inspector',
                View::inspector(null, 'Uploaded image exceeds 5 MB limit.', $csrfToken, $keyInput),
                $csrfToken,
                $session,
                null,
                'inspect'
            );
        }

        $tmpName = (string) ($file['tmp_name'] ?? '');
        if ($tmpName === '' || !is_file($tmpName)) {
            return $this->htmlResponse(
                400,
                'Pixel Inspector',
                View::inspector(null, 'Uploaded image could not be read.', $csrfToken, $keyInput),
                $csrfToken,
                $session,
                null,
                'inspect'
            );
        }

        try {
            self::assertImageDimensions($tmpName);
            $binaryKey = null;
            $password = null;
            if ($keyInput !== '') {
                if ($authMode === 'password') {
                    $password = $keyInput;
                } else {
                    $binaryKey = Crypto::keyFromHex($keyInput);
                }
            }
            $result = $this->vault->inspect($tmpName, $binaryKey, $password);
            return $this->htmlResponse(
                200,
                'Pixel Inspector',
                View::inspector($result, null, $csrfToken),
                $csrfToken,
                $session,
                null,
                'inspect'
            );
        } catch (\Throwable $e) {
            return $this->htmlResponse(
                400,
                'Pixel Inspector',
                View::inspector(null, $e->getMessage(), $csrfToken, $keyInput),
                $csrfToken,
                $session,
                null,
                'inspect'
            );
        }
    }

    /** @param array<string, mixed> $session */
    private function resolveActiveKey(array $session): ?string
    {
        if ($this->isGateActive()) {
            $hex = trim((string) ($session['darky_key'] ?? ''));
            if ($hex === '') {
                return null;
            }
            try {
                return Crypto::keyFromHex($hex);
            } catch (\Throwable) {
                return null;
            }
        }

        return $this->config->serverBinaryKey();
    }

    private function isGateActive(): bool
    {
        return $this->config->gateEnabled || !$this->config->hasServerKey();
    }

    /** @param array<string, mixed> $session */
    private function isStudioAvailable(array $session): bool
    {
        return $this->config->studioEnabled && $this->isGateActive() && $this->resolveActiveKey($session) !== null;
    }

    /** @param array<string, mixed> $session */
    private function ensureCsrfToken(array &$session): string
    {
        $token = $session['_csrf'] ?? null;
        if (!is_string($token) || strlen($token) < 32) {
            $token = bin2hex(random_bytes(32));
            $session['_csrf'] = $token;
        }
        return $token;
    }

    /** @param array<string, mixed> $session */
    private function htmlResponse(
        int $status,
        string $title,
        string $contentHtml,
        string $csrfToken,
        array $session,
        ?SiteIdentity $identity = null,
        string $activeTab = 'index',
        ?int $dropCount = null,
    ): Response {
        $resolvedDrops = $dropCount;
        if ($resolvedDrops === null) {
            $resolvedDrops = count($this->vault->listDropPngPaths());
        }

        $html = View::layout($title, $contentHtml, [
            'siteName' => $this->config->siteName,
            'tagline' => $this->config->tagline,
            'onionAddress' => $identity?->onionAddress ?: $this->config->onionAddress,
            'canaryDate' => $identity?->canaryDate ?? '',
            'isGated' => $this->isGateActive(),
            'isUnlocked' => $this->resolveActiveKey($session) !== null,
            'studioAvailable' => $this->isStudioAvailable($session),
            'dropCount' => $resolvedDrops,
            'activeTab' => $activeTab,
            'csrfToken' => $csrfToken,
        ]);

        return new Response($status, SecurityHeaders::defaults('text/html; charset=utf-8'), $html);
    }

    /** Cuts to at most $bytes bytes without splitting a multi-byte character. */
    private static function clip(string $value, int $bytes): string
    {
        if (strlen($value) <= $bytes) {
            return $value;
        }
        while ($bytes > 0 && (ord($value[$bytes]) & 0xC0) === 0x80) {
            $bytes--;
        }
        return substr($value, 0, $bytes);
    }

    private static function assertImageDimensions(string $path): void
    {
        $info = @getimagesize($path);
        if ($info === false) {
            throw new \RuntimeException('Unable to open image.');
        }
        if ($info[0] * $info[1] > self::MAX_IMAGE_PIXELS) {
            throw new \RuntimeException('Image is too large. The limit is 16 megapixels.');
        }
    }

    private function redirect(string $location): Response
    {
        $headers = SecurityHeaders::defaults('text/html; charset=utf-8');
        $headers['Location'] = $location;
        return new Response(303, $headers);
    }
}
