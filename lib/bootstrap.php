<?php
declare(strict_types=1);

define('APP_DIR', dirname(__DIR__));
// Absolute URL path of the app root (e.g. / or /PolStock/): links stay valid under path-style URLs like /item/5
(function () {
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    if (realpath(dirname($_SERVER['SCRIPT_FILENAME'])) === realpath(APP_DIR . '/admin')) {
        $dir = rtrim(str_replace('\\', '/', dirname($dir)), '/');
    }
    define('ROOT', $dir . '/');
})();

// Path arguments, see url(): /item/5 → id=5, /admin/users/edit/3 → edit=3. A query string still applies on top.
(function () {
    $path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    $page = preg_replace('~(/index)?\.php$~', '', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $args = [];
    if ($page !== '' && str_starts_with($path, $page . '/') && !str_ends_with($path, '.php')) {
        $parts = array_map('rawurldecode', explode('/', trim(substr($path, strlen($page)), '/')));
        if (count($parts) % 2 === 1 && $parts[0] !== '') { // odd count: the id leads (/image/12/t/1)
            $args['id'] = array_shift($parts);
        }
        for ($i = 0; $i + 1 < count($parts); $i += 2) {
            $args[$parts[$i]] = $parts[$i + 1];
        }
    }
    define('PATH_ARGS', $args);
    $_GET += $args;
    $_REQUEST += $args;
})();

require __DIR__ . '/config.php';
$GLOBALS['config'] = load_config(APP_DIR);

// While an update replaces the program files (lib/updater.php): a short "updating" page instead of half-old, half-new code
if (is_file(APP_DIR . '/.maintenance') && (int)@filemtime(APP_DIR . '/.maintenance') > time() - 900) {
    http_response_code(503);
    header('Retry-After: 30');
    header('Content-Type: text/html; charset=utf-8');
    exit('<!doctype html><meta charset="utf-8"><meta http-equiv="refresh" content="15"><title>Updating</title>'
        . '<p style="font:16px system-ui,sans-serif;margin:3rem auto;max-width:30rem">PolStock is being updated. This page reloads in a few seconds.</p>');
}

require __DIR__ . '/db.php';
require __DIR__ . '/helpers.php';

// HTTPS only (config force_https), before any cookie is sent
send_security_headers();
enforce_https();

// Own session folder with a long lifetime, so phones stay logged in when scanning labels
$sessionDir = data_dir() . '/sessions';
if (!is_dir($sessionDir)) {
    mkdir($sessionDir, 0775, true);
}
$sessionLifetime = 60 * 60 * 24 * 30;
ini_set('session.save_path', $sessionDir);
ini_set('session.gc_maxlifetime', (string)$sessionLifetime);
ini_set('session.use_strict_mode', '1'); // never accept a session id the server did not create
ini_set('session.use_only_cookies', '1');
// __Host- cookies are only accepted by browsers over HTTPS, host-only and with path=/
session_name(is_https() ? '__Host-polstock' : 'polstock');
session_set_cookie_params([
    'lifetime' => $sessionLifetime,
    'path'     => '/',
    'httponly' => true,
    'samesite' => 'Lax',
    'secure'   => is_https(),
]);
session_start(); // its default "nocache" limiter also sends Cache-Control: no-store for the pages

require __DIR__ . '/auth.php';
require_once __DIR__ . '/i18n.php';
require __DIR__ . '/audit.php';
require __DIR__ . '/items.php';
require __DIR__ . '/journal.php'; // item journal, retired items
require_once __DIR__ . '/people.php';  // favourites, person in charge
require __DIR__ . '/filters.php';        // saved item filters
require __DIR__ . '/themes.php';
require __DIR__ . '/layout.php';
require __DIR__ . '/date_alerts.php'; // also loads maintenance.php (tasks, loans)
require __DIR__ . '/trash.php';
require __DIR__ . '/digest.php';
require __DIR__ . '/plans.php';

// Every POST request must carry a valid CSRF token
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
}

// Everything requires a login, except pages that define PUBLIC_PAGE (the login page)
if (!defined('PUBLIC_PAGE')) {
    require_login();
    // Date validity check with alert mails, once a day, after the page is done (tools/check_dates.php does the same from a scheduled task)
    register_shutdown_function(function () {
        ignore_user_abort(true);
        date_alerts_run_daily();
        trash_purge_daily(); // recycle bin entries older than 30 days
        digest_run_weekly(); // weekly change summaries (Mondays)
    });
}

// Switching the active collection (header selector): remember it, then reload the page without the parameter
if (isset($_GET['use_collection']) && $_SERVER['REQUEST_METHOD'] === 'GET') {
    set_active_collection((int)$_GET['use_collection'] ?: null);
    $rest = $_GET;
    unset($rest['use_collection'], $rest['page']);
    redirect(strtok($_SERVER['REQUEST_URI'], '?') . ($rest ? '?' . http_build_query($rest) : ''));
}

