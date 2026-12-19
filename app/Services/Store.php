<?php
declare(strict_types=1);

namespace Pafish\Services;

use Pafish\Core\Version;

/** 官方应用商店：目录读取、包校验、安装更新和付费权益校验。 */
final class Store
{
    /** 官方商店地址。 */
    private const OFFICIAL_STORE_URL = 'https://www.pafish.cn';

    // 与 Theme / Plugin 的清单规则一致，商店条目允许下划线命名。
    private const NAME_PATTERN = '/^[a-z0-9_-]{1,50}$/';
    private const MAX_ZIP_BYTES = 10 * 1024 * 1024;
    private const KIND_FILE = ['theme' => 'themes.json', 'plugin' => 'plugins.json'];

    /** 目录在该秒数内视为新鲜：直接用缓存，不发网络请求。 */
    private const CATALOG_FRESH_TTL = 60;

    /**
     * 缓存最大可用龄：超过后即使过期也不许再当兜底数据用。
     * 没有上限的话，一份三个月前的目录会被当成「上次成功获取的目录」继续渲染
     * 更新按钮，点下去必然下载失败。
     */
    private const CATALOG_STALE_MAX_AGE = 7 * 86400;

    /** 有目录可浏览时逐级退避。首次安装或本地缓存已失效时更快恢复。 */
    private const CATALOG_FAIL_BACKOFF = [60, 300, 1800];
    private const CATALOG_EMPTY_BACKOFF = [15, 30, 60];

    private const CATALOG_CACHE_VERSION = 5;

    /** 账号状态缓存：官网侧要按令牌查库，比目录接口贵得多。 */
    private const ACCOUNT_CACHE_TTL = 300;

    /** 账号接口不可达后的重试间隔（比成功缓存短，避免故障恢复后长时间显示旧状态）。 */
    private const ACCOUNT_FAIL_BACKOFF = 60;

    /** 返回商店地址。 */
    public static function baseUrl(): string
    {
        $env = trim((string) getenv('PAFISH_STORE_URL'));
        if ($env !== '' && preg_match('#^https://#i', $env) === 1) {
            return rtrim($env, '/');
        }
        return self::OFFICIAL_STORE_URL;
    }

    /** @var array{key: string, state: array}|null 请求内复用，避免一次安装动作重复查两次官网。 */
    private static ?array $accountMemo = null;

    /** 查询当前绑定的官方商城账号及已购应用。 */
    public static function account(): ?array
    {
        $state = self::accountStatus();
        return $state['status'] === 'bound' ? $state['data'] : null;
    }

    /**
     * 查询账号绑定状态，区分未绑定、令牌失效和官方源不可达。
     *
     * 结果同时落在请求内备忘和 runtime 文件缓存：官网这个接口要按令牌查库、
     * 必然带 Authorization 头，既不会被任何中间层缓存，也不该在每次打开商店页
     * 以及随后的安装/更新里重复请求。
     */
    public static function accountStatus(bool $forceRefresh = false, bool $cachedOnly = false): array
    {
        $token = trim((string) Settings::get('store_account_token', ''));
        if ($token === '') {
            self::$accountMemo = null;
            return ['status' => 'unbound', 'data' => null];
        }
        $key = substr(hash('sha256', $token), 0, 16);
        if (!$forceRefresh && self::$accountMemo !== null && self::$accountMemo['key'] === $key) {
            return self::$accountMemo['state'];
        }
        $cached = self::readAccountCache($key);
        if (!$forceRefresh && $cached !== null && (time() - $cached['at']) <= self::accountTtl($cached['state'])) {
            self::$accountMemo = ['key' => $key, 'state' => $cached['state']];
            return $cached['state'];
        }
        if ($cachedOnly) {
            return ['status' => 'loading', 'data' => null];
        }
        $state = self::fetchAccountState($token);
        self::writeAccountCache($key, $state);
        self::$accountMemo = ['key' => $key, 'state' => $state];
        return $state;
    }

    /** 不可达状态只缓存短时间，故障恢复后不必等满 5 分钟才看到真实状态。 */
    private static function accountTtl(array $state): int
    {
        return ($state['status'] ?? '') === 'unreachable' ? self::ACCOUNT_FAIL_BACKOFF : self::ACCOUNT_CACHE_TTL;
    }

    private static function fetchAccountState(string $token): array
    {
        try {
            $result = OutboundHttp::request('GET', self::baseUrl() . '/api/store/account', '', ['Authorization: Bearer ' . $token, 'Accept: application/json'], 512000, 12);
        } catch (\Throwable) {
            return ['status' => 'unreachable', 'data' => null];
        }
        $status = (int) $result['status'];
        $data = json_decode((string) $result['body'], true);
        if ($status === 401 || $status === 403) {
            return ['status' => 'invalid_token', 'data' => null];
        }
        if ($status !== 200 || !is_array($data) || !is_array($data['account'] ?? null)) {
            return ['status' => 'unreachable', 'data' => null];
        }
        return ['status' => 'bound', 'data' => $data];
    }

