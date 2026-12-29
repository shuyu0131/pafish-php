<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// This worker intentionally never loads vendor/autoload.php.
if (($argv[1] ?? '') === '--worker') {
    $_POST = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $_GET = ['step' => 'install'];
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['HTTP_HOST'] = 'installer.test';
    register_shutdown_function(static function (): void {
        echo "\nINSTALLER_AUTOLOADERS=" . count(spl_autoload_functions()) . "\n";
        $cookie = session_get_cookie_params();
        echo "INSTALLER_COOKIE=" . json_encode([
            'httponly' => $cookie['httponly'] ?? false,
            'samesite' => $cookie['samesite'] ?? '',
            'secure' => $cookie['secure'] ?? false,
        ], JSON_THROW_ON_ERROR) . "\n";
    });
    require $argv[2] . '/install.php';
    exit;
}

$root = dirname(__DIR__);
$source = ($argv[1] ?? '') === '--source' ? ($argv[2] ?? '') : $root;
if (!is_file($source . '/install.php')) throw new RuntimeException('Installer source directory not found');
$configFile = is_file($root . '/runtime/config.php') ? $root . '/runtime/config.php' : $root . '/config.php';
$config = require $configFile;
$db = $config['db'];
if (getenv('PAFISH_INSTALL_TEST_HOST') !== false) $db['host'] = getenv('PAFISH_INSTALL_TEST_HOST');
if (getenv('PAFISH_INSTALL_TEST_PORT') !== false) $db['port'] = (int) getenv('PAFISH_INSTALL_TEST_PORT');
if (getenv('PAFISH_INSTALL_TEST_USER') !== false) $db['username'] = getenv('PAFISH_INSTALL_TEST_USER');
if (getenv('PAFISH_INSTALL_TEST_PASSWORD') !== false) $db['password'] = getenv('PAFISH_INSTALL_TEST_PASSWORD');
$database = 'qa_install_' . bin2hex(random_bytes(6));
if (preg_match('/^qa_install_[a-f0-9]{12}$/D', $database) !== 1) {
    throw new RuntimeException('Invalid fixture database name');
}
$temp = sys_get_temp_dir() . '/' . $database;
$pdo = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $db['host'], $db['port'] ?? 3306),
    $db['username'], $db['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$passed = 0;
$failed = 0;
$created = false;
ob_start();
$check = static function (string $name, bool $ok) use (&$passed, &$failed): void {
    $ok ? $passed++ : $failed++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . PHP_EOL;
};

try {
    // Fail before starting the installer if the test account cannot create an isolated database.
    $pdo->exec('CREATE DATABASE `' . $database . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $created = true;
    mkdir($temp, 0700);
    foreach (['app/install', 'app/Core', 'app/Services', 'migrations', 'runtime'] as $dir) mkdir($temp . '/' . $dir, 0700, true);
    foreach (['install.php', 'app/install/schema.sql', 'app/Core/SqlScript.php', 'app/Services/Migrator.php'] as $file) {
        copy($source . '/' . $file, $temp . '/' . $file);
    }
    $migrationFiles = array_merge(glob($source . '/migrations/*.sql') ?: [], glob($source . '/migrations/*.php') ?: []);
    foreach ($migrationFiles as $file) copy($file, $temp . '/migrations/' . basename($file));
    $password = bin2hex(random_bytes(12));
    $prettyEnabled = !in_array('--pretty-off', $argv, true);
    $post = [
        'db_host' => $db['host'], 'db_port' => $db['port'] ?? 3306,
        'db_name' => $database, 'db_user' => $db['username'], 'db_pass' => $db['password'],
        'site_name' => 'Installer fixture', 'site_url' => 'https://installer.test',
        'admin_username' => 'fixture_admin', 'admin_email' => 'fixture@example.test',
        'admin_password' => $password, 'admin_password2' => $password, 'pretty_urls' => $prettyEnabled ? '1' : '0',
    ];
    $process = proc_open([PHP_BINARY, __FILE__, '--worker', $temp],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $temp);
    if (!is_resource($process)) throw new RuntimeException('Cannot start installer worker');
    fwrite($pipes[0], json_encode($post, JSON_THROW_ON_ERROR));
    fclose($pipes[0]);
    $html = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]); fclose($pipes[2]);
    $exit = proc_close($process);
    $check('Standalone installer completes', $exit === 0 && str_contains($html, 'INSTALLATION COMPLETE'));
    $check('No migration failure warning', !str_contains($html, '增量迁移失败'));
    $check('No PHP runtime errors', $stderr === '');
    $check('Installation runs without Composer or other autoloaders', str_contains($html, 'INSTALLER_AUTOLOADERS=0'));
    $check('Installer session cookie has HttpOnly and SameSite protections',
        preg_match('/INSTALLER_COOKIE=(\{[^\r\n]+\})/', $html, $cookieMatch) === 1
        && ($cookieParams = json_decode($cookieMatch[1], true)) !== null
        && $cookieParams['httponly'] === true && $cookieParams['samesite'] === 'Lax');
    $check('Runtime config is written', is_file($temp . '/runtime/config.php'));
    $installedConfig = require $temp . '/runtime/config.php';
    $check('Requested permalink deployment mode is saved exactly', $installedConfig['pretty_urls'] === $prettyEnabled);
    $pdo->exec('USE `' . $database . '`');
    $recorded = $pdo->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
    $expected = array_map(static fn (string $file): string => pathinfo($file, PATHINFO_FILENAME), $migrationFiles);
    $check('All migration files are applied', array_diff($expected, $recorded) === []);
    $check('Admin account is seeded', (int) $pdo->query("SELECT COUNT(*) FROM users WHERE username='fixture_admin'")->fetchColumn() === 1);
    $admin = $pdo->query("SELECT * FROM users WHERE username='fixture_admin'")->fetch(PDO::FETCH_ASSOC);
    $check('Only the requested administrator exists with the supplied password',
        (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() === 1
        && $admin['role'] === 'ADMIN' && password_verify($password, $admin['password_hash']));
    foreach (['pages', 'nav_items', 'widgets', 'links', 'micro_statuses', 'comments', 'uploads'] as $table) {
        $check('Fresh installation leaves ' . $table . ' empty', (int) $pdo->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn() === 0);
    }
    $settings = $pdo->query('SELECT `key`, `value` FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
    $check('Requested site name is kept without sample branding', $settings['site_name'] === $post['site_name']
        && $settings['site_subtitle'] === '' && $settings['site_description'] === '');
    $check('Default theme and existing runtime policies are initialized', $settings['active_theme'] === 'default'
        && json_decode($settings['active_plugins'], true) === ['sitemap'] && $settings['comments_need_review'] === 'true');
    $welcome = $pdo->query("SELECT p.id,p.slug,p.status,p.author_id,p.created_at,p.published_at,c.slug AS category_slug,t.slug AS tag_slug
        FROM posts p JOIN categories c ON c.id=p.category_id
        JOIN post_tags pt ON pt.post_id=p.id JOIN tags t ON t.id=pt.tag_id")->fetchAll(PDO::FETCH_ASSOC);
    $check('Welcome article uses the installation session clock', count($welcome) === 1
        && $welcome[0]['published_at'] === $welcome[0]['created_at']);
    $check('Exactly one article, category and tag are linked to the administrator', count($welcome) === 1
        && $welcome[0]['slug'] === 'hello-pafish' && $welcome[0]['status'] === 'PUBLISHED'
        && (int) $welcome[0]['author_id'] === (int) $admin['id'] && $welcome[0]['category_slug'] === 'default'
        && $welcome[0]['tag_slug'] === 'getting-started'
        && (int) $pdo->query('SELECT COUNT(*) FROM posts')->fetchColumn() === 1
        && (int) $pdo->query('SELECT COUNT(*) FROM categories')->fetchColumn() === 1
        && (int) $pdo->query('SELECT COUNT(*) FROM tags')->fetchColumn() === 1
        && (int) $pdo->query('SELECT COUNT(*) FROM post_tags')->fetchColumn() === 1);
    $check('Retired email code table is absent', (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='email_codes'")->fetchColumn() === 0);

    // Render the real theme against the freshly installed, isolated database.
    // Only fixture files are copied; the application's active theme/data stay untouched.
    foreach (['themes/default', 'plugins/sitemap'] as $relative) {
        $origin = $source . '/' . $relative;
        if (!is_dir($origin)) continue;
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($origin, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->isLink()) continue;
            $destination = $temp . '/' . $relative . '/' . substr($file->getPathname(), strlen($origin) + 1);
            if (!is_dir(dirname($destination))) mkdir(dirname($destination), 0700, true);
            copy($file->getPathname(), $destination);
        }
    }
    define('PAFISH_ROOT', $temp);
    require $root . '/vendor/autoload.php';
    require $root . '/app/Core/helpers.php';
    \Pafish\Core\Config::load($temp . '/runtime/config.php');
    // Use the normal application connection so its session clock matches the configured timezone.
    date_default_timezone_set(\Pafish\Core\Config::get('timezone'));
    if (\Pafish\Core\Config::get('db')['database'] !== $database) throw new RuntimeException('Unexpected installation database');
    $check('Application connects to the installed database', \Pafish\Core\DB::pdo()->query('SELECT DATABASE()')->fetchColumn() === $database);
    \Pafish\Core\Session::start();
    \Pafish\Core\Url::init('/index.php');
    $check('Fresh default theme boots with minimal content', \Pafish\Services\Theme::boot());
    \Pafish\Services\Plugin::boot();
    $factory = new \Slim\Psr7\Factory\ServerRequestFactory();
    $home = new \Pafish\Http\HomeController();
    $GLOBALS['pafish_tpl_ctx'] = [];
    $response = $home->index($factory->createServerRequest('GET', '/'), new \Slim\Psr7\Response());
    $page = (string) $response->getBody();
    $check('Homepage renders the one welcome article', $response->getStatusCode() === 200
        && str_contains($page, '你好，纸鱼博客') && !str_contains($page, '还没有文章') && str_contains($page, 'Installer fixture'));
    $check('Opening the new site does not add more sample content', (int) $pdo->query('SELECT COUNT(*) FROM posts')->fetchColumn() === 1
        && (int) $pdo->query('SELECT COUNT(*) FROM widgets')->fetchColumn() === 0);

    \Pafish\Core\Session::set('user_id', (int) $admin['id']);
    \Pafish\Core\Session::set('auth_password_hash', $admin['password_hash']);
    (new ReflectionProperty(\Pafish\Core\Auth::class, 'user'))->setValue(null, null);
    $request = $factory->createServerRequest('POST', '/admin/posts/save')
        ->withHeader('X-Requested-With', 'XMLHttpRequest')
        ->withParsedBody(['title' => 'My first article', 'slug' => 'my-first-article',
            'content' => 'Written by the site owner.', 'action' => 'publish', '_csrf' => csrf_token()]);
    $saved = (new \Pafish\Admin\PostsController())->save($request, new \Slim\Psr7\Response(), []);
    $first = $pdo->query("SELECT title, category_id, status FROM posts WHERE slug='my-first-article'")->fetch(PDO::FETCH_ASSOC);
    $check('Owner can publish without assigning the default category or tag', $saved->getStatusCode() === 200
        && is_array($first) && $first['status'] === 'PUBLISHED' && $first['category_id'] === null
        && (int) $pdo->query('SELECT COUNT(*) FROM categories')->fetchColumn() === 1
        && (int) $pdo->query('SELECT COUNT(*) FROM tags')->fetchColumn() === 1);
    $GLOBALS['pafish_tpl_ctx'] = [];
    $response = $home->index($factory->createServerRequest('GET', '/'), new \Slim\Psr7\Response());
    $check('Homepage renders the owner article alongside the welcome article', str_contains((string) $response->getBody(), 'My first article')
        && str_contains((string) $response->getBody(), '你好，纸鱼博客'));

    $configHash = hash_file('sha256', $temp . '/runtime/config.php');
    $process = proc_open([PHP_BINARY, __FILE__, '--worker', $temp],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $temp);
    if (!is_resource($process)) throw new RuntimeException('Cannot start repeat installer worker');
    fwrite($pipes[0], json_encode($post, JSON_THROW_ON_ERROR)); fclose($pipes[0]);
    $repeat = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $repeatErrors = stream_get_contents($pipes[2]); fclose($pipes[2]);
    $repeatExit = proc_close($process);
    $check('Existing installation rejects repeat setup and preserves real content', $repeatExit === 0 && $repeatErrors === ''
        && str_contains($repeat, '系统已安装') && $configHash === hash_file('sha256', $temp . '/runtime/config.php')
        && (int) $pdo->query('SELECT COUNT(*) FROM posts')->fetchColumn() === 2
        && (int) $pdo->query('SELECT COUNT(*) FROM nav_items')->fetchColumn() === 0);
} finally {
    // Only the database and directory with this randomly generated fixture name may be removed.
    if (preg_match('/^qa_install_[a-f0-9]{12}$/D', $database) !== 1) throw new RuntimeException('Invalid fixture name');
    if ($created) $pdo->exec('DROP DATABASE IF EXISTS `' . $database . '`');
    if (is_dir($temp)) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($temp);
    }
    ob_end_flush();
}

echo json_encode(['passed' => $passed, 'failed' => $failed]) . PHP_EOL;
exit($failed > 0 ? 1 : 0);
