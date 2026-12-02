<?php

declare(strict_types=1);

use Pafish\Core\Config;
use Pafish\Core\Session;
use Pafish\Core\Url;
use Slim\Factory\AppFactory;

/**
 * 应用装配：配置 → 自动加载 → 会话 → Slim 应用 → 中间件 → 路由
 * 返回 Slim\App 实例
 */

define('PAFISH_ROOT', dirname(__DIR__));

ini_set('display_errors', '0');
require_once __DIR__ . '/Core/Logger.php';
require_once __DIR__ . '/Core/RequestPath.php';
register_shutdown_function(static function (): void {
    $last = error_get_last();
    if (is_array($last) && in_array((int) ($last['type'] ?? 0), [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        \Pafish\Core\Logger::error(sprintf(
            'fatal error: %s in %s:%d',
            (string) ($last['message'] ?? 'unknown error'),
            (string) ($last['file'] ?? 'unknown'),
            (int) ($last['line'] ?? 0)
        ));
        if (!headers_sent()) {
            http_response_code(500);
            echo '服务器内部错误';
        }
    }
    // 把本次请求内被去重合并掉的故障次数汇总成一行，避免同一故障刷爆日志
    if (class_exists(\Pafish\Core\Logger::class)) {
        \Pafish\Core\Logger::flushSuppressed();
    }
});

// 入口路径归一化：支持根目录/子目录、index.php?p=、index.php/路径三种形式。
$__scriptName = (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php');
$__scriptPath = parse_url($__scriptName, PHP_URL_PATH) ?: '/index.php';
$__scriptPath = '/' . ltrim(str_replace('\\', '/', (string) $__scriptPath), '/');
$__base = '';
if (preg_match('#^(.*?)/index\\.php(?:/.*)?$#i', $__scriptPath, $__scriptMatch) === 1) {
    $__base = rtrim((string) ($__scriptMatch[1] ?? ''), '/');
}
$__normalizePath = static fn (string $path, ?string $queryPath = null): array =>
    \Pafish\Core\RequestPath::normalize(
        $path,
        $__base,
        $queryPath,
        (string) ($_SERVER['PATH_INFO'] ?? $_SERVER['ORIG_PATH_INFO'] ?? '')
    );

// 静态资源在框架启动前直出；子目录部署时匹配已去掉站点前缀。
$__requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$__queryPath = $_GET['p'] ?? null;
[, $__path] = $__normalizePath(
    (string) $__requestPath,
    is_string($__queryPath) ? $__queryPath : null
);
// 静态资源既支持 /css/ 直链，也兼容历史模板生成的 /public/css/ 地址。
if (str_starts_with($__path, '/public/')) {
    $__path = substr($__path, strlen('/public'));
}
$__dir = null;
foreach (['css', 'fonts', 'js', 'uploads', 'vendor'] as $__candidate) {
    if (str_starts_with($__path, '/' . $__candidate . '/')) {
        $__dir = $__candidate;
        break;
    }
}
if ($__dir !== null) {
    if (str_contains($__path, '..')) {
        http_response_code(400);
        exit;
    }
    $__file = PAFISH_ROOT . '/public' . $__path;
    if (!is_file($__file)) {
        http_response_code(404);
        exit;
    }
    // 某些 Nginx 配置通过 error_page 404 回退到 index.php，

    http_response_code(200);
    $__types = [
        'css' => 'text/css; charset=utf-8',
        'js' => 'application/javascript; charset=utf-8',
        'mjs' => 'application/javascript; charset=utf-8',
        'json' => 'application/json; charset=utf-8',
        'map' => 'application/json; charset=utf-8',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'avif' => 'image/avif',
        'svg' => 'image/svg+xml',
        'ico' => 'image/x-icon',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf' => 'font/ttf',
        'eot' => 'application/vnd.ms-fontobject',
        'otf' => 'font/otf',
        'mp3' => 'audio/mpeg',
        'mp4' => 'video/mp4',
        'webm' => 'video/webm',
        'ogg' => 'audio/ogg',
        'wav' => 'audio/wav',
        'zip' => 'application/zip',
        'txt' => 'text/plain; charset=utf-8',
        'md' => 'text/markdown; charset=utf-8',
        'xml' => 'application/xml; charset=utf-8',
    ];
    $__ext = strtolower(pathinfo($__file, PATHINFO_EXTENSION));
    if ($__dir === 'uploads') {
        if (preg_match('/\.(?:php[0-9]?|phtml|pht|phar|cgi|pl|py|sh|shtml|htaccess|htpasswd)(?:\.|$)/i', basename($__file))) {
            http_response_code(404);
            exit;
        }
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: sandbox; default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'");
    }
    header('Content-Type: ' . ($__types[$__ext] ?? 'application/octet-stream'));
    header('Content-Length: ' . (string) filesize($__file));
    header('Cache-Control: ' . ($__dir === 'uploads' ? 'no-cache' : 'public, max-age=86400'));
    readfile($__file);
    exit;
}

// 主题资源直出，并兼容旧资源地址。
if (str_starts_with($__path, '/themes/') || str_starts_with($__path, '/theme-assets/')) {
    $__prefix = str_starts_with($__path, '/theme-assets/') ? '/theme-assets/' : '/themes/';
    $__assetPath = trim(substr($__path, strlen($__prefix)), '/');
    [$__theme, $__requested] = array_pad(explode('/', $__assetPath, 2), 2, '');
    $__requested = trim((string) $__requested, '/');
    $__relative = str_starts_with($__requested, 'assets/')
        ? substr($__requested, 7)
        : $__requested;
    $__types = [
        'css' => 'text/css; charset=utf-8',
        'js' => 'application/javascript; charset=utf-8',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'avif' => 'image/avif',
        'svg' => 'image/svg+xml',
        'ico' => 'image/x-icon',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf' => 'font/ttf',
        'eot' => 'application/vnd.ms-fontobject',
        'otf' => 'font/otf',
        'mp3' => 'audio/mpeg',
        'mp4' => 'video/mp4',
        'webm' => 'video/webm',
        'ogg' => 'audio/ogg',
        'wav' => 'audio/wav',
        'json' => 'application/json; charset=utf-8',
        'map' => 'application/json; charset=utf-8',
        'txt' => 'text/plain; charset=utf-8',
        'xml' => 'application/xml',
        'webmanifest' => 'application/manifest+json; charset=utf-8',
        'wasm' => 'application/wasm',
    ];
    $__ext = strtolower(pathinfo($__relative, PATHINFO_EXTENSION));
    if (
        preg_match('/^[a-z0-9_-]{1,50}$/', $__theme) !== 1
        || $__relative === ''
        || !isset($__types[$__ext])
        || str_contains($__relative, '..')
        || str_contains($__relative, "\0")
        || str_contains($__relative, '\\')
        || str_contains($__relative, '//')
    ) {
        http_response_code(404);
        exit;
    }
    $__candidates = str_starts_with($__requested, 'assets/')
        ? ['assets/' . $__relative, $__relative]
        : [$__relative, 'assets/' . $__relative];
    $__file = null;
    foreach (array_values(array_unique($__candidates)) as $__candidate) {
        $__candidateFile = PAFISH_ROOT . '/themes/' . $__theme . '/' . $__candidate;
        if (is_file($__candidateFile)) {
            $__file = $__candidateFile;
            break;
        }
    }
    if ($__file === null) {
        http_response_code(404);
        exit;
    }
    // 兼容 error_page 404 → index.php 的主机配置，避免资源正文带着 404 状态返回。
    http_response_code(200);
    header('Content-Type: ' . $__types[$__ext]);
    header('Content-Length: ' . (string) filesize($__file));
    header('Cache-Control: public, max-age=86400');
    readfile($__file);
    exit;
}

// 1. Composer 自动加载（发布包已包含 vendor）
require PAFISH_ROOT . '/vendor/autoload.php';

// 2. 配置：新安装使用 runtime/config.php，旧站根目录 config.php 仍兼容。
$configFile = Config::resolveFile(PAFISH_ROOT);
if ($configFile === null) {
    (new \Slim\ResponseEmitter())->emit(
        (new \Slim\Psr7\Response(302))->withHeader('Location', ($__base !== '' ? $__base : '') . '/install.php')
    );
    exit;
}
Config::load($configFile);

// Editor assets only need the enabled-plugin list and file whitelist. Do not run
// migrations, acquire the user's session lock or boot extensions per JS/CSS/font.
if (str_starts_with($__path, '/editor-assets/')) {
    Url::init($__scriptName);
    [$__plugin, $__asset] = array_pad(explode('/', substr($__path, strlen('/editor-assets/')), 2), 2, '');
    $__request = \Slim\Factory\ServerRequestCreatorFactory::create()->createServerRequestFromGlobals();
    $__response = (new \Pafish\Http\EditorAssetController())->serve($__request, new \Slim\Psr7\Response(), [
        'plugin' => $__plugin, 'path' => $__asset,
    ]);
    (new \Slim\ResponseEmitter())->emit($__response);
    exit;
}

// Apply small, idempotent schema migrations before controllers query new fields.
try {
    \Pafish\Services\Migrator::run(\Pafish\Core\DB::pdo(), PAFISH_ROOT . '/migrations');
} catch (\Throwable $e) {
    // Keep the normal error handler in charge of the request; migration errors are not hidden.
    throw $e;
}

// 3. 运行环境
date_default_timezone_set((string) Config::get('timezone', 'Asia/Shanghai'));
mb_internal_encoding('UTF-8');
Url::init($_SERVER['SCRIPT_NAME'] ?? '/index.php');

// 4. 会话与全局辅助函数
Session::start();
require __DIR__ . '/Core/helpers.php';
\Pafish\Core\I18n::setLocale((string) \Pafish\Services\Settings::get('site_locale', 'zh-CN'));
\Pafish\Services\ThemePreview::prepare($__path);
\Pafish\Services\ThemeDemo::prepare($__path, $_GET, $_SERVER['REQUEST_METHOD'] ?? 'GET');
\Pafish\Services\Theme::boot();

// 5. Slim 应用（PHP-DI 容器，控制器自动装配）
$container = new DI\Container();
AppFactory::setContainer($container);
$app = AppFactory::create();
$app->setBasePath(Url::base());

// 6. 中间件：共享请求体解析、路径归一化、站内重定向与错误处理栈。
\Pafish\Core\HttpMiddleware::install($app, $__normalizePath, (bool) Config::get('debug', false));

// 7.5 插件系统启动：注册激活插件的钩子 + 系统注入渲染器 + 云存储管线
// 定时任务失败不阻断前台请求。
\Pafish\Services\Plugin::boot();
\Pafish\Services\ThemeDemo::validateRoutes();

// 7.6 定时发布兜底：无 cron 环境时由请求低频触发（runtime/scheduler.lock 60s 限频），
// 让后台文章状态及时同步；有 cron 时该调用几乎不执行查询。失败不阻断请求。
try {
    if (\Pafish\Services\ThemeDemo::name() === null) \Pafish\Services\Scheduler::maybeRun();
} catch (\Throwable $e) {
    // 不影响本次请求，但要留痕：否则"定时文章到点没上线"会毫无线索。
    \Pafish\Core\Logger::exception('[pafish-scheduler] 定时发布兜底执行失败', $e);
}

// 8. 路由
require __DIR__ . '/Http/routes.php';

return $app;