    /** @return array{at: int, state: array}|null */
    private static function readAccountCache(string $key): ?array
    {
        $raw = @file_get_contents(PAFISH_ROOT . '/runtime/store_account_' . $key . '.json');
        if ($raw === false) {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || !isset($data['at']) || !is_array($data['state'] ?? null)
            || !isset($data['state']['status'])) {
            return null;
        }
        return ['at' => (int) $data['at'], 'state' => $data['state']];
    }

    private static function writeAccountCache(string $key, array $state): void
    {
        $dir = PAFISH_ROOT . '/runtime';
        $path = $dir . '/store_account_' . $key . '.json';
        // 换令牌后会留下旧文件：写入时顺手清掉其余的，避免 runtime 里堆积含账号信息的残留。
        foreach ((array) glob($dir . '/store_account_*.json') as $stale) {
            if (is_string($stale) && $stale !== $path) {
                @unlink($stale);
            }
        }
        self::atomicWrite($path, ['v' => 1, 'at' => time(), 'state' => $state]);
    }

    /** 与核心、升级器使用同一套版本比较规则。 */
    public static function compareVersions(string $a, string $b): int
    {
        return Version::compare($a, $b);
    }

    /** Read/refresh a catalogue, or use cached intent for a network-free snapshot. */
    public static function catalog(string $kind, string $intent = 'read'): StoreCatalog
    {
        if (!in_array($kind, array_keys(self::KIND_FILE), true)) {
            return StoreCatalog::empty('不支持的应用类型');
        }
        $force = $intent === 'refresh';
        $base = self::baseUrl();
        $cache = self::readCatalogCache($kind);
        $items = is_array($cache['items'] ?? null) ? $cache['items'] : [];
        $at = (int) ($cache['at'] ?? 0);
        $fail = is_array($cache['fail'] ?? null) ? $cache['fail'] : null;
        $age = $at > 0 ? max(0, time() - $at) : PHP_INT_MAX;
        $usable = $cache !== null && $at > 0 && $age <= self::CATALOG_STALE_MAX_AGE;

        if (!$force && $usable && $fail === null && $age <= self::CATALOG_FRESH_TTL) {
            return StoreCatalog::cached($items, $base, $at);
        }

        $hasSnapshot = $usable && $items !== [];
        $wait = $force ? 0 : self::backoffRemaining($fail, $hasSnapshot);
        if ($wait > 0) {
            return self::degrade(
                $kind, $usable ? $items : [], $usable ? $at : null, $base,
                (string) ($fail['reason'] ?? '上次请求未成功'), !empty($fail['manualOnly']) ? 0 : $wait
            );
        }

        // The storefront shell must never wait for the official server. Its
        // browser request revalidates this snapshot after the page is usable.
        if ($intent === 'cached') {
            return StoreCatalog::pending($usable ? $items : [], $base, $usable ? $at : null);
        }

        $retryAfter = 0;
        $manualOnly = false;
        try {
            $url = $base . '/api/runtime-store/v1/catalog?kind=' . rawurlencode($kind);
            $etag = (string) ($cache['etag'] ?? '');
            $response = self::requestCatalog($url, $etag);
            $status = (int) ($response['status'] ?? 0);
            if ($status === 304 && $cache !== null && $at > 0 && $etag !== '') {
                // 目录未变更：沿用本地数据，只把获取时间推进，省掉整份目录的传输。
                self::writeCatalogCache($kind, $items, time(), null, $etag);
                return StoreCatalog::remote($items, $base, time());
            }
            if ($status < 200 || $status >= 300) {
                $manualOnly = in_array($status, [400, 401, 403, 404, 410], true);
                $retry = (string) ($response['headers']['retry-after'] ?? '');
                if ($retry !== '') {
                    $retryAfter = ctype_digit($retry) ? (int) $retry : (int) strtotime($retry) - time();
                }
                throw new \RuntimeException('目标返回 HTTP ' . $status);
            }
            $fetched = self::parseRuntimeCatalog($response['body'], $kind);
            self::writeCatalogCache($kind, $fetched, null, null, (string) ($response['headers']['etag'] ?? ''));
            return StoreCatalog::remote($fetched, $base, time());
        } catch (\Throwable $e) {
            $reason = $e instanceof \RuntimeException ? $e->getMessage() : '目录响应处理失败';
            $manualOnly = $manualOnly || ($e instanceof OutboundHttpException && !$e->isTransient());
            $fail = [
                'count' => (int) ($fail['count'] ?? 0) + 1,
                'at' => time(),
                'reason' => $reason,
                'manualOnly' => $manualOnly,
                'retryAfter' => max(0, min(86400, $retryAfter)),
            ];
            // 保留原有 items、它们真正的获取时间，以及仍然有效的 ETag：
            // 写入 time() 会让过期数据伪装成新鲜数据，丢掉 ETag 会让下次白白重下整份目录。
            self::writeCatalogCache($kind, $items, $at, $fail, (string) ($cache['etag'] ?? ''));
        }

        return self::degrade(
            $kind,
            $usable ? $items : [],
            $usable ? $at : null,
            $base,
            $reason,
            $manualOnly ? 0 : self::backoffRemaining($fail, $hasSnapshot)
        );
    }

