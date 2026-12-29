<?php

declare(strict_types=1);

use Pafish\Http\HomeController;
use Pafish\Http\PostController;
use Pafish\Http\AiContentController;
use Pafish\Http\CategoryController;
use Pafish\Http\TagController;
use Pafish\Http\ArchiveController;
use Pafish\Http\SearchController;
use Pafish\Http\PageController;
use Pafish\Http\RssController;
use Pafish\Http\SitemapController;
use Pafish\Http\RobotsController;
use Pafish\Http\AuthPageController;
use Pafish\Http\AuthApiController;
use Pafish\Http\AppAuthController;
use Pafish\Http\AppContentController;
use Pafish\Http\AppTokenMiddleware;
use Pafish\Http\CommentApiController;
use Pafish\Http\ExtensionController;
use Pafish\Http\UserController;
use Pafish\Admin\AdminAuthMiddleware;
use Pafish\Admin\DashboardController;
use Pafish\Admin\AdminSearchController;
use Pafish\Admin\PostsController;
use Pafish\Admin\PagesController;
use Pafish\Admin\CategoriesController;
use Pafish\Admin\TagsController;
use Pafish\Admin\MediaController;
use Pafish\Admin\CommentsController;
use Pafish\Admin\LinksController;
use Pafish\Admin\NavController;
use Pafish\Admin\WidgetsController;
use Pafish\Admin\SettingsController;
use Pafish\Admin\UsersController;
use Pafish\Admin\ProfileController;
use Pafish\Admin\BackupController;
use Pafish\Admin\ExtensionDataController;
use Pafish\Admin\AppearanceController;
use Pafish\Admin\PluginsController;
use Pafish\Admin\StoreController;
use Pafish\Admin\UpgradeController;
use Pafish\Admin\ApiController;
use Pafish\Admin\TransferController;
use Pafish\Api\V1Controller;
use Pafish\Http\StaticFileController;
use Pafish\Http\ThemeAssetController;
use Pafish\Http\MicroController;

/**
 * 路由注册。
 */

$app->get('/', [HomeController::class, 'index']);

// 文章详情与互动
// AI 可读内容层：Markdown 版本（必须先于 /post/{slug} 注册，否则会被 slug 路由吞掉）
$app->get('/post/id/{id:[1-9][0-9]*}.md', [AiContentController::class, 'post']);
$app->get('/post/{slug}.md', [AiContentController::class, 'post']);
$app->get('/{year:\d{4}}/{month:\d{2}}/{slug}.md', [AiContentController::class, 'post']);
$app->get('/post/id/{id:[1-9][0-9]*}', [PostController::class, 'show']);
$app->post('/post/id/{id:[1-9][0-9]*}', [PostController::class, 'show']);
$app->get('/post/{slug}', [PostController::class, 'show']);
$app->post('/post/{slug}', [PostController::class, 'show']);
$app->get('/{year:\d{4}}/{month:\d{2}}/{slug}', [PostController::class, 'show']);
$app->post('/{year:\d{4}}/{month:\d{2}}/{slug}', [PostController::class, 'show']);
$app->post('/api/post/{id}/{kind}', [PostController::class, 'toggle']); // kind: like | favorite

// 分类、标签、归档和搜索
$app->get('/category/{slug:.*}', [CategoryController::class, 'show']);
$app->get('/categories/{slug}', [CategoryController::class, 'show']);
$app->get('/tag/{slug}', [TagController::class, 'show']);
$app->get('/tags/{slug}', [TagController::class, 'show']);
$app->get('/archives', [ArchiveController::class, 'index']);
$app->get('/search', [SearchController::class, 'index']);
$app->get('/user', [UserController::class, 'index']);
$app->post('/user', [UserController::class, 'mutate']);
$app->get('/user/card/{id:[0-9]+}', [UserController::class, 'card']);
$app->get('/user/{route:[a-z0-9_-]{1,50}}', [UserController::class, 'index']);

