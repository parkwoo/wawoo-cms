#!/usr/bin/env php
<?php
/**
 * Static exporter: render every public content route to `dist/` so the site can
 * be served from object storage (Cloudflare R2) behind a rewrite Worker.
 *
 * Strategy: start the site's own `php -S ... router.php` server internally,
 * GET each route over HTTP (so status codes and the real render pipeline are
 * exercised exactly as in production), then write the body to a directory-index
 * layout and copy theme/bundle media.
 *
 * Usage:
 *   php bin/build-static.php [--base-url https://example.com/] [--out dist]
 *                            [--host 127.0.0.1] [--port 8099] [--quiet]
 *
 * NOTE: R2 has no SPA fallback; serve the output through deploy/cloudflare-worker.js
 * (clean URL -> /index.html, 404 -> /404.html). See docs/DEPLOY-R2.md.
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '1');

$root = dirname(__DIR__);

require $root . '/includes/core/Bootstrap.php';
\Wawoo\Core\Bootstrap::init($root);

use Wawoo\Core\Pages;
use Wawoo\Core\Posts;
use Wawoo\Core\Theme;

// ---- args ----------------------------------------------------------------
$opts = getopt('', ['base-url:', 'out:', 'host:', 'port:', 'quiet']);
$baseUrl = (string)($opts['base-url'] ?? '');
$outDir  = (string)($opts['out'] ?? ($root . '/dist'));
$host    = (string)($opts['host'] ?? '127.0.0.1');
$port    = (int)($opts['port'] ?? 8099);
$quiet   = array_key_exists('quiet', $opts);

if (defined('BASE_URL') && $baseUrl === '') {
    $baseUrl = (string)BASE_URL;
}
$baseUrl = rtrim($baseUrl, '/') . '/';

$say = static function (string $msg) use ($quiet): void {
    if (!$quiet) {
        fwrite(STDOUT, $msg . "\n");
    }
};

// ---- route table ---------------------------------------------------------
// [ HTTP path, output path relative to dist ]
$routes = [];

$posts   = Posts::all(false);
$pages   = Pages::all();
$perPage = max(1, (int)(defined('POSTS_PER_PAGE') ? POSTS_PER_PAGE : 10));

// home + pagination
$homePages = max(1, (int)ceil(count($posts) / $perPage));
for ($p = 1; $p <= $homePages; $p++) {
    $routes[] = [$p === 1 ? '/' : '/page/' . $p, $p === 1 ? 'index.html' : 'page/' . $p . '/index.html'];
}

// posts, pages, categories, tags (default language)
foreach ($posts as $post) {
    $slug = (string)($post['slug'] ?? '');
    if ($slug !== '') {
        $routes[] = ['/post/' . $slug, 'post/' . $slug . '/index.html'];
    }
}
foreach ($pages as $page) {
    $slug = (string)($page['slug'] ?? '');
    if ($slug !== '') {
        $routes[] = ['/' . $slug, $slug . '/index.html'];
    }
}
foreach (Posts::categories() as $cat) {
    $enc = rawurlencode((string)$cat);
    if ($enc !== '') {
        $routes[] = ['/cat/' . $enc, 'cat/' . $enc . '/index.html'];
    }
}
foreach (Posts::tags() as $tag) {
    $enc = rawurlencode((string)$tag);
    if ($enc !== '') {
        $routes[] = ['/tag/' . $enc, 'tag/' . $enc . '/index.html'];
    }
}

// translations: emit <lang>/... only when the translated markdown exists
$langs = \Wawoo\Core\Langs::supported();
foreach ($langs as $lang) {
    foreach ($posts as $post) {
        $slug = (string)($post['slug'] ?? '');
        if ($slug !== '' && is_file(POSTS_DIR . $slug . '/index.' . $lang . '.md')) {
            $routes[] = ['/' . $lang . '/post/' . $slug, $lang . '/post/' . $slug . '/index.html'];
        }
    }
    foreach ($pages as $page) {
        $slug = (string)($page['slug'] ?? '');
        if ($slug !== '' && is_file(PAGES_DIR . $slug . '/index.' . $lang . '.md')) {
            $routes[] = ['/' . $lang . '/' . $slug, $lang . '/' . $slug . '/index.html'];
        }
    }
}

// static plugin pages (claimed by plugins only when enabled; kept on 200)
$pluginPages = [
    ['/sitemap.xml', 'sitemap.xml'],
    ['/robots.txt',  'robots.txt'],
    ['/rss',         'rss.xml'],
];

// custom 404 document
$routes[] = ['/404', '404.html'];

// ---- internal server -----------------------------------------------------
$prepend = $root . '/bin/router-build.php';
$logFile = tempnam(sys_get_temp_dir(), 'wawoo-php-s');
$cmd = [
    PHP_BINARY,
    '-d', 'display_errors=0',
    '-d', 'log_errors=0',
    '-S', $host . ':' . $port,
    '-t', $root,
    $prepend,
];
$env = getenv();
if (!is_array($env)) {
    $env = [];
}
$env['WAWOO_BUILD_BASE_URL'] = $baseUrl;

$say("starting internal server: {$host}:{$port}  base-url={$baseUrl}");
$proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $logFile, 'w'], 2 => ['file', $logFile, 'w']], $pipes, $root, $env);
if (!is_resource($proc)) {
    fwrite(STDERR, "failed to start php -S\n");
    exit(1);
}
$pipes[0] && fclose($pipes[0]);

$origin = 'http://' . $host . ':' . $port;
$ready = false;
for ($i = 0; $i < 60; $i++) {
    usleep(100000);
    $ctx = stream_context_create(['http' => ['timeout' => 1, 'ignore_errors' => true]]);
    $probe = @file_get_contents($origin . '/', false, $ctx);
    if ($probe !== false) {
        $ready = true;
        break;
    }
}
if (!$ready) {
    fwrite(STDERR, "internal server did not become ready\n");
    proc_terminate($proc);
    proc_close($proc);
    exit(1);
}

$httpGet = static function (string $path) use ($origin): array {
    $ctx = stream_context_create(['http' => [
        'method'        => 'GET',
        'timeout'       => 15,
        'ignore_errors' => true,
        'header'        => "User-Agent: wawoo-build\r\n",
    ]]);
    $body = @file_get_contents($origin . $path, false, $ctx);
    $status = 0;
    if (isset($http_response_header) && is_array($http_response_header)) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $http_response_header[0] ?? '', $m)) {
            $status = (int)$m[1];
        }
    }
    return [$status, $body === false ? '' : $body];
};

// ---- render routes -------------------------------------------------------
$written = 0;
$skipped = [];
$merged = array_merge($routes, $pluginPages);
foreach ($merged as [$path, $rel]) {
    [$status, $body] = $httpGet($path);
    $isBuild404 = ($rel === '404.html');
    if (!$isBuild404 && $status !== 200) {
        $skipped[] = sprintf('%s -> %d', $path, $status);
        continue;
    }
    if ($body === '') {
        $skipped[] = sprintf('%s -> empty', $path);
        continue;
    }
    $dest = $outDir . '/' . $rel;
    if (!is_dir(dirname($dest))) {
        mkdir(dirname($dest), 0755, true);
    }
    file_put_contents($dest, $body);
    $written++;
}

// ---- search index (static, client-side) ----------------------------------
$index = [];
foreach ($posts as $post) {
    $index[] = [
        'type'     => 'post',
        'slug'     => $post['slug'] ?? '',
        'title'    => $post['title'] ?? '',
        'date'     => $post['date'] ?? '',
        'category' => $post['category'] ?? '',
        'tags'     => $post['tags'] ?? [],
        'excerpt'  => $post['excerpt'] ?? '',
        'url'      => 'post/' . ($post['slug'] ?? '') . '/',
    ];
}
foreach ($pages as $page) {
    $index[] = [
        'type'  => 'page',
        'slug'  => $page['slug'] ?? '',
        'title' => $page['title'] ?? '',
        'url'   => ($page['slug'] ?? '') . '/',
    ];
}
if (!is_dir($outDir)) {
    mkdir($outDir, 0755, true);
}
file_put_contents($outDir . '/search-index.json', json_encode($index, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
$written++;

// ---- copy assets ---------------------------------------------------------
$copyTree = static function (string $srcDir, string $destDir, array $skipExt) use (&$written): void {
    if (!is_dir($srcDir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($srcDir, FilesystemIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS)
    );
    foreach ($it as $file) {
        if (!$file->isFile()) {
            continue;
        }
        $ext = strtolower($file->getExtension());
        if (in_array($ext, $skipExt, true)) {
            continue;
        }
        $rel = substr($file->getPathname(), strlen(rtrim($srcDir, '/')) + 1);
        $dest = rtrim($destDir, '/') . '/' . $rel;
        if (!is_dir(dirname($dest))) {
            mkdir(dirname($dest), 0755, true);
        }
        copy($file->getPathname(), $dest);
        $written++;
    }
};

$theme = Theme::name() ?: 'default';
$copyTree($root . '/themes/' . $theme . '/assets', $outDir . '/themes/' . $theme . '/assets', ['php', 'md', 'markdown', 'json']);
$copyTree($root . '/posts', $outDir . '/posts', ['php', 'md', 'markdown', 'json']);
$copyTree($root . '/pages', $outDir . '/pages', ['php', 'md', 'markdown', 'json']);
$copyTree($root . '/uploads', $outDir . '/uploads', ['php', 'md', 'markdown', 'json']);
if (is_file($root . '/favicon.ico')) {
    copy($root . '/favicon.ico', $outDir . '/favicon.ico');
    $written++;
}

// ---- stop server ---------------------------------------------------------
proc_terminate($proc);
proc_close($proc);
@unlink($logFile);

// ---- summary -------------------------------------------------------------
$say(sprintf('routes rendered: %d  files written: %d  skipped: %d', count($merged), $written, count($skipped)));
foreach ($skipped as $s) {
    $say('  skipped ' . $s);
}
$say('output: ' . $outDir);
exit(0);