    /** 只重试目录 GET 的瞬时故障。第二次使用剩余时间，不重复提交安装、支付或账号请求。 */
    private static function requestCatalog(string $url, string $etag): array
    {
        $headers = $etag === '' ? [] : ['If-None-Match: ' . $etag];
        $deadline = hrtime(true) + 8_000_000_000;
        try {
            $result = OutboundHttp::fetch($url, self::MAX_ZIP_BYTES, $headers, 8);
            if (!in_array($result['status'], [502, 503, 504], true) || isset($result['headers']['retry-after'])
                || $deadline - hrtime(true) < 1_200_000_000) {
                return $result;
            }
        } catch (OutboundHttpException $e) {
            if (!$e->isTransient() || $deadline - hrtime(true) < 1_200_000_000) {
                throw $e;
            }
        }
        usleep(150000);
        $timeout = max(1, intdiv($deadline - hrtime(true), 1_000_000_000));
        return OutboundHttp::fetch($url, self::MAX_ZIP_BYTES, $headers, $timeout);
    }

    /**
     * 远程拿不到时的降级结果：过期缓存优先，其次内置商店，最后空。
     *
     * 这个顺序是有意的——内置商店随包分发，通常只有一两条；
     * 一份几天前的真实目录远比「看起来像空商店」有用。
     */
    private static function degrade(string $kind, array $items, ?int $at, string $base, string $reason, int $retryAfter): StoreCatalog
    {
        if ($items !== [] && $at !== null) {
            return StoreCatalog::stale($items, $base, $at, $reason, $retryAfter);
        }
        $local = self::readLocalCatalog($kind);
        if ($local !== []) {
            return StoreCatalog::local($local, $reason, $retryAfter);
        }
        return StoreCatalog::empty($reason, $retryAfter);
    }

    /** 当前还需等待多少秒才能重试；0 表示可以立即请求。 */
    private static function backoffRemaining(?array $fail, bool $hasSnapshot): int
    {
        $count = (int) ($fail['count'] ?? 0);
        $last = (int) ($fail['at'] ?? 0);
        if ($count <= 0 || $last <= 0) {
            return 0;
        }
        $delays = $hasSnapshot ? self::CATALOG_FAIL_BACKOFF : self::CATALOG_EMPTY_BACKOFF;
        $delay = $delays[min($count - 1, count($delays) - 1)];
        return max(0, $last + max($delay, (int) ($fail['retryAfter'] ?? 0)) - time());
    }

    /**
     * @deprecated 使用 catalog()，它同时给出数据来源与新鲜度。
     * @return array{items: array, base: string, error?: string}
     */
    public static function fetchCatalog(string $kind, bool $forceRefresh = false): array
    {
        return self::catalog($kind, $forceRefresh ? 'refresh' : 'read')->toArray();
    }

    /** 清除本地目录缓存（含失败记录），供后台强制重新拉取。 */
    public static function clearCatalogCache(): void
    {
        foreach (array_keys(self::KIND_FILE) as $kind) {
            @unlink(PAFISH_ROOT . '/runtime/store_catalog_' . $kind . '.json');
        }
    }

    /** 已安装版本（未安装返回 null） */
    public static function getInstalledVersion(string $kind, string $name): ?string
    {
        $manifest = $kind === 'theme' ? Theme::manifest($name) : Plugin::manifest($name);
        if ($manifest === null) {
            return null;
        }
        $v = $manifest['version'] ?? null;
        return is_string($v) && $v !== '' ? $v : null;
    }

