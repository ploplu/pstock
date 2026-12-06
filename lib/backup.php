<?php
declare(strict_types=1);

/*
 * Backup & restore (Admin → Backup). A backup is a zip with
 *   manifest.json        what it contains (PolStock marker, date, schema version, counts)
 *   polstock.sqlite      a consistent copy of the database (VACUUM INTO)
 *   uploads/items/<file> all item and location photos
 * Backups live in data/backups (not reachable from the web); files copied there by hand show up as well.
 */

require_once __DIR__ . '/zip.php';

const BACKUP_DB_ENTRY = 'polstock.sqlite';
const BACKUP_PHOTO_PREFIX = 'uploads/items/';
const BACKUP_MAX_DB_BYTES = 400 * 1024 * 1024;

function backup_dir(): string
{
    $dir = data_dir() . '/backups';
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    return $dir;
}

/** Full path of a backup in the backups folder of data_dir(), or null for anything else (no paths, only .zip files). */
function backup_path(string $name): ?string
{
    $name = basename(str_replace('\\', '/', $name));
    if (!preg_match('/^[^.][^\/]*\.zip$/i', $name)) {
        return null;
    }
    $path = backup_dir() . '/' . $name;
    return is_file($path) ? $path : null;
}

/** Current database schema version (PRAGMA user_version after the migrations). */
function backup_schema_version(): int
{
    return (int)db()->query('PRAGMA user_version')->fetchColumn();
}