// 独立页面和站点订阅
// 页面 Markdown 版本（必须先于 /pages/{slug} 与 /page/{slug} 注册）
$app->get('/pages/{slug}.md', [AiContentController::class, 'page']);
$app->get('/page/{slug}.md', [AiContentController::class, 'page']);
$app->get('/pages/{slug}', [PageController::class, 'show']);
$app->get('/page/{slug}', [PageController::class, 'show']);
$app->get('/rss.xml', [RssController::class, 'index']);
$app->get('/sitemap.xml', [SitemapController::class, 'index']);
$app->get('/robots.txt', [RobotsController::class, 'index']);
$app->get('/llms.txt', [AiContentController::class, 'llms']);
// public/ 只放 favicon.svg；浏览器默认请求的 /favicon.ico 重定向过去，避免 404 落进错误日志
$app->get('/favicon.ico', [StaticFileController::class, 'favicon']);

// 扩展私有插件路由（/plugin/{name}/...）：GET/POST 均经统一权限、CSRF 与异常隔离。
// 与 /admin/plugin/{name} 一致，同时注册不带尾斜杠的形式，插件根路由（path 为 "/"）才可达。
$app->map(['GET', 'POST'], '/plugin/{name}', [ExtensionController::class, 'plugin']);
$app->map(['GET', 'POST'], '/plugin/{name}/{path:.*}', [ExtensionController::class, 'plugin']);

// 登录、注册和找回密码
$app->get('/login', [AuthPageController::class, 'login']);
$app->get('/register', [AuthPageController::class, 'register']);
$app->get('/forgot-password', [AuthPageController::class, 'forgot']);
$app->get('/reset-password', [AuthPageController::class, 'reset']);
$app->post('/login', [AuthPageController::class, 'submitLogin']);
$app->post('/register', [AuthPageController::class, 'submitRegister']);
$app->post('/forgot-password', [AuthPageController::class, 'submitForgot']);
$app->post('/reset-password', [AuthPageController::class, 'submitReset']);
$app->post('/api/auth/login', [AuthApiController::class, 'login']);
$app->get('/api/auth/session', [AuthApiController::class, 'session']);
$app->post('/api/auth/logout', [AuthApiController::class, 'logout']);
$app->post('/api/auth/send-code', [AuthApiController::class, 'sendCode']);
$app->post('/api/auth/register', [AuthApiController::class, 'register']);
$app->post('/api/auth/reset-by-code', [AuthApiController::class, 'resetByCode']);
$app->post('/api/auth/reset', [AuthApiController::class, 'reset']);
$app->post('/api/auth/forgot', [AuthApiController::class, 'forgot']);

// 评论、验证码和点赞
$app->get('/api/captcha', [CommentApiController::class, 'captcha']);
$app->post('/api/comments', [CommentApiController::class, 'create']);

