<?php
/**
 * Router wrapper for the static builder's internal `php -S` server.
 *
 * Used as the router script (`php -S host:port bin/router-build.php`) so it runs
 * BEFORE router.php loads config.local.php, letting `bin/build-static.php` pin
 * the canonical origin (BASE_URL) of the generated HTML without editing any
 * tracked file. (auto_prepend_file is ignored by the CLI server SAPI.)
 *
 * No effect when WAWOO_BUILD_BASE_URL is unset.
 */

declare(strict_types=1);

// Silence the "constant already defined" warning config.local.php emits when we
// pin BASE_URL first; it is expected and harmless.
error_reporting(E_ALL & ~E_WARNING & ~E_NOTICE & ~E_DEPRECATED);

$base = getenv('WAWOO_BUILD_BASE_URL');
if (is_string($base) && $base !== '' && !defined('BASE_URL')) {
    define('BASE_URL', rtrim($base, '/') . '/');
}

require dirname(__DIR__) . '/router.php';
