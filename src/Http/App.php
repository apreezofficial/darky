<?php
declare(strict_types=1);

namespace Darky\Http;

use Darky\Config;
use Darky\Models\Listing;
use Darky\Models\SiteIdentity;
use Darky\Vault;
use Pillow\Crypto;

final class App
{
    public function __construct(
        private readonly Config $config,
        private readonly Vault $vault,
    ) {}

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
    ): Response {
        $method = strtoupper($method);
        $csrfToken = $this->ensureCsrfToken($session);

        $action = (string) ($query['action'] ?? '');
        $isInspect = isset($query['inspect']) || $path === '/inspect';
        $isDirectory = isset($query['directory']) || $path === '/directory';
        $isDrops = isset($query['drops']) || $path === '/drops';
        $isPgp = isset($query['pgp']) || $path === '/pgp';
        $isMirrors = isset($query['mirrors']) || $path === '/mirrors';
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
                unset($session['darky_key']);
                $session['_regenerate'] = true;
                return $this->redirect('/');
            }

            if ($action === 'unlock' || $path === '/unlock') {
                return $this->handleUnlock($post, $session, $csrfToken);
            }

            if ($isInspect) {
                return $this->handleInspect($post, $files, $csrfToken, $session);
            }

            if ($action === 'drop' || $isDrops) {
                return $this->handleDropSubmit($post, $session, $csrfToken);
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
                View::gate($pngCount, $dropCount, null, $csrfToken),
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
                unset($session['darky_key']);
                $pngCount = count($this->vault->listPngPaths());
                $dropCount = count($this->vault->listDropPngPaths());
                return $this->htmlResponse(
                    403,
                    'Unlock Vault',
                    View::gate($pngCount, $dropCount, $e->getMessage(), $csrfToken),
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
    private function handleUnlock(array $post, array &$session, string $csrfToken): Response
    {
        $rawHex = trim((string) ($post['key'] ?? ''));
        $pngPaths = $this->vault->listPngPaths();
        $dropPaths = $this->vault->listDropPngPaths();

        try {
            $binaryKey = Crypto::keyFromHex($rawHex);
            $this->vault->loadIdentity($binaryKey);
            $this->vault->loadAll($binaryKey);
            $this->vault->loadListings($binaryKey);
            $this->vault->loadNotices($binaryKey);
            $this->vault->loadDrops($binaryKey, includePrivate: true);
        } catch (\Throwable $e) {
            return $this->htmlResponse(
                403,
                'Unlock Vault',
                View::gate(count($pngPaths), count($dropPaths), $e->getMessage(), $csrfToken),
                $csrfToken,
                $session,
                null,
                'index'
            );
        }

        $session['darky_key'] = $rawHex;
        $session['_regenerate'] = true;
        return $this->redirect('/');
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
                View::gate(count($this->vault->listPngPaths()), count($this->vault->listDropPngPaths()), 'Unlock vault before submitting a drop.', $csrfToken),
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

        $handle = substr(trim((string) ($post['handle'] ?? 'anon')), 0, 32);
        $subject = substr(trim((string) ($post['subject'] ?? '')), 0, 120);
        $message = substr(trim((string) ($post['message'] ?? '')), 0, 4000);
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
            'dropCount' => $resolvedDrops,
            'activeTab' => $activeTab,
            'csrfToken' => $csrfToken,
        ]);

        return new Response($status, SecurityHeaders::defaults('text/html; charset=utf-8'), $html);
    }

    private function redirect(string $location): Response
    {
        $headers = SecurityHeaders::defaults('text/html; charset=utf-8');
        $headers['Location'] = $location;
        return new Response(303, $headers);
    }
}
