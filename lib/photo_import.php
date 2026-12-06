<?php
declare(strict_types=1);

require_once __DIR__ . '/zip.php';

/*
 * Batch upload of item photos from a zip file (Admin → Photo import).
 * Each photo is named after the ID (code) of its item: "AB12CD.jpg"; more photos of the same item as
 * "AB12CD_<anything>.jpg" ("AB12CD_2.jpg", "AB12CD_back.png"). Folders inside the zip are ignored.
 * Item IDs may contain "_" themselves, so the longest leading part that is an existing ID wins.
 */

const PHOTO_IMPORT_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

/**
 * The item a photo file name belongs to: [item row, suffix after "<id>_" ('' for the main photo)], or [null, ''].
 */
function photo_import_match(string $stem, array &$cache): array
{
    $parts = explode('_', $stem);
    for ($n = count($parts); $n >= 1; $n--) {
        $code = implode('_', array_slice($parts, 0, $n));
        if ($code === '' || !valid_item_code($code)) {
            continue;
        }
        $key = mb_strtolower($code);
        if (!array_key_exists($key, $cache)) {
            $cache[$key] = item_by_code($code);
        }
        if ($cache[$key]) {
            return [$cache[$key], implode('_', array_slice($parts, $n))];
        }
    }
    return [null, ''];
}

/**
 * Check (dry run) or import the photos of a zip file.
 * $opt: 'replace' (bool) remove the items' current photos first; 'labels' (bool) use the part after "<id>_" as photo label.
 * Photos identical to one the item already has (or to another one in the zip) are skipped.
 * Returns ['rows' => [[file, item|null, suffix, status (add|duplicate|error|ignored), message]], 'add', 'items', 'problems', 'committed'].
 */