// 后台管理
$app->group('/admin', function ($group) {
    $group->get('', [DashboardController::class, 'dashboard']);
    $group->get('/', [DashboardController::class, 'dashboard']);
    $group->get('/search', [AdminSearchController::class, 'index']);
    $group->post('/content/inbox', [\Pafish\Admin\ContentMetaController::class, 'inbox']);
    $group->post('/content/patterns', [\Pafish\Admin\ContentMetaController::class, 'patterns']);

    // 插件声明式后台路由；仍由 ExtensionController 统一做激活、capability、CSRF 和异常隔离。
    $group->map(['GET', 'POST'], '/plugin/{name}', [ExtensionController::class, 'adminPlugin']);
    $group->map(['GET', 'POST'], '/plugin/{name}/{path:.*}', [ExtensionController::class, 'adminPlugin']);

    // 文章管理（列表 / 编辑器 / 导入 / 保存 / 单行操作 / 批量）
    $group->get('/posts', [PostsController::class, 'index']);
    $group->get('/submissions', [PostsController::class, 'legacySubmissions']);
    $group->get('/submissions/new', [\Pafish\Admin\AccountController::class, 'newSubmission']);
    $group->get('/submissions/{id}/edit', [\Pafish\Admin\AccountController::class, 'editSubmission']);
    $group->post('/submissions/save', [\Pafish\Admin\AccountController::class, 'saveSubmission']);
    $group->post('/submissions/{id}/delete', [\Pafish\Admin\AccountController::class, 'deleteSubmission']);
    $group->get('/posts/import', [PostsController::class, 'importPage']);
    $group->post('/slug-preview', [PostsController::class, 'previewSlug']);
    // 内容修订与编辑占用（JSON）：{type} 为 post 或 page
    $group->post('/content/{type:post|page}/{id:[0-9]+}/lock', [\Pafish\Admin\ContentMetaController::class, 'lock']);
    $group->post('/content/{type:post|page}/{id:[0-9]+}/collab', [\Pafish\Admin\ContentMetaController::class, 'collab']);
    $group->get('/content/{type:post|page}/{id:[0-9]+}/shared', [\Pafish\Admin\ContentMetaController::class, 'shared']);
    $group->get('/content/{type:post|page}/{id:[0-9]+}/revisions', [\Pafish\Admin\ContentMetaController::class, 'revisions']);
    $group->get('/content/{type:post|page}/{id:[0-9]+}/revisions/page', [\Pafish\Admin\ContentMetaController::class, 'revisionsPage']);
    $group->post('/content/{type:post|page}/{id:[0-9]+}/revisions/{revisionId:[0-9]+}/restore', [\Pafish\Admin\ContentMetaController::class, 'restore']);
    $group->get('/posts/new', [PostsController::class, 'createEditor']);
    $group->get('/posts/{id}/edit', [PostsController::class, 'editEditor']);
    $group->post('/posts/save', [PostsController::class, 'save']);
    $group->post('/posts/{id}/save', [PostsController::class, 'save']);
    $group->post('/posts/{id}/review', [PostsController::class, 'review']);
    $group->post('/posts/{id}/delete', [PostsController::class, 'delete']);
    $group->post('/posts/{id}/restore', [PostsController::class, 'restore']);
    $group->post('/posts/{id}/purge', [PostsController::class, 'purge']);
    $group->post('/posts/batch', [PostsController::class, 'batch']);

    // 微语管理（列表 / 编辑 / 保存 / 软删除）
    $group->get('/micro', [\Pafish\Admin\MicroController::class, 'index']);
    $group->get('/micro/new', [\Pafish\Admin\MicroController::class, 'createEditor']);
    $group->get('/micro/{id}/edit', [\Pafish\Admin\MicroController::class, 'editEditor']);
    $group->post('/micro/save', [\Pafish\Admin\MicroController::class, 'save']);
    $group->post('/micro/{id}/save', [\Pafish\Admin\MicroController::class, 'save']);
    $group->post('/micro/{id}/delete', [\Pafish\Admin\MicroController::class, 'delete']);

    // 页面管理（列表 / 编辑器 / 保存 / 删除 / 设首页）
    $group->get('/pages', [PagesController::class, 'index']);
    $group->get('/pages/new', [PagesController::class, 'createEditor']);
    $group->get('/pages/{id}/edit', [PagesController::class, 'editEditor']);
    $group->post('/pages/save', [PagesController::class, 'save']);
    $group->post('/pages/{id}/save', [PagesController::class, 'save']);
    $group->post('/pages/{id}/delete', [PagesController::class, 'delete']);
    $group->post('/pages/set-home', [PagesController::class, 'setHome']);

    // 分类管理（树列表 / 保存 / 同级移动 / 删除）
    $group->get('/categories', [CategoriesController::class, 'index']);
    $group->post('/categories/save', [CategoriesController::class, 'save']);
    $group->post('/categories/reorder', [CategoriesController::class, 'reorder']);
    $group->post('/categories/{id}/save', [CategoriesController::class, 'save']);
    $group->post('/categories/{id}/move', [CategoriesController::class, 'move']);
    $group->post('/categories/{id}/delete', [CategoriesController::class, 'delete']);

    // 标签管理（列表 / 保存 / 删除）
    $group->get('/tags', [TagsController::class, 'index']);
    $group->post('/tags/save', [TagsController::class, 'save']);
    $group->post('/tags/{id}/save', [TagsController::class, 'save']);
    $group->post('/tags/{id}/delete', [TagsController::class, 'delete']);

    // 媒体库（列表 48/页 / 删除 / 外部资源）
    $group->get('/uploads', [MediaController::class, 'index']);
    $group->post('/uploads/{id}/delete', [MediaController::class, 'delete']);
    $group->post('/uploads/external', [MediaController::class, 'external']);
    $group->post('/uploads/rebuild-references', [MediaController::class, 'rebuildReferences']);

    // 评论审核（4 Tab 20/页 / 状态流转 / 管理员回复 / 置顶 / 按 IP 删 / 拉黑）
    $group->get('/comments', [CommentsController::class, 'index']);
    $group->post('/comments/batch', [CommentsController::class, 'batch']);
    $group->post('/comments/{id}/status', [CommentsController::class, 'status']);
    $group->post('/comments/{id}/reply', [CommentsController::class, 'reply']);
    $group->post('/comments/{id}/pin', [CommentsController::class, 'pin']);
    $group->post('/comments/{id}/delete', [CommentsController::class, 'delete']);
    $group->post('/comments/delete-by-ip', [CommentsController::class, 'deleteByIp']);
    $group->post('/comments/block-ip', [CommentsController::class, 'blockIp']);
    $group->post('/comments/block-email', [CommentsController::class, 'blockEmail']);

    // 友情链接（列表 / 保存 / 删除 / 显隐 / 上下移动）
    $group->get('/links', [LinksController::class, 'index']);
    $group->post('/links/save', [LinksController::class, 'save']);
    $group->post('/links/reorder', [LinksController::class, 'reorder']);
    $group->post('/links/{id}/save', [LinksController::class, 'save']);
    $group->post('/links/{id}/delete', [LinksController::class, 'delete']);
    $group->post('/links/{id}/toggle', [LinksController::class, 'toggle']);
    $group->post('/links/{id}/move', [LinksController::class, 'move']);

    // 导航菜单（列表 / 保存 / 删除 / 显隐 / 上下移动）
    $group->get('/nav', [NavController::class, 'index']);
    $group->post('/nav/menus/save', [NavController::class, 'saveMenu']);
    $group->post('/nav/menus/{id:[0-9]+}/save', [NavController::class, 'saveMenu']);
    $group->post('/nav/menus/{id:[0-9]+}/primary', [NavController::class, 'primaryMenu']);
    $group->post('/nav/menus/{id:[0-9]+}/clone', [NavController::class, 'cloneMenu']);
    $group->post('/nav/menus/{id:[0-9]+}/delete', [NavController::class, 'deleteMenu']);
    $group->post('/nav/save', [NavController::class, 'save']);
    $group->post('/nav/{id:[0-9]+}/save', [NavController::class, 'save']);
    $group->post('/nav/{id:[0-9]+}/delete', [NavController::class, 'delete']);
    $group->post('/nav/{id:[0-9]+}/toggle', [NavController::class, 'toggle']);
    $group->post('/nav/{id:[0-9]+}/move', [NavController::class, 'move']);

    // 侧边栏组件（列表 / 保存 / 删除 / 显隐 / 上下移动）
    $group->get('/widgets', [WidgetsController::class, 'index']);
    $group->post('/widgets/save', [WidgetsController::class, 'save']);
    $group->post('/widgets/{id}/save', [WidgetsController::class, 'save']);
    $group->post('/widgets/{id}/delete', [WidgetsController::class, 'delete']);
    $group->post('/widgets/{id}/toggle', [WidgetsController::class, 'toggle']);
    $group->post('/widgets/{id}/move', [WidgetsController::class, 'move']);

    // 站点设置
    $group->get('/settings', [SettingsController::class, 'index']);
    $group->post('/settings/save', [SettingsController::class, 'save']);
    $group->post('/settings/test-smtp', [SettingsController::class, 'testSmtp']);
    $group->post('/settings/regenerate-key', [SettingsController::class, 'regenerateApiKey']);

    // 用户管理（仅 ADMIN：资料、角色、禁用、重置密码和积分）
    $group->get('/users', [UsersController::class, 'index']);
    $group->post('/users/create', [UsersController::class, 'create']);
    $group->post('/users/bulk', [UsersController::class, 'bulk']);
    $group->get('/users/{id}/edit', [UsersController::class, 'edit']);
    $group->post('/users/{id}/save', [UsersController::class, 'update']);
    $group->post('/users/{id}/delete', [UsersController::class, 'delete']);
    $group->post('/users/{id}/role', [UsersController::class, 'updateRole']);
    $group->post('/users/{id}/toggle', [UsersController::class, 'toggleDisabled']);
    $group->post('/users/{id}/reset-password', [UsersController::class, 'resetPassword']);
    $group->post('/users/{id}/points', [UsersController::class, 'adjustPoints']);

    // 个人资料（任何登录用户）
    $group->get('/profile', [ProfileController::class, 'index']);
    $group->post('/profile/save', [ProfileController::class, 'save']);
    $group->post('/profile/avatar', [ProfileController::class, 'uploadAvatar']);
    $group->post('/profile/password', [ProfileController::class, 'changePassword']);
    $group->post('/profile/app-token/create', [ProfileController::class, 'createAppToken']);
    $group->post('/profile/app-token/{id:[0-9]+}/revoke', [ProfileController::class, 'revokeAppToken']);
    $group->post('/profile/app-token/{id:[0-9]+}/delete', [ProfileController::class, 'deleteAppToken']);

    // 数据备份（仅 ADMIN：创建/上传/下载/恢复/删除）
    $group->get('/backup', [BackupController::class, 'index']);
    $group->get('/extensions/data', [ExtensionDataController::class, 'index']);
    $group->get('/backup/download', [BackupController::class, 'download']);
    $group->post('/backup/create', [BackupController::class, 'create']);
    $group->post('/backup/upload', [BackupController::class, 'upload']);
    $group->post('/backup/restore', [BackupController::class, 'restore']);
    $group->post('/backup/delete', [BackupController::class, 'delete']);
    $group->get('/tools/transfer', [TransferController::class, 'index']);
    $group->get('/tools/transfer/export', [TransferController::class, 'export']);
    $group->post('/tools/transfer/import', [TransferController::class, 'import']);

    // 主题与外观（ADMIN+EDITOR：列表/启用/保存设置/安装 zip/卸载/导入导出）
    $group->get('/appearance', [AppearanceController::class, 'index']);
    $group->get('/appearance/export', [AppearanceController::class, 'export']);
    $group->get('/appearance/{name}', [AppearanceController::class, 'settings']);
    $group->post('/appearance/save', [AppearanceController::class, 'save']);
    $group->post('/appearance/activate', [AppearanceController::class, 'activate']);
    $group->post('/appearance/preview', [AppearanceController::class, 'preview']);
    $group->post('/appearance/preview/stop', [AppearanceController::class, 'stopPreview']);
    $group->post('/appearance/uninstall', [AppearanceController::class, 'uninstall']);
    $group->post('/appearance/install', [AppearanceController::class, 'install']);
    $group->post('/appearance/import', [AppearanceController::class, 'import']);
    $group->post('/appearance/reset', [AppearanceController::class, 'reset']);

    // 插件管理（仅 ADMIN：列表/设置页/启停/卸载/保存设置/安装 zip·URL）
    $group->get('/plugins', [PluginsController::class, 'index']);
    $group->get('/plugins/{name}', [PluginsController::class, 'settings']);
    $group->post('/plugins/activate', [PluginsController::class, 'activate']);
    $group->post('/plugins/deactivate', [PluginsController::class, 'deactivate']);
    $group->post('/plugins/uninstall', [PluginsController::class, 'uninstall']);
    $group->post('/plugins/save-settings', [PluginsController::class, 'saveSettings']);
    $group->post('/plugins/test-notification', [PluginsController::class, 'testNotification']);
    $group->post('/plugins/test-storage', [PluginsController::class, 'testStorage']);
    $group->post('/plugins/install', [PluginsController::class, 'install']);

    // 应用商店（仅 ADMIN：目录双 Tab / 安装 / 更新·回滚）
    $group->get('/store', [StoreController::class, 'index']);
    $group->get('/store/catalog', [StoreController::class, 'catalog']);
    $group->post('/store/refresh', [StoreController::class, 'refresh']);
    $group->post('/store/install', [StoreController::class, 'install']);
    $group->post('/store/update', [StoreController::class, 'update']);

    // 系统更新（仅 ADMIN：检查 / 执行，失败自动回滚）
    $group->get('/upgrade', [UpgradeController::class, 'index']);
    $group->post('/upgrade/check', [UpgradeController::class, 'check']);
    $group->post('/upgrade/run', [UpgradeController::class, 'run']);
})->add(AdminAuthMiddleware::class);