/** Create a backup of the database and all photos; returns the file name. */
function backup_create(string $reason = ''): string
{
    set_time_limit(0);
    $dir = backup_dir();
    $suffix = $reason !== '' ? '-' . preg_replace('/[^a-z0-9-]+/', '-', strtolower($reason)) : '';
    $name = 'polstock-backup-' . date('Ymd-His') . $suffix . '.zip';
    $partial = $dir . '/.partial-' . bin2hex(random_bytes(6));
    $tmpDb = $dir . '/.db-' . bin2hex(random_bytes(6)) . '.sqlite';

    try {
        // consistent snapshot, also while others are using the app
        db()->exec('VACUUM INTO ' . db()->quote($tmpDb));
        // only the photos themselves: the thumbs/ folder is left out and rebuilt after a restore
        $photos = array_values(array_filter(glob(image_dir() . '/*') ?: [], 'is_file'));
        $manifest = [
            'app'            => 'PolStock',
            'format'         => 1,
            'site_name'      => cfg('app_name'),
            'created_at'     => date('c'),
            'reason'         => $reason,
            'schema_version' => backup_schema_version(),
            'items'          => (int)q('SELECT COUNT(*) FROM items')->fetchColumn(),
            'locations'      => (int)q('SELECT COUNT(*) FROM locations')->fetchColumn(),
            'users'          => (int)q('SELECT COUNT(*) FROM users')->fetchColumn(),
            'photos'         => count($photos),
        ];
        $zip = new ZipWriter($partial);
        $zip->addString('manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $zip->addFile($tmpDb, BACKUP_DB_ENTRY);
        foreach ($photos as $path) {
            $zip->addFile($path, BACKUP_PHOTO_PREFIX . basename($path));
        }
        $zip->close();
        if (!rename($partial, $dir . '/' . $name)) {
            throw new RuntimeException('Could not save the backup file.');
        }
    } finally {
        @unlink($tmpDb);
        @unlink($partial);
    }
    return $name;
}

/** The manifest of a backup file, or null when it is not a readable PolStock backup. */
function backup_manifest(string $path): ?array
{
    try {
        $manifest = json_decode((string)(new ZipReader($path))->read('manifest.json', 1024 * 1024), true);
    } catch (Throwable $e) {
        return null;
    }
    return is_array($manifest) && ($manifest['app'] ?? '') === 'PolStock' ? $manifest : null;
}

/** All backups, newest first: [name, size, time, manifest|null]. */
function backup_list(): array
{
    $list = [];
    foreach (glob(backup_dir() . '/*.zip') ?: [] as $path) {
        if (backup_path(basename($path)) === null) {
            continue;
        }
        $list[] = ['name' => basename($path), 'size' => (int)filesize($path), 'time' => (int)filemtime($path), 'manifest' => backup_manifest($path)];
    }
    usort($list, fn($a, $b) => $b['time'] <=> $a['time'] ?: strcmp($b['name'], $a['name']));
    return $list;
}

/**
 * Check a backup before restoring it: the database must be intact, contain an administrator and not be newer
 * than this PolStock. Returns ['manifest' => ..., 'info' => [...], 'errors' => [...]].
 */
function backup_inspect(string $path): array
{
    $out = ['manifest' => null, 'info' => [], 'errors' => []];
    try {
        $zip = new ZipReader($path);
    } catch (Throwable $e) {
        $out['errors'][] = 'The file is not a zip archive.';
        return $out;
    }
    $out['manifest'] = backup_manifest($path);
    if (!$out['manifest'] || !$zip->has(BACKUP_DB_ENTRY)) {
        $out['errors'][] = 'This is not a PolStock backup (manifest.json or ' . BACKUP_DB_ENTRY . ' missing).';
        return $out;
    }
    $data = $zip->read(BACKUP_DB_ENTRY, BACKUP_MAX_DB_BYTES);
    if ($data === null) {
        $out['errors'][] = 'The database in the backup cannot be read (damaged, or larger than ' . (BACKUP_MAX_DB_BYTES >> 20) . ' MB).';
        return $out;
    }
    $tmp = backup_dir() . '/.check-' . bin2hex(random_bytes(6)) . '.sqlite';
    file_put_contents($tmp, $data);
    unset($data);
    $pdo = null;
    try {
        $pdo = new PDO('sqlite:' . $tmp, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $integrity = (string)$pdo->query('PRAGMA integrity_check')->fetchColumn();
        $schema = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
        $out['info'] = [
            'schema_version' => $schema,
            'items'          => (int)$pdo->query('SELECT COUNT(*) FROM items')->fetchColumn(),
            'users'          => (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(),
            'admins'         => (int)$pdo->query('SELECT COUNT(*) FROM users WHERE is_admin = 1')->fetchColumn(),
            'photos'         => count(array_filter($zip->names(), fn($n) => str_starts_with($n, BACKUP_PHOTO_PREFIX))),
        ];
        if ($integrity !== 'ok') {
            $out['errors'][] = 'The database in the backup is damaged (integrity check: ' . mb_strimwidth($integrity, 0, 200, '…') . ').';
        }
        if ($schema > backup_schema_version()) {
            $out['errors'][] = 'The backup was made by a newer version of PolStock (schema ' . $schema . ', this one has ' . backup_schema_version() . '). Update PolStock first.';
        }
        if (!$out['info']['admins']) {
            $out['errors'][] = 'The backup has no administrator account, nobody could log in after restoring it.';
        }
    } catch (Throwable $e) {
        $out['errors'][] = 'The database in the backup cannot be opened: ' . $e->getMessage();
    } finally {
        $pdo = null;
        @unlink($tmp);
    }
    return $out;
}

/** Delete a directory with all its files. */
function backup_rmdir(string $dir): void
{
    foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $f) {
        is_dir("$dir/$f") ? backup_rmdir("$dir/$f") : @unlink("$dir/$f");
    }
    @rmdir($dir);
}

/**
 * Replace the database and all photos with the contents of a backup. A safety backup of the current state is
 * made first; the name of that backup is returned. Everybody (except this request) is logged out.
 */
function backup_restore(string $path): string
{
    set_time_limit(0);
    $check = backup_inspect($path);
    if ($check['errors']) {
        throw new RuntimeException(implode(' ', $check['errors']));
    }
    $safety = backup_create('before-restore');

    // 1. unpack next to the live data
    $zip = new ZipReader($path);
    $dbPath = (string)cfg('db_path');
    $imgDir = image_dir();
    $newDb = $dbPath . '.restore-tmp';
    $newImg = $imgDir . '.restore-tmp';
    if (is_dir($newImg)) {
        backup_rmdir($newImg);
    }
    mkdir($newImg, 0775, true);
    if (file_put_contents($newDb, (string)$zip->read(BACKUP_DB_ENTRY, BACKUP_MAX_DB_BYTES)) === false) {
        throw new RuntimeException('Could not unpack the database.');
    }
    foreach ($zip->names() as $entry) {
        $file = substr($entry, strlen(BACKUP_PHOTO_PREFIX));
        if (!str_starts_with($entry, BACKUP_PHOTO_PREFIX) || !preg_match('/^[A-Za-z0-9_-]+\.(jpg|png|gif|webp)$/', $file)) {
            continue; // only photo files with names PolStock creates
        }
        $data = $zip->read($entry, 2 * IMAGE_MAX_BYTES);
        if ($data !== null) {
            file_put_contents($newImg . '/' . $file, $data);
        }
    }
    unset($zip);

    // 2. swap: database and photo folder (the old ones are kept as *.old until the swap succeeded)
    db_close();
    foreach (['-wal', '-shm'] as $ext) {
        @unlink($dbPath . $ext);
    }
    @unlink($dbPath . '.old');
    if (is_dir($imgDir . '.old')) {
        backup_rmdir($imgDir . '.old');
    }
    $hadImg = is_dir($imgDir);
    if (!rename($dbPath, $dbPath . '.old')) {
        throw new RuntimeException('The database file is in use and could not be replaced. Nothing was changed.');
    }
    if (!rename($newDb, $dbPath) || ($hadImg && !rename($imgDir, $imgDir . '.old')) || !rename($newImg, $imgDir)) {
        // roll back to the previous state
        @unlink($dbPath);
        rename($dbPath . '.old', $dbPath);
        if ($hadImg && !is_dir($imgDir) && is_dir($imgDir . '.old')) {
            rename($imgDir . '.old', $imgDir);
        }
        throw new RuntimeException('Could not replace the files; the previous data was kept.');
    }
    @unlink($dbPath . '.old');
    if (is_dir($imgDir . '.old')) {
        backup_rmdir($imgDir . '.old');
    }

    // 3. reopen (older backups are upgraded by the migrations) and log the restore.
    // The user who restored may not exist in the backup, so the entry is written without a user link.
    db();
    q('INSERT INTO audit_log (user_id, username, action, entity, entity_id, label, changes) VALUES (NULL, ?, ?, ?, NULL, ?, ?)', [
        user_display_name(current_user()) ?: 'system', 'restore', 'backup', basename($path),
        json_encode(['Safety backup' => ['', $safety]], JSON_UNESCAPED_UNICODE),
    ]);

    // 4. log everybody out: the users in the backup can differ
    foreach (glob(data_dir() . '/sessions/sess_*') ?: [] as $f) {
        if (basename($f) !== 'sess_' . session_id()) {
            @unlink($f);
        }
    }
    return $safety;
}
