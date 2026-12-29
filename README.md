<p align="center">
  <a href="https://www.pafish.cn"><img src="public/favicon.svg" width="64" height="64" alt="Pafish"></a>
</p>

<h1 align="center">Pafish · 纸鱼博客</h1>

<p align="center">轻量、可独立部署的 PHP 博客系统，适合个人博客与多人内容站。</p>

<p align="center">
  <a href="https://www.pafish.cn/download"><strong>下载完整安装包</strong></a> ·
  <a href="https://docs.pafish.cn/docs">使用文档</a> ·
  <a href="https://www.pafish.cn/store">应用商店</a> ·
  <a href="https://gitee.com/shuyugit/pafish-php">Gitee</a> ·
  <a href="https://github.com/shuyu0131/pafish-php">GitHub</a>
</p>

## 快速开始

普通 PHP 主机、虚拟主机和宝塔面板都可以使用完整安装包。包内已包含运行依赖、默认主题、Sitemap 和 AI Foundation 插件，服务器无需安装 Composer 或 Node.js。

1. **下载安装包**：从[官网](https://www.pafish.cn/download)或 [Gitee 发行版](https://gitee.com/shuyugit/pafish-php/releases)选择 `pafish-php-v版本号.zip`，不要选缺少依赖的 `Source code` 源码包。
2. **配置网站**：将包含 `index.php` 的目录设为网站根目录，确保 PHP 可以写入 `runtime/`、`public/uploads/` 和 `backups/`。Nginx 配置见下方，Apache 使用随包提供的 `.htaccess`。
3. **完成安装**：访问 `/install.php`，按向导填写数据库、站点地址和管理员信息。安装成功后删除 `install.php`，通过完成页提供的链接进入后台。

使用容器？请看 [Docker Compose 部署指南](DOCKER.md)。从 Git 仓库部署时，先在项目根目录运行 `composer install --no-dev --optimize-autoloader`。

**已有站点升级**：先[备份数据库和站点文件](https://docs.pafish.cn/docs/backup-migration)，再进入后台「系统更新」检查新版本。首次升级到 1.4.0 时会分批生成历史文章和页面的搜索文本，内容较多的站点请预留升级时间。

## 写作与管理

| 场景 | 功能 |
| :--- | :--- |
| 写作发布 | Markdown 编辑、草稿、修订历史、定时发布、密码文章、独立页面与微语 |
| 多人协作 | 用户与角色、投稿审核、编辑冲突提示、协作邀请和成员提醒 |
| 阅读互动 | 分类与标签、搜索、归档、评论与回复、点赞收藏、RSS 和亮暗模式 |
| 站点管理 | 媒体库、导航菜单、友情链接、侧边栏组件、SMTP 邮件、中英文后台 |
| 数据与扩展 | 备份与迁移、在线更新、主题与插件、开放 API、Markdown 输出和 `llms.txt` |

**块编辑器是独立插件。** 系统默认使用 Markdown。需要可视化区块、拖放排版、图集编辑或实时合写时，请单独安装并启用 `editor_blocks`。区块正文由系统核心渲染，停用插件后，已发布的文章仍可正常阅读。

## 部署环境

| 项目 | 要求 |
| :--- | :--- |
| Web 服务 | Nginx 或 Apache |
| PHP | 8.1 及以上，`fileinfo` 可选 |
| 必需扩展 | `pdo`、`pdo_mysql`、`gd`、`zip`、`mbstring`、`intl`、`curl`、`openssl`、`json` |
| MySQL | 5.7.6 及以上，推荐 8.0 或 8.4 |
| 上传限制 | 建议 `post_max_size` 至少 16M，`upload_max_filesize` 至少 12M |

<details markdown="1">
<summary><strong>Nginx 伪静态配置（宝塔面板，域名根路径部署）</strong></summary>

在宝塔面板打开「站点设置 → 伪静态」，粘贴以下配置并保存。若已有 `location /` 或 `location /public/uploads/`，先合并对应规则，避免重复定义。子目录部署需调整路径。

```nginx
if ($uri ~* "^/(?:config\.php|composer\.(?:json|lock))(?:[./~]|$)|^/(?:app|vendor|migrations|tests|docs|docker|runtime|backups|storage|scripts|tools|dist|developer)(?:/|$)") { return 403; }
if ($uri ~ "^(?!/\.well-known/acme-challenge/[A-Za-z0-9_-]+$).*/\.") { return 403; }
if ($uri ~* "^/(?!index\.php(?:/|$)|install\.php$|cron\.php$).*\.(?:php[0-9]?|phtml|phar)(?:/|$)") { return 403; }
rewrite ^/uploads/(.*)$ /public/uploads/$1 last;
location ^~ /public/uploads/ {
    try_files $uri =404;
    add_header X-Content-Type-Options nosniff always;
    add_header Content-Security-Policy "sandbox; default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'" always;
}
location / {
    try_files $uri $uri/ /index.php?$query_string;
}
```

无需另外填写 PHP-FPM socket 或重复添加 PHP handler。证书验证沿用面板原有配置。保存后请分别打开首页、文章页和后台检查。

</details>

## 文档导航

- **安装与使用**：[安装说明](https://docs.pafish.cn/docs/install) · [宝塔面板](https://docs.pafish.cn/docs/install-bt) · [配置说明](https://docs.pafish.cn/docs/config) · [常见问题](https://docs.pafish.cn/docs/faq)
- **维护与迁移**：[媒体管理](https://docs.pafish.cn/docs/media) · [备份搬迁](https://docs.pafish.cn/docs/backup-migration) · [更新维护](https://docs.pafish.cn/docs/maintenance)
- **主题与插件**：[开发准备](https://docs.pafish.cn/docs/development) · [主题开发](https://docs.pafish.cn/docs/theme) · [插件开发](https://docs.pafish.cn/docs/plugin) · [扩展打包](https://docs.pafish.cn/docs/extension-packaging)
- **接口参考**：[开放 API](https://docs.pafish.cn/docs/api) · [App 接口](https://docs.pafish.cn/docs/app-api) · [事件钩子](https://docs.pafish.cn/docs/extension-hooks) · [数据存储](https://docs.pafish.cn/docs/extension-data)

## 赞助 / Sponsor

<p align="center">
  <a href="https://www.apophiscode.com/r/pafish-php"><img src="https://www.apophiscode.com/brand/apophiscode-logo.png" alt="ApophisCode" height="48"></a>
</p>

本项目的 AI 能力由 [ApophisCode](https://www.apophiscode.com/r/pafish-php) 种子计划赞助。ApophisCode 提供稳定的主流大模型 API 接入。

This project is sponsored by the [ApophisCode](https://www.apophiscode.com/r/pafish-php) Seed Program.

## 许可证

Pafish 采用 [MIT 许可证](LICENSE) 发布。