// 编辑器插件的静态资源，兼容项目根目录/public 文档根与查询串路由。
$app->get('/editor-assets/{plugin:[a-z0-9_-]+}/{path:.*}', [\Pafish\Http\EditorAssetController::class, 'serve']);

// 编辑器配套 API
$app->post('/api/upload', [ApiController::class, 'upload'])->add(AppTokenMiddleware::class);
$app->post('/api/upload/chunk', [ApiController::class, 'uploadChunk'])->add(AppTokenMiddleware::class);
$app->get('/api/uploads', [ApiController::class, 'uploads'])->add(AppTokenMiddleware::class);
$app->post('/api/md-preview', [ApiController::class, 'mdPreview'])->add(AppTokenMiddleware::class);
$app->post('/api/import-markdown', [ApiController::class, 'importMarkdown']);

// 开放 API v1（X-API-Key 鉴权）
$app->post('/api/app/auth/login', [AppAuthController::class, 'login']);
$app->get('/api/app/auth/me', [AppAuthController::class, 'me'])->add(AppTokenMiddleware::class);
$app->get('/api/app/auth/tokens', [AppAuthController::class, 'tokens'])->add(AppTokenMiddleware::class);
$app->post('/api/app/auth/tokens/{id:[0-9]+}/revoke', [AppAuthController::class, 'revoke'])->add(AppTokenMiddleware::class);
$app->post('/api/app/auth/logout', [AppAuthController::class, 'logout'])->add(AppTokenMiddleware::class);