    /**
     * 返回本地扩展中可从商店升级的条目，键为扩展名。
     *
     * @param StoreCatalog|null $catalog 复用调用方已取到的目录，避免同一次请求重复拉取。
     */
    public static function updatesForInstalled(string $kind, array $installedVersions, ?StoreCatalog $catalog = null): array
    {
        if (!in_array($kind, array_keys(self::KIND_FILE), true)) {
            return [];
        }
        $catalog ??= self::catalog($kind);
        // 过期缓存只用于展示，不能据此给出更新入口；远程目录恢复后再重新计算。
        if (!$catalog->isInstallable()) {
            return [];
        }
        $updates = [];
        foreach ($catalog->items as $item) {
            $name = (string) ($item['name'] ?? '');
            $localVersion = $installedVersions[$name] ?? null;
            $latestVersion = trim((string) ($item['version'] ?? ''));
            if (!is_string($localVersion) || $latestVersion === ''
                || self::compareVersions($localVersion, $latestVersion) >= 0) {
                continue;
            }
            try {
                self::assertCompatible($item);
            } catch (\RuntimeException) {
                continue;
            }
            $updates[$name] = [
                'version' => $latestVersion,
                'changelog' => (string) ($item['changelog'] ?? ''),
            ];
        }
        return $updates;
    }

    /** 从商店安装（已安装 → 拒绝，提示直接更新） */
    public static function installFromStore(string $kind, string $name, string $base, array $item): array
    {
        self::assertValidKind($kind);
        self::assertValidName($name);
        self::assertCompatible($item);
        if (self::getInstalledVersion($kind, $name) !== null) {
            throw new \RuntimeException('已安装，可直接更新');
        }
        $buffer = self::downloadZip($base, $item);
        self::validateZip($buffer);
        self::assertPackageIdentity($buffer, $kind, $name, (string) ($item['version'] ?? ''));
        if ($kind === 'theme') {
            return Theme::installFromBuffer($buffer);
        }
        return Plugin::installFromBuffer($buffer, $name . '@store');
    }

    /**
     * 从商店更新：先校验包身份；主题使用安装器原子替换，插件保留备份/恢复流程。
     */
    public static function updateFromStore(string $kind, string $name, string $base, array $item): array
    {
        self::assertValidKind($kind);
        self::assertValidName($name);
        self::assertCompatible($item);
        $installedVersion = self::getInstalledVersion($kind, $name);
        if ($installedVersion === null) {
            throw new \RuntimeException('未安装，请先安装');
        }
        $targetVersion = trim((string) ($item['version'] ?? ''));
        if ($targetVersion === '' || self::compareVersions($targetVersion, $installedVersion) <= 0) {
            throw new \RuntimeException('该商店版本不高于当前已安装版本（v' . $installedVersion . '），无需更新');
        }
        $buffer = self::downloadZip($base, $item);
        self::validateZip($buffer);
        self::assertPackageIdentity($buffer, $kind, $name, $targetVersion);
        if ($kind === 'theme') {
            // 主题安装器先验证完整包，再原子替换目录；验证失败时旧主题始终可用。
            return Theme::installFromBuffer($buffer);
        }
        $root = $kind === 'theme' ? Theme::root() : Plugin::root();
        $target = $root . '/' . $name;
        $bak = $root . '/.bak-store-' . bin2hex(random_bytes(4));
        if (!self::copyDir($target, $bak)) {
            throw new \RuntimeException('更新失败：无法备份旧版本');
        }
        try {
            if (!self::rmDir($target)) {
                throw new \RuntimeException('无法移除旧版本');
            }
            $result = $kind === 'theme'
                ? Theme::installFromBuffer($buffer)
                : Plugin::installFromBuffer($buffer, $name . '@store');
        } catch (\Throwable $e) {
            self::rmDir($target);
            self::copyDir($bak, $target);
            self::rmDir($bak);
            throw new \RuntimeException('更新失败：' . $e->getMessage() . '（已恢复旧版本）');
        }
        self::rmDir($bak);
        return $result;
    }