function photo_import_run(string $zipPath, array $opt, bool $commit): array
{
    set_time_limit(0);
    $zip = new ZipReader($zipPath);
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $tmpDir = data_dir() . '/import';
    if (!is_dir($tmpDir)) {
        mkdir($tmpDir, 0775, true);
    }
    $cache = [];
    $rows = [];
    $perItem = []; // item id => [['row' => index, 'tmp' => file, 'ext', 'suffix']]
    $hashes = [];  // item id => [sha1 => true] of its current photos and the photos added so far
    $tmpFiles = [];

    $names = $zip->names();
    // by file name, wherever it is in the zip: "<id>.jpg" comes before "<id>_2.jpg" ("." < "_")
    usort($names, fn($a, $b) => strnatcasecmp(basename($a), basename($b)) ?: strcmp($a, $b));
    try {
        foreach ($names as $name) {
            $base = basename($name);
            // folders, macOS resource forks, hidden files (Thumbs.db, .DS_Store)
            if (str_ends_with($name, '/') || str_starts_with($name, '__MACOSX/') || str_starts_with($base, '.') || strcasecmp($base, 'Thumbs.db') === 0) {
                continue;
            }
            $ext = strtolower(pathinfo($base, PATHINFO_EXTENSION));
            if (!in_array($ext, PHOTO_IMPORT_EXTENSIONS, true)) {
                $rows[] = [$name, null, '', 'ignored', t('Not a photo (JPG, PNG, GIF, WebP).')];
                continue;
            }
            [$item, $suffix] = photo_import_match(pathinfo($base, PATHINFO_FILENAME), $cache);
            if (!$item) {
                $rows[] = [$name, null, '', 'error', t('No item with this ID.')];
                continue;
            }
            if (!can_edit_collection($item['collection_id'] !== null ? (int)$item['collection_id'] : null)) {
                $rows[] = [$name, $item, $suffix, 'error', t('You may not change this item.')];
                continue;
            }
            if ((int)$zip->size($name) > IMAGE_MAX_BYTES) {
                $rows[] = [$name, $item, $suffix, 'error', t('Larger than 10 MB.')];
                continue;
            }
            $data = $zip->read($name, IMAGE_MAX_BYTES);
            if ($data === null) {
                $rows[] = [$name, $item, $suffix, 'error', t('Could not be read from the zip file.')];
                continue;
            }
            $id = (int)$item['id'];
            if (!isset($hashes[$id])) {
                $hashes[$id] = [];
                // with "replace", the current photos go away, so they are no duplicates
                if (empty($opt['replace'])) {
                    foreach (item_images($id) as $img) {
                        if (is_file($p = image_dir() . '/' . basename($img['file']))) {
                            $hashes[$id][sha1_file($p)] = true;
                        }
                    }
                }
            }
            $sha = sha1($data);
            if (isset($hashes[$id][$sha])) {
                $rows[] = [$name, $item, $suffix, 'duplicate', t('The item already has this photo.')];
                continue;
            }
            $tmp = $tmpDir . '/photo-' . bin2hex(random_bytes(8)) . '.tmp';
            file_put_contents($tmp, $data);
            unset($data);
            $tmpFiles[] = $tmp;
            $mime = $finfo->file($tmp);
            if (!isset(IMAGE_MIMES[$mime]) || @getimagesize($tmp) === false) {
                $rows[] = [$name, $item, $suffix, 'error', t('Not a valid JPG, PNG, GIF or WebP image.')];
                continue;
            }
            $hashes[$id][$sha] = true;
            $rows[] = [$name, $item, $suffix, 'add', ''];
            $perItem[$id][] = ['row' => array_key_last($rows), 'tmp' => $tmp, 'ext' => IMAGE_MIMES[$mime], 'suffix' => $suffix];
        }

        $result = [
            'rows' => $rows,
            'add' => array_sum(array_map('count', $perItem)),
            'items' => count($perItem),
            'problems' => count(array_filter($rows, fn($r) => $r[3] === 'error')),
            'committed' => false,
        ];
        if (!$commit || !$perItem) {
            return $result;
        }

        $pdo = db();
        $pdo->beginTransaction();
        $newFiles = $deleteFiles = [];
        try {
            foreach ($perItem as $id => $photos) {
                // the main photo ("<id>.jpg") first, then the others by name
                usort($photos, fn($a, $b) => ($a['suffix'] !== '') <=> ($b['suffix'] !== '') ?: strnatcasecmp($a['suffix'], $b['suffix']));
                $before = item_snapshot($id);
                $current = item_images($id);
                if (!empty($opt['replace'])) {
                    q('DELETE FROM item_images WHERE item_id = ?', [$id]);
                    array_push($deleteFiles, ...array_column($current, 'file'));
                    $current = [];
                }
                $order = $current ? max(array_map('intval', array_column($current, 'sort_order'))) : 0;
                $firstId = null;
                foreach ($photos as $p) {
                    $newFiles[] = $file = image_save_file($p['tmp'], $p['ext']);
                    $label = !empty($opt['labels']) ? mb_substr(trim(str_replace('_', ' ', $p['suffix'])), 0, 100) : '';
                    q('INSERT INTO item_images (item_id, file, sort_order, label) VALUES (?, ?, ?, ?)', [$id, $file, ++$order, $label !== '' ? $label : null]);
                    $firstId ??= (int)$pdo->lastInsertId();
                }
                // an item without photos so far gets the first imported one as default photo
                if (!$current && $firstId) {
                    q('UPDATE item_images SET is_default = (id = ?) WHERE item_id = ?', [$firstId, $id]);
                }
                item_images_fix_default($id);
                q("UPDATE items SET updated_at = datetime('now', 'localtime') WHERE id = ?", [$id]);
                audit_item_update($id, $before);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            array_map('image_delete_file', $newFiles);
            throw $e;
        }
        array_map('image_delete_file', $deleteFiles);
        $result['committed'] = true;
        return $result;
    } finally {
        foreach ($tmpFiles as $tmp) {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }
}