// 私有 App 管理读取：不复用返回 HTML 的 /admin 页面。
$app->get('/api/app/posts', [AppContentController::class, 'posts'])->add(AppTokenMiddleware::class);
$app->get('/api/app/posts/{id:[0-9]+}', [AppContentController::class, 'post'])->add(AppTokenMiddleware::class);
$app->get('/api/app/stats', [AppContentController::class, 'stats'])->add(AppTokenMiddleware::class);
$app->get('/api/app/comments', [AppContentController::class, 'comments'])->add(AppTokenMiddleware::class);

// 公开只读 API v1（X-API-Key 鉴权；分类与标签同时接受 App 令牌，供编辑器选择器）
$app->get('/api/v1/posts', [V1Controller::class, 'posts']);
$app->get('/api/v1/posts/{slug}', [V1Controller::class, 'postDetail']);
$app->get('/api/v1/categories', [V1Controller::class, 'categories'])->add(AppTokenMiddleware::class);
$app->get('/api/v1/tags', [V1Controller::class, 'tags'])->add(AppTokenMiddleware::class);
$app->get('/api/v1/comments', [V1Controller::class, 'comments']);
$app->get('/api/v1/site', [V1Controller::class, 'siteInfo']);
$app->get('/api/v1/pages', [V1Controller::class, 'pages']);
$app->get('/api/v1/links', [V1Controller::class, 'links']);
$app->get('/api/v1/menus', [V1Controller::class, 'menus']);
$app->get('/api/v1/micro-statuses', [V1Controller::class, 'microStatuses']);