    private static function assertValidName(string $name): void
    {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new \RuntimeException('商店条目名称不合法');
        }
    }

    private static function assertValidKind(string $kind): void
    {
        if (!isset(self::KIND_FILE[$kind])) throw new \RuntimeException('商店应用类型不合法');
    }

    /** 下载包必须与所选目录条目的身份和版本一致，不能替换另一个应用。 */
    private static function assertPackageIdentity(string $buffer, string $kind, string $name, string $version): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'pfstore-id-');
        if ($tmp === false) throw new \RuntimeException('无法校验商店包身份');
        $zip = new \ZipArchive();
        $opened = false;
        try {
            if (file_put_contents($tmp, $buffer) !== strlen($buffer) || $zip->open($tmp) !== true) {
                throw new \RuntimeException('无法读取商店安装包');
            }
            $opened = true;
            $raw = $zip->getFromName($name . '/' . $kind . '.json');
            $manifest = is_string($raw) ? json_decode($raw, true) : null;
            if (!is_array($manifest) || ($manifest['name'] ?? null) !== $name
                || !is_string($manifest['version'] ?? null) || $version === ''
                || self::compareVersions($manifest['version'], $version) !== 0) {
                throw new \RuntimeException('商店安装包的名称或版本与目录条目不一致');
            }
        } finally {
            if ($opened) $zip->close();
            @unlink($tmp);
        }
    }

    /**
     * 安装/更新前校验 PHP 版本门槛（目录条目 requiresPhp）。
     * 兼容旧数据：仅当值形如 PHP 版本（主版本 ≥ 5）时校验，旧式 pafish 版本号（如 1.x）忽略。
     */
    private static function assertCompatible(array $item): void
    {
        $requiresPhp = trim((string) ($item['requiresPhp'] ?? ''));
        if ($requiresPhp === '' || preg_match('/^(?:[5-9]|[1-9][0-9])(?:\.[0-9]+){0,2}$/', $requiresPhp) !== 1) {
            return;
        }
        $parts = array_pad(array_map('intval', explode('.', $requiresPhp)), 3, 0);
        $minId = $parts[0] * 10000 + $parts[1] * 100 + $parts[2];
        if (PHP_VERSION_ID < $minId) {
            throw new \RuntimeException('该应用要求 PHP ' . $requiresPhp . ' 及以上版本（当前 PHP ' . PHP_VERSION . '），请升级 PHP 后重试');
        }
    }

    /**
     * 读取目录缓存原始内容：不做新鲜度判断，由 catalog() 决定怎么用。
     *
     * @return array{items: array, at: int, fail: array|null}|null
     */
    private static function readCatalogCache(string $kind): ?array
    {
        $path = PAFISH_ROOT . '/runtime/store_catalog_' . $kind . '.json';
        $raw = @file_get_contents($path);
        if ($raw === false) {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || (int)($data['v'] ?? 0) !== self::CATALOG_CACHE_VERSION
            || !isset($data['at']) || !is_array($data['items'] ?? null)) {
            return null;
        }
        // A catalog cached before text normalization may still contain legacy
        // rich-text fields. Normalize on read as well so the fix takes effect
        // immediately, without requiring an administrator to clear the cache.
        foreach ($data['items'] as &$item) {
            if (!is_array($item)) {
                continue;
            }
            $item['description'] = self::plainText($item['description'] ?? '');
            $item['changelog'] = self::plainText($item['changelog'] ?? '');
        }
        unset($item);
        return [
            'items' => $data['items'],
            'at' => (int) $data['at'],
            'fail' => is_array($data['fail'] ?? null) ? $data['fail'] : null,
            'etag' => is_string($data['etag'] ?? null) ? $data['etag'] : '',
        ];
    }

    private static function writeCatalogCache(string $kind, array $items, ?int $at = null, ?array $fail = null, string $etag = ''): void
    {
        $payload = ['v' => self::CATALOG_CACHE_VERSION, 'at' => $at ?? time(), 'items' => $items];
        if ($fail !== null) {
            $payload['fail'] = $fail;
        }
        if ($etag !== '') {
            $payload['etag'] = $etag;
        }
        self::atomicWrite(PAFISH_ROOT . '/runtime/store_catalog_' . $kind . '.json', $payload);
    }

    /** 以临时文件和 rename 原子写入目录缓存。 */
    private static function atomicWrite(string $path, array $payload): void
    {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return;
        }
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
            @unlink($tmp);
            return;
        }
        for ($attempt = 0; $attempt < 5; $attempt++) {
            if (@rename($tmp, $path)) {
                return;
            }
            usleep(2000);
        }
        @unlink($tmp);
    }

    /**
     * 下载 zip 包：base=''（本地兜底）→ 从 public/store 直读；否则相对路径拼 base，
     * http(s) 直用。远程下载失败也尝试本地兜底（目录来自远程但 zip 失效时）
     */
    private static function downloadZip(string $base, array $item): string
    {
        $zip = (string) ($item['zip'] ?? '');
        if ($zip === '') {
            throw new \RuntimeException('商店条目缺少 zip 地址');
        }
        $headers = [];

        if (!empty($item['paid'])) {
            $token = trim((string) Settings::get('store_account_token', ''));
            if ($token === '') {
                throw new \RuntimeException('该应用需要已绑定且已购买的官网账号，请先在「站点设置 → 应用商店」中绑定账号');
            }
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        if (preg_match('#^https?://#i', $zip) === 1) {
            if (preg_match('#^https://#i', $zip) !== 1) {
                throw new \RuntimeException('商店安装包必须通过 HTTPS 下载');
            }
            if (!empty($item['paid'])) {
                throw new \RuntimeException('付费应用安装包必须通过官方商城地址下载');
            }
            $buffer = self::httpGet($zip, $headers);
        } elseif ($base !== '') {
            try {
                $buffer = self::httpGet(rtrim($base, '/') . '/' . ltrim($zip, '/'), $headers);
            } catch (\Throwable $e) {

                if (!empty($item['paid'])) {
                    throw $e;
                }
                $local = self::readLocalZip($zip);
                if ($local === null) {
                    throw $e;
                }
                $buffer = $local;
            }
        } else {
            if (!empty($item['paid'])) {
                throw new \RuntimeException('付费应用需要连接官方商城完成账号权益校验');
            }
            $local = self::readLocalZip($zip);
            if ($local === null) {
                throw new \RuntimeException('内置商店缺少安装包：' . $zip);
            }
            $buffer = $local;
        }
        // Remote packages must be pinned to the digest declared by their catalog.
        if ($base !== '' && trim((string) ($item['sha256'] ?? '')) === '') {
            throw new \RuntimeException('远程商店条目缺少 sha256，已拒绝安装');
        }
        self::verifySha256($buffer, (string) ($item['sha256'] ?? ''));
        return $buffer;
    }

    /** 目录声明 sha256 时校验包完整性（旧目录无该字段则跳过） */
    private static function verifySha256(string $buffer, string $expected): void
    {
        $expected = strtolower(trim($expected));
        if ($expected === '') {
            return;
        }
        if (preg_match('/^[0-9a-f]{64}$/', $expected) !== 1) {
            throw new \RuntimeException('商店条目 sha256 格式不合法');
        }
        if (!hash_equals($expected, hash('sha256', $buffer))) {
            throw new \RuntimeException('安装包校验失败（sha256 不匹配），可能已被篡改，请勿安装');
        }
    }

    /** 从 public/store 读取本地安装包（zip 路径如 /store/{name}.zip） */
    private static function readLocalZip(string $zip): ?string
    {
        if ($zip === '' || str_contains($zip, '\\') || preg_match('/[\x00-\x1f\x7f]/', $zip)) {
            return null;
        }
        $name = ltrim($zip, '/');
        if (str_starts_with($name, 'store/')) {
            $name = substr($name, strlen('store/'));
        }
        if ($name === '' || preg_match('#(?:^|/)\.\.(?:/|$)#', $name)) {
            return null;
        }
        $root = realpath(dirname(__DIR__, 2) . '/public/store');
        $path = $root === false ? false : realpath($root . DIRECTORY_SEPARATOR . $name);
        if ($root === false || $path === false || !str_starts_with($path, $root . DIRECTORY_SEPARATOR) || !is_file($path)) return null;
        $data = @file_get_contents($path);
        return $data === false ? null : $data;
    }

    /** 读取本地内置商店目录（public/store，直读文件；损坏时返回空） */
    private static function readLocalCatalog(string $kind): array
    {
        $file = self::KIND_FILE[$kind] ?? 'themes.json';
        $path = dirname(__DIR__, 2) . '/public/store/' . $file;
        $body = @file_get_contents($path);
        if ($body === false) {
            return [];
        }
        return self::parseCatalog($body);
    }

    /**
     * 解析官网运行时目录（runtime-store/v1）：{protocol, items:[{slug, title, version,
     * requiresPhp, description, author, licenseRequired, packageSha256, packageSize,
     * zip, changelog, screenshots, publishedAt, ...}]} → 统一条目格式
     * kind：theme → kind=theme；plugin → kind=plugin
     */
    private static function parseRuntimeCatalog(string $body, string $kind): array
    {
        $raw = json_decode($body, true);
        if (!is_array($raw) || ($raw['protocol'] ?? '') !== 'pafish-runtime-store/v1'
            || !isset($raw['items']) || !is_array($raw['items'])) {
            throw new \RuntimeException('目录格式不正确');
        }
        $expectKind = $kind === 'theme' ? 'theme' : 'plugin';
        $items = [];
        foreach ($raw['items'] as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            if (($entry['kind'] ?? '') !== $expectKind) {
                continue;
            }
            $name = (string) ($entry['slug'] ?? '');
            $title = (string) ($entry['title'] ?? '');
            $version = (string) ($entry['version'] ?? '');
            $zip = (string) ($entry['zip'] ?? '');
            if ($name === '' || $title === '' || $version === '' || $zip === '') {
                continue;
            }
            if (preg_match(self::NAME_PATTERN, $name) !== 1) {
                continue;
            }
            $shots = $entry['screenshots'] ?? [];
            $items[] = [
                'id' => isset($entry['id']) ? (string) $entry['id'] : $name,
                'name' => $name,
                'title' => $title,
                'version' => $version,
                'description' => self::plainText($entry['summary'] ?? ($entry['description'] ?? '')),
                'summary' => self::plainText($entry['summary'] ?? ''),
                'author' => self::catalogAuthor($entry),
                'authorUrl' => isset($entry['authorUrl']) ? (string) $entry['authorUrl'] : (isset($entry['author_url']) ? (string) $entry['author_url'] : ''),
                'category' => isset($entry['category']) ? (string) $entry['category'] : '',
                'zip' => $zip,
                'preview' => self::catalogCover($entry),
                'screenshots' => is_array($shots) ? array_values(array_filter($shots, static fn ($shot): bool => is_string($shot) && trim($shot) !== '')) : [],
                'sha256' => isset($entry['packageSha256']) ? (string) $entry['packageSha256'] : '',
                'packageSize' => isset($entry['packageSize']) ? max(0, (int) $entry['packageSize']) : 0,
                'publishedAt' => isset($entry['publishedAt']) ? (string) $entry['publishedAt'] : '',
                'homepage' => isset($entry['homepage']) ? (string) $entry['homepage'] : '',
                'requires' => self::normalizeRequirements($entry['requires'] ?? ($entry['dependencies'] ?? [])),
                'requiresPhp' => isset($entry['requiresPhp']) ? (string) $entry['requiresPhp'] : (isset($entry['requiresPafish']) ? (string) $entry['requiresPafish'] : ''),
                'paid' => !empty($entry['licenseRequired']),
                'changelog' => self::plainText($entry['changelog'] ?? ''),
            ];
        }
        return $items;
    }

    private static function validateZip(string $buffer): void
    {
        if (strlen($buffer) <= 0 || strlen($buffer) > self::MAX_ZIP_BYTES) {
            throw new \RuntimeException('包大小需在 10MB 以内');
        }
        $tmp = tempnam(sys_get_temp_dir(), 'pfstore');
        if ($tmp === false || @file_put_contents($tmp, $buffer) === false) {
            throw new \RuntimeException('包校验失败：无法写入临时文件');
        }
        $zip = new \ZipArchive();
        try {
            if ($zip->open($tmp) !== true) {
                throw new \RuntimeException('不是有效的 zip 压缩包');
            }
            $count = $zip->numFiles;
            if ($count <= 0) {
                throw new \RuntimeException('zip 包为空');
            }
            ZipSafety::assertWithinLimits($zip);
            $top = null;
            for ($i = 0; $i < $count; $i++) {
                $entryName = (string) $zip->getNameIndex($i);
                $normalized = str_replace('\\', '/', $entryName);
                $trimmed = rtrim($normalized, '/');
                if ($trimmed === '') {
                    throw new \RuntimeException('商店包包含意外路径：' . $entryName);
                }
                $parts = explode('/', $trimmed);
                if ($top === null) {
                    $top = $parts[0];
                } elseif ($top !== $parts[0]) {
                    throw new \RuntimeException('商店包必须只含一个顶层目录');
                }
                foreach ($parts as $seg) {
                    if ($seg === '..' || $seg === '') {
                        throw new \RuntimeException('商店包包含意外路径：' . $entryName);
                    }
                    if (str_contains($seg, ':')) {
                        throw new \RuntimeException('商店包包含非法路径：' . $entryName);
                    }
                }
            }
        } finally {
            if ($zip->status !== \ZipArchive::ER_OK) {
                @$zip->close();
            }
            @unlink($tmp);
        }
    }

    private static function httpGet(string $url, array $headers = []): string
    {
        return OutboundHttp::get($url, self::MAX_ZIP_BYTES, $headers);
    }

    /** 解析本地目录 JSON：非法条目（缺字段/名称不合法）跳过 */
    private static function parseCatalog(string $body): array
    {
        $raw = json_decode($body, true);
        if (!is_array($raw)) {
            return [];
        }
        $items = [];
        foreach ($raw as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $name = (string) ($entry['name'] ?? '');
            $title = (string) ($entry['title'] ?? '');
            $version = (string) ($entry['version'] ?? '');
            $zip = (string) ($entry['zip'] ?? '');
            if ($name === '' || $title === '' || $version === '' || $zip === '') {
                continue;
            }
            if (preg_match(self::NAME_PATTERN, $name) !== 1) {
                continue;
            }
            $items[] = [
                'id' => isset($entry['id']) ? (string) $entry['id'] : $name,
                'name' => $name,
                'title' => $title,
                'version' => $version,
                'description' => self::plainText($entry['summary'] ?? ($entry['description'] ?? '')),
                'summary' => self::plainText($entry['summary'] ?? ''),
                'author' => self::catalogAuthor($entry),
                'authorUrl' => isset($entry['authorUrl']) ? (string) $entry['authorUrl'] : (isset($entry['author_url']) ? (string) $entry['author_url'] : ''),
                'category' => isset($entry['category']) ? (string) $entry['category'] : '',
                'zip' => $zip,
                'preview' => self::catalogCover($entry),
                'screenshots' => isset($entry['screenshots']) && is_array($entry['screenshots']) ? array_values(array_filter($entry['screenshots'], static fn ($shot): bool => is_string($shot) && trim($shot) !== '')) : [],
                'paid' => !empty($entry['paid']) || !empty($entry['licenseRequired']),
                'changelog' => self::plainText($entry['changelog'] ?? ''),
                'packageSize' => isset($entry['packageSize']) ? max(0, (int) $entry['packageSize']) : 0,
                'publishedAt' => isset($entry['publishedAt']) ? (string) $entry['publishedAt'] : '',
                'homepage' => isset($entry['homepage']) ? (string) $entry['homepage'] : '',
                'requires' => self::normalizeRequirements($entry['requires'] ?? ($entry['dependencies'] ?? [])),
            ];
        }
        return $items;
    }

    private static function catalogCover(array $entry): string
    {
        foreach (['coverUrl', 'cover_url', 'cover', 'preview'] as $key) {
            $value = trim((string)($entry[$key] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }
        return '';
    }

    /** 官网目录优先使用开发者昵称，同时兼容旧目录的 author 字段。 */
    private static function catalogAuthor(array $entry): string
    {
        foreach (['developerName', 'developer_name', 'nickname', 'author'] as $key) {
            $value = $entry[$key] ?? null;
            if (is_scalar($value) && trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }
        return '';
    }

    /** 兼容目录中的 requires/dependencies 字段，仅保留可读字符串项。 */
    private static function normalizeRequirements(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $key => $item) {
            if (is_string($key) && !is_int($key) && trim($key) !== '' && is_scalar($item) && trim((string) $item) !== '') {
                $out[] = trim($key) . ' ' . trim((string) $item);
            } elseif (is_string($item) && trim($item) !== '') {
                $out[] = trim($item);
            }
        }
        return array_values(array_unique($out));
    }

    /** 将目录描述转换为后台可显示的纯文本。 */
    private static function plainText(mixed $value): string
    {
        if (!is_scalar($value) && $value !== null) {
            return '';
        }
        $html = (string) $value;
        // 兼容实体编码的旧目录描述。
        for ($i = 0; $i < 2; $i++) {
            $decoded = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($decoded === $html) {
                break;
            }
            $html = $decoded;
        }
        $html = preg_replace('/<\s*br\s*\/?>/i', "\n", $html) ?? $html;
        $html = preg_replace('/<\s*\/?\s*(?:p|div|li|h[1-6]|tr)\b[^>]*>/i', "\n", $html) ?? $html;
        $text = strip_tags($html);
        $text = str_replace("\xC2\xA0", ' ', $text);
        $text = preg_replace('/[ \t]*\R[ \t]*/u', "\n", $text) ?? $text;
        return trim($text);
    }

    /** SPL 递归复制目录（Windows 上不依赖 rename） */
    private static function copyDir(string $src, string $dst): bool
    {
        if (!is_dir($src) || !@mkdir($dst, 0755, true)) {
            return false;
        }
        try {
            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($items as $item) {
                $to = $dst . '/' . $items->getSubPathname();
                if ($item->isDir()) {
                    if (!@mkdir($to, 0755, true)) {
                        return false;
                    }
                } elseif (!@copy($item->getPathname(), $to)) {
                    return false;
                }
            }
        } catch (\UnexpectedValueException $e) {
            return false;
        }
        return true;
    }

    /** SPL 递归删除目录（不存在/成功 → true；失败 → false） */
    private static function rmDir(string $dir): bool
    {
        $paths = [];
        try {
            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($items as $item) {
                $paths[] = [$item->getPathname(), $item->isDir()];
            }
        } catch (\UnexpectedValueException $e) {
            return !is_dir($dir);
        }
        foreach ($paths as [$path, $isDir]) {
            if (!self::rmRemove($path, $isDir)) {
                return false;
            }
        }
        return self::rmRemove($dir, true);
    }

    /** 删除文件/空目录；失败时换名重删（同 Plugin::rmRemove，见其注释） */
    private static function rmRemove(string $path, bool $isDir): bool
    {
        if ($isDir ? @rmdir($path) : @unlink($path)) {
            return true;
        }
        $tmp = dirname($path) . '/.' . basename($path) . '.del' . bin2hex(random_bytes(3));
        if (!@rename($path, $tmp)) {
            return false;
        }
        return $isDir ? @rmdir($tmp) : @unlink($tmp);
    }
}
