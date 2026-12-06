<?php
// Router for PHP's built-in server: php -S localhost:8000 router.php
// Blocks access to internal folders and maps clean URLs to the PHP files, like .htaccess does on Apache.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (preg_match('~^/(data|lib|tools|installer)(/|$)|^/(config|config\.local|router)(\.php)?$|^/VERSION$|(^|/)\.|\.(sqlite3?|db|md|log|bak|old|orig|swp|dist|ini|sql)$|(^|/)(composer\.(json|lock)|package(-lock)?\.json)$~i', $path)) {
    http_response_code(403);
    exit('Forbidden');
}

$query = isset($_SERVER['QUERY_STRING']) && $_SERVER['QUERY_STRING'] !== '' ? '?' . $_SERVER['QUERY_STRING'] : '';

// Old .php links and printed QR labels: redirect GET requests to the clean URL
if (in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true) && preg_match('~^(.*?/)(?:index|([^/]+))\.php$~', $path, $m)) {
    header('Location: ' . $m[1] . ($m[2] ?? '') . $query, true, 301);
    exit;
}

$file = __DIR__ . $path;
// /admin → /admin/, so relative links resolve
if ($path !== '/' && is_dir($file) && !str_ends_with($path, '/')) {
    header('Location: ' . $path . '/' . $query, true, 301);
    exit;
}

// /items → items.php, /item/5 → item.php: the rest of the path holds the arguments (read by lib/bootstrap.php)
if (!is_file($file) && preg_match('~^(/(?:admin/)?[a-z_]+)(?:/.*)?$~', $path, $m) && is_file(__DIR__ . $m[1] . '.php')) {
    $script = __DIR__ . $m[1] . '.php';
    $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = $m[1] . '.php';
    $_SERVER['SCRIPT_FILENAME'] = $script;
    chdir(dirname($script));
    require $script;
    return true;
}
// Unknown paths: 404 (the built-in server would otherwise fall back to index.php)
if (!file_exists($file)) {
    http_response_code(404);
    exit('Not found');
}
return false;