// 微语公开列表
$app->get('/micro', [MicroController::class, 'index']);

// ---- 旧主题资源兼容入口 ----
// 新主题资源使用 /themes/{name}/... 直链；该入口只兼容旧模板生成的 /theme-assets/... 地址。
$app->get('/theme-assets/{theme:[a-z0-9_-]+}/{path:.*}', [ThemeAssetController::class, 'serve']);
$app->get('/{dir:css|fonts|js|uploads|vendor}/{path:.*}', [StaticFileController::class, 'serve']);
// 当前主题与公开插件路由优先于文章 slug 兜底。
foreach (\Pafish\Services\ExtensionRoutes::publicRoutes() as $extensionRoute) {
    // 不能用 static 闭包：Slim 的 CallableResolver 会把路由闭包 bindTo 容器，
    // 而静态闭包无法绑定，bindTo 返回 null 后触发 TypeError（所有扩展自然路径都会 500）。
    $app->map([$extensionRoute['method']], $extensionRoute['fullPath'], function ($request, $response, $args) use ($extensionRoute) {
        return (new ExtensionController())->publicRoute($request, $response, $args, $extensionRoute);
    });
}
// 根级固定链接（/%postname%/）的 Markdown 版本，必须先于 /{slug} 兜底路由
$app->get('/{slug}.md', [AiContentController::class, 'post']);
$app->get('/{slug}', [PostController::class, 'show']);
$app->post('/{slug}', [PostController::class, 'show']);
