<?php
/**
 * PolStock one-file installer — for web space without shell access (shared hosting).
 *
 *  1. Upload only this file into the (empty) folder that should hold PolStock, e.g. public_html/stock/.
 *  2. Open it in the browser: https://example.com/stock/polstock-install.php
 *  3. It checks PHP, downloads the newest release from GitHub, unpacks it into this folder,
 *     writes config.local.php with a one-time setup link, and deletes itself.
 *  4. Open the setup link and create the administrator.
 *
 * Later updates: Admin → Update (or php tools/update.php).
 */
declare(strict_types=1);

const POLSTOCK_REPO = 'ploplu/pstock';
/** Not unpacked (the updater leaves them out too) */
const SKIP_PREFIX = ['.github/', '.idea/', 'installer/'];

error_reporting(E_ALL);
ini_set('display_errors', '0');
@set_time_limit(300);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'");
session_start();

$dir = rtrim(str_replace('\\', '/', __DIR__), '/');

/** @return list<array{0:string,1:bool,2:string}> label, ok, hint */
function checks(string $dir): array
{
    return [
        ['PHP ' . PHP_VERSION, PHP_VERSION_ID >= 80100, 'PolStock needs PHP 8.1 or newer — choose it in the hosting panel.'],
        ['PHP extension pdo_sqlite', extension_loaded('pdo_sqlite'), 'enable "pdo_sqlite" in the hosting panel.'],
        ['PHP extensions zip, mbstring', class_exists(ZipArchive::class) && extension_loaded('mbstring'), 'enable them in the hosting panel.'],
        ['PHP extension gd (thumbnails; optional)', extension_loaded('gd'), 'photos work without it, but without thumbnails.'],
        ['HTTPS downloads', function_exists('curl_init') || (extension_loaded('openssl') && ini_get('allow_url_fopen')),
            'enable "curl" (or "openssl" with allow_url_fopen).'],
        ['This folder is writable', is_writable($dir), 'give PHP write access to ' . $dir],
        ['Folder is not a PolStock installation yet', !is_file($dir . '/lib/bootstrap.php'),
            'PolStock is already here — open the folder without /' . basename(__FILE__) . ' and delete this file.'],
    ];
}

/** GitHub API GET (public repository); follows redirects to the download host. @return array{0:int,1:string} */
function github(string $path, string $accept = 'application/vnd.github+json'): array
{
    $url = 'https://api.github.com/repos/' . POLSTOCK_REPO . $path;
    $headers = ['Accept: ' . $accept, 'User-Agent: polstock-installer', 'X-GitHub-Api-Version: 2022-11-28'];
    for ($hop = 0; $hop < 6; $hop++) {
        $location = '';
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_HTTPHEADER => $headers,
                CURLOPT_CONNECTTIMEOUT => 20, CURLOPT_TIMEOUT => 240,
                CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$location): int {
                    if (stripos($line, 'Location:') === 0) {
                        $location = trim(substr($line, 9));
                    }
                    return strlen($line);
                },
            ]);
            $body = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            if ($body === false) {
                return [0, $err];
            }
        } else {
            $ctx = stream_context_create(['http' => ['header' => implode("\r\n", $headers), 'ignore_errors' => true,
                'timeout' => 240, 'follow_location' => 0]]);
            $body = @file_get_contents($url, false, $ctx);
            if ($body === false) {
                return [0, (string)(error_get_last()['message'] ?? 'request failed')];
            }
            $status = 0;
            foreach ($http_response_header ?? [] as $h) {
                if (preg_match('~^HTTP/\S+\s+(\d{3})~', $h, $m)) {
                    $status = (int)$m[1];
                } elseif (stripos($h, 'Location:') === 0) {
                    $location = trim(substr($h, 9));
                }
            }
        }
        if ($status >= 300 && $status < 400 && str_starts_with($location, 'https://')) {
            $url = $location;
            continue;
        }
        return [$status, (string)$body];
    }
    return [0, 'too many redirects'];
}

function github_json(string $path): array
{
    [$status, $body] = github($path);
    if ($status === 403 || $status === 429) {
        throw new RuntimeException('GitHub limits requests from this server right now (rate limit) — try again in an hour.');
    }
    $data = json_decode($body, true);
    if ($status !== 200 || !is_array($data)) {
        throw new RuntimeException($status === 0 ? "Cannot reach GitHub: $body" : "GitHub error $status for $path");
    }
    return $data;
}

