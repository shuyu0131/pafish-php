<?php

declare(strict_types=1);

namespace Pafish\Admin;

use Pafish\Services\Store;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * 应用商店（仅 ADMIN）：
 * - 首屏读取本地目录，浏览器随后检查远程目录和账号，避免阻塞页面。
 * - 主题与插件各自筛选分类，远程失败保留可浏览的目录并显示提示。
 * - 安装拒绝已存在（提示直接更新）；更新失败自动恢复旧版本
 */
final class StoreController extends AdminController
{
    private const KINDS = ['theme', 'plugin'];

    /** GET /admin/store：商店（双 Tab 目录） */
    public function index(Request $request, Response $response): Response
    {
        $this->guardAdmin();
        $response->getBody()->write($this->render('store', $this->catalogData(true), t('admin.app_store')));
        return $response;
    }

    /** GET /admin/store/catalog: refresh after the cached page is visible. */
    public function catalog(Request $request, Response $response): Response
    {
        $this->guardAdmin();
        $this->releaseSession();
        return $this->catalogResponse($response, false);
    }

    /** A failed manual refresh keeps the last usable catalogue and its ETag. */
    public function refresh(Request $request, Response $response): Response
    {
        $this->guardAdmin();
        $this->releaseSession();
        return $this->catalogResponse($response, true);
    }

    private function releaseSession(): void
    {
        // A slow remote server must not lock navigation in the same browser.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    }

    private function catalogResponse(Response $response, bool $force): Response
    {
        $data = $this->catalogData(false, $force);
        return $this->json($response, [
            'ok' => true,
            'html' => self::renderCatalogContent($data),
            'notice' => $data['catalogNotice'],
            'retryAfter' => $data['retryAfter'],
        ])->withHeader('Cache-Control', 'private, no-store');
    }

    private static function renderCatalogContent(array $data): string
    {
        extract($data, EXTR_SKIP);
        ob_start();
        require dirname(__DIR__) . '/Views/admin/partials/store-content.php';
        return (string) ob_get_clean();
    }

    private function catalogData(bool $cachedOnly, bool $force = false): array
    {
        $cats = [];
        $notices = [];
        $retryAfter = 0;
        $accountState = Store::accountStatus($force, $cachedOnly);
        $account = $accountState['data'];
        $needsRefresh = $accountState['status'] === 'loading';
        $licenses = [];
        foreach (($account['purchases'] ?? $account['licenses'] ?? []) as $license) {
            if (is_array($license) && ($license['status'] ?? 'active') === 'active') {
                $licenses[(string) ($license['type'] ?? '') . ':' . (string) ($license['slug'] ?? '')] = true;
            }
        }
        foreach (self::KINDS as $kind) {
            $catalog = Store::catalog($kind, $cachedOnly ? 'cached' : ($force ? 'refresh' : 'read'));
            $pending = $catalog->source === \Pafish\Services\StoreCatalog::SOURCE_PENDING;
            $needsRefresh = $needsRefresh || $pending;
            if ($catalog->retryAfter > 0 && ($retryAfter === 0 || $catalog->retryAfter < $retryAfter)) {
                $retryAfter = $catalog->retryAfter;
            }
            $items = $catalog->items;
            foreach ($items as &$item) {
                $local = Store::getInstalledVersion($kind, $item['name']);
                $item['installed'] = $local !== null;
                $item['localVersion'] = $local ?? '';
                $item['updateAvailable'] = $local !== null && Store::compareVersions($local, $item['version']) < 0;
                $item['purchased'] = isset($licenses[$kind . ':' . $item['name']]);
            }
            unset($item);
            if ($catalog->notice !== '' && !in_array($catalog->notice, $notices, true)) {
                $notices[] = $catalog->notice;
            }
            $cats[$kind] = [
                'items' => $items,
                'base' => $catalog->base,
                'installable' => $catalog->isInstallable(),
                'loading' => $pending,
            ];
        }
        return [
            'themeCat' => $cats['theme'],
            'pluginCat' => $cats['plugin'],
            'catalogNotice' => implode('；', $notices),
            'storeUrl' => Store::baseUrl(),
            'storeAccount' => $account,
            'storeAccountStatus' => $accountState['status'],
            'needsRefresh' => $needsRefresh,
            'retryAfter' => $retryAfter,
        ];
    }

    /** POST /admin/store/install：从商店安装 */
    public function install(Request $request, Response $response): Response
    {
        $this->guardAdmin();
        $body = $request->getParsedBody() ?? [];
        $kind = (string) ($body['kind'] ?? '');
        $name = (string) ($body['name'] ?? '');
        if (!in_array($kind, self::KINDS, true)) {
            return $this->json($response, ['error' => t('admin.invalid_type')], 400);
        }
        try {
            $catalog = Store::catalog($kind, 'refresh');
            if (!$catalog->isInstallable()) {
                throw new \RuntimeException(t('admin.the_store_catalogue_is_unavailable_try_again_later'));
            }
            $item = $catalog->find($name);
            if ($item === null) {
                throw new \RuntimeException(t('admin.this_item_was_not_found_in_the_store'));
            }
            self::assertPurchaseAccess($kind, $item);
            $result = Store::installFromStore($kind, $name, $catalog->base, $item);
            return $this->json($response, [
                'ok' => true,
                'name' => $result['name'],
                'title' => $result['title'],
                'version' => $result['version'],
            ]);
        } catch (\Throwable $e) {
            return $this->json($response, ['error' => $e->getMessage()], 400);
        }
    }

    /** POST /admin/store/update：从商店更新（失败自动恢复旧版本） */
    public function update(Request $request, Response $response): Response
    {
        $this->guardAdmin();
        $body = $request->getParsedBody() ?? [];
        $kind = (string) ($body['kind'] ?? '');
        $name = (string) ($body['name'] ?? '');
        if (!in_array($kind, self::KINDS, true)) {
            return $this->json($response, ['error' => t('admin.invalid_type')], 400);
        }
        try {
            $catalog = Store::catalog($kind, 'refresh');
            if (!$catalog->isInstallable()) {
                throw new \RuntimeException(t('admin.the_store_catalogue_is_unavailable_try_again_later'));
            }
            $item = $catalog->find($name);
            if ($item === null) {
                throw new \RuntimeException(t('admin.this_item_was_not_found_in_the_store'));
            }
            self::assertPurchaseAccess($kind, $item);
            $result = Store::updateFromStore($kind, $name, $catalog->base, $item);
            return $this->json($response, [
                'ok' => true,
                'name' => $result['name'],
                'title' => $result['title'],
                'version' => $result['version'],
            ]);
        } catch (\Throwable $e) {
            return $this->json($response, ['error' => $e->getMessage()], 400);
        }
    }

    /** 付费包只允许已绑定且已购买的官网账号安装或更新，避免绕过界面直接请求下载。 */
    private static function assertPurchaseAccess(string $kind, array $item): void
    {
        if (empty($item['paid'])) {
            return;
        }

        $state = Store::accountStatus();
        if (($state['status'] ?? '') !== 'bound') {
            throw new \RuntimeException(t('admin.link_the_official_account_that_purchased_this_app'));
        }
        foreach ((array)($state['data']['purchases'] ?? $state['data']['licenses'] ?? []) as $license) {
            if (($license['type'] ?? '') === $kind
                && ($license['slug'] ?? '') === ($item['name'] ?? '')
                && ($license['status'] ?? 'active') === 'active') {
                return;
            }
        }
        throw new \RuntimeException(t('admin.the_linked_official_account_has_not_purchased_this'));
    }
}