/** Write a file, creating its folder. */
function put(string $path, string $content): void
{
    if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0775, true) && !is_dir(dirname($path))) {
        throw new RuntimeException('Cannot create ' . dirname($path));
    }
    if (file_put_contents($path, $content) === false) {
        throw new RuntimeException("Cannot write $path");
    }
}

/** @return array{version:string,ref:string,token:string} */
function install(string $dir): array
{
    // newest published release; without one, the main branch
    [$status, $body] = github('/releases/latest');
    $release = json_decode($body, true);
    $ref = $status === 200 && is_array($release) && !empty($release['tag_name']) ? (string)$release['tag_name'] : 'main';
    $commit = github_json('/commits/' . rawurlencode($ref));
    $sha = (string)($commit['sha'] ?? '');
    if (!preg_match('/^[0-9a-f]{40}(?:[0-9a-f]{24})?$/', $sha)) {
        throw new RuntimeException("GitHub returned no commit for $ref.");
    }
    [$status, $zipBytes] = github('/zipball/' . $sha);
    if ($status !== 200 || !str_starts_with($zipBytes, 'PK')) {
        throw new RuntimeException("Download of $ref failed ($status).");
    }

    $tmp = $dir . '/polstock-download-' . bin2hex(random_bytes(4)) . '.zip';
    put($tmp, $zipBytes);
    unset($zipBytes);
    $zip = new ZipArchive();
    $hashes = [];
    try {
        if ($zip->open($tmp) !== true) {
            throw new RuntimeException('The download cannot be opened.');
        }
        $prefix = null;
        $files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string)$zip->getNameIndex($i);
            $slash = strpos($name, '/');
            $prefix ??= $slash === false ? '' : substr($name, 0, $slash + 1);
            if ($prefix === '' || !str_starts_with($name, $prefix)) {
                throw new RuntimeException('Unexpected archive layout.');
            }
            $rel = substr($name, strlen($prefix));
            if ($rel === '' || str_ends_with($rel, '/')) {
                continue;
            }
            if (preg_match('~(^|/)\.\.?(/|$)|^/|\\\\|:~', $rel)) {
                throw new RuntimeException("Unsafe path in the archive: $rel");
            }
            foreach (SKIP_PREFIX as $p) {
                if (str_starts_with($rel, $p)) {
                    continue 2;
                }
            }
            $files[$rel] = $i;
        }
        if (!isset($files['lib/bootstrap.php'], $files['VERSION'])) {
            throw new RuntimeException('The download is not a PolStock version.');
        }
        foreach ($files as $rel => $i) {
            $content = (string)$zip->getFromIndex($i);
            $hashes[$rel] = sha1($content);
            $target = $dir . '/' . $rel;
            // keep what the host put into an existing .htaccess (e.g. the PHP version handler)
            if ($rel === '.htaccess' && is_file($target)) {
                $content .= "\n# --- kept from the previous .htaccess ---\n" . file_get_contents($target);
            }
            put($target, $content);
        }
        $zip->close();
    } finally {
        @unlink($tmp);
    }

    // installation settings with a one-time setup link for the first administrator
    $token = bin2hex(random_bytes(16));
    if (!is_file($dir . '/config.local.php')) {
        put($dir . '/config.local.php', "<?php\n// Settings of this installation (not replaced by updates). See config.php for all keys.\nreturn [\n"
            . "    // Data folder (database, photos, backups). Default: data/ in this folder. Better: a folder outside the web root.\n"
            . "    // 'data_dir' => '/home/me/polstock-data',\n"
            . "    // One-time link for creating the first administrator: <site>/login/setup/<this token>. Empty it after the setup.\n"
            . "    'setup_token' => '$token',\n];\n");
    } else {
        $token = '';
    }
    // what the updater needs to know: installed commit and file list
    put($dir . '/data/update/state.json', json_encode(['repo' => POLSTOCK_REPO, 'ref' => $ref, 'sha' => $sha,
        'version' => trim((string)file_get_contents($dir . '/VERSION')), 'date' => (string)($commit['commit']['committer']['date'] ?? ''),
        'installed_at' => date('Y-m-d H:i:s'), 'files' => $hashes], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    return ['version' => trim((string)file_get_contents($dir . '/VERSION')), 'ref' => $ref, 'token' => $token];
}

$error = null;
$done = null;
$_SESSION['polstock_installer'] ??= bin2hex(random_bytes(16));
$checks = checks($dir);
$ok = true;
foreach ($checks as $i => [$label, $good]) {
    if (!$good && $i !== 3) {           // gd is optional
        $ok = false;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['polstock_installer'], (string)($_POST['csrf'] ?? ''))) {
        $error = 'The form expired — please try again.';
    } elseif (!$ok) {
        $error = 'Fix the requirements first.';
    } else {
        try {
            $done = install($dir);
            @unlink(__FILE__);
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    }
}
$h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Install PolStock</title>
<style>
    body { font: 15px/1.6 "Segoe UI", system-ui, -apple-system, Roboto, sans-serif; background: #f4f5f7; color: #1b1f24; margin: 0; }
    main { max-width: 640px; margin: 48px auto; padding: 0 16px; }
    .card { background: #fff; border: 1px solid #e3e6ea; border-radius: 10px; padding: 18px 22px; margin: 18px 0; }
    h1 { margin: 0 0 4px; font-size: 1.6rem; }
    .muted { color: #5f6b78; }
    ul { list-style: none; padding: 0; margin: 0; }
    li { padding: 3px 0; }
    .ok::before { content: "✓ "; color: #1a7f45; font-weight: 700; }
    .fail { color: #b42318; }
    .fail::before { content: "✗ "; font-weight: 700; }
    .opt { color: #8a5a00; }
    .opt::before { content: "! "; font-weight: 700; }
    button, .btn { display: inline-block; margin-top: 14px; background: #2563eb; color: #fff; border: 0; border-radius: 6px; padding: 10px 20px; font: inherit; font-weight: 600; cursor: pointer; text-decoration: none; }
    button[disabled] { opacity: .5; cursor: not-allowed; }
    .error { background: #fdecec; color: #8f1a22; border-radius: 8px; padding: 10px 14px; }
    .done { background: #e7f6ed; color: #116329; border-radius: 8px; padding: 10px 14px; }
    small { color: #5f6b78; }
    code { background: #eef1f5; padding: 1px 5px; border-radius: 4px; word-break: break-all; }
</style>
</head>
<body>
<main>
    <h1>📦 Install PolStock</h1>
    <p class="muted">Downloads the newest release of <code><?= $h(POLSTOCK_REPO) ?></code> into <code><?= $h($dir) ?></code>.</p>

<?php if ($done !== null): ?>
    <div class="done">PolStock <?= $h($done['version']) ?> (<?= $h($done['ref']) ?>) was installed, and this installer has deleted itself.</div>
    <div class="card">
        <?php if ($done['token'] !== ''): ?>
            <p><strong>Next: create the administrator.</strong> This one-time link is also in <code>config.local.php</code>
                (<code>setup_token</code>) — remove it there once the administrator exists.</p>
            <a class="btn" href="login/setup/<?= $h($done['token']) ?>">Create the administrator</a>
        <?php else: ?>
            <p>The existing <code>config.local.php</code> was kept.</p>
            <a class="btn" href="./">Open PolStock</a>
        <?php endif; ?>
        <p><small>The database, photos and backups go into <code>data/</code> (web access is blocked by <code>.htaccess</code>).
            Better: set <code>data_dir</code> in <code>config.local.php</code> to a folder outside the web root.
            Apache needs <code>mod_rewrite</code> and <code>AllowOverride All</code>; if the link shows "Not found", the web server ignores <code>.htaccess</code>.</small></p>
    </div>
<?php else: ?>
    <?php if ($error !== null): ?><div class="error"><?= $h($error) ?></div><?php endif; ?>
    <div class="card">
        <strong>Requirements</strong>
        <ul>
            <?php foreach ($checks as $i => [$label, $good, $hint]): ?>
                <li class="<?= $good ? 'ok' : ($i === 3 ? 'opt' : 'fail') ?>"><?= $h($label) ?><?php if (!$good): ?> — <?= $h($hint) ?><?php endif; ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
    <form method="post" class="card">
        <input type="hidden" name="csrf" value="<?= $h($_SESSION['polstock_installer']) ?>">
        <button type="submit" <?= $ok ? '' : 'disabled' ?>>Download and install</button>
        <p><small>This takes up to a minute. Afterwards this file deletes itself.</small></p>
    </form>
<?php endif; ?>
</main>
</body>
</html>
