<?php
declare(strict_types=1);

/*
 * CSV import of locations and items (Admin → Import).
 * - The file: UTF-8 (with or without BOM) or Windows-1252, separated by ";" or "," (detected), first row = column names.
 * - Locations: a "Path" (or "Location") column like "House › Cellar › Workshop" ("›", ">" or "/" between the levels);
 *   missing levels are created. Optional "Type" (name or key of a location type) and "Description" for the last level.
 * - Items: the same columns as the CSV export (ID, Name, Brand, …, Location, Category, Tags, custom fields by name).
 *   A row whose ID exists updates that item (only the columns in the file; empty cells leave a value as it is), other
 *   rows create items (empty ID = a new ID). Unknown locations can be created on the way; categories and collections
 *   must exist.
 * The import runs in one transaction; the preview runs exactly the same and rolls it back.
 */

const IMPORT_MAX_ROWS = 5000;

/** Read a CSV file: [headers, rows (lists of strings)] or throws with a message for the user. */
function import_read_csv(string $path): array
{
    $raw = (string)file_get_contents($path);
    if (str_starts_with($raw, "\xEF\xBB\xBF")) {
        $raw = substr($raw, 3);
    } elseif (str_starts_with($raw, "\xFF\xFE") || str_starts_with($raw, "\xFE\xFF")) {
        // UTF-16 with BOM (Excel "Unicode text", Windows tools)
        $raw = mb_convert_encoding(substr($raw, 2), 'UTF-8', str_starts_with($raw, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE');
    } elseif (strlen($raw) >= 4 && $raw[1] === "\0" && $raw[3] === "\0" && $raw[0] !== "\0") {
        $raw = mb_convert_encoding($raw, 'UTF-8', 'UTF-16LE'); // UTF-16 without BOM
    } elseif (!mb_check_encoding($raw, 'UTF-8')) {
        $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252'); // older Excel versions
    }
    $raw = str_replace(["\r\n", "\r"], "\n", $raw);
    $first = strtok($raw, "\n") ?: '';
    $counts = [';' => substr_count($first, ';'), ',' => substr_count($first, ','), "\t" => substr_count($first, "\t")];
    $delimiter = array_search(max($counts), $counts, true); // the most frequent one; ";" on a tie (as before)
    $fh = fopen('php://temp', 'w+');
    fwrite($fh, $raw);
    rewind($fh);
    $headers = null;
    $rows = [];
    while (($r = fgetcsv($fh, 0, $delimiter, '"', '')) !== false) {
        if ($r === [null] || implode('', array_map('trim', array_map('strval', $r))) === '') {
            continue; // empty line
        }
        $r = array_map(fn($v) => trim((string)$v), $r);
        if ($headers === null) {
            $headers = $r;
            continue;
        }
        // values written as text for Excel by the export ("'=…") get their quote removed
        $rows[] = array_map(fn($v) => preg_match("/^'[=+\\-@]/", $v) ? substr($v, 1) : $v, $r);
        if (count($rows) > IMPORT_MAX_ROWS) {
            throw new RuntimeException(t('The file has more than {n} rows. Split it into smaller files.', ['n' => IMPORT_MAX_ROWS]));
        }
    }
    fclose($fh);
    if (!$headers) {
        throw new RuntimeException(t('The file is empty.'));
    }
    return [$headers, $rows];
}

/** Normalised column name for matching ("Purchase date" = "purchase_date" = "PURCHASE DATE"; also the German / French names). */
function import_norm(string $s): string
{
    return preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower(trim($s)));
}

/** Split a location path ("A › B > C / D") into its names. */
function import_path(string $path): array
{
    return array_values(array_filter(array_map('trim', preg_split('~\s*(?:›|>|/|\\\\)\s*~u', $path)), fn($p) => $p !== ''));
}

/** Find (or with $create make) the location of a path; returns [id|null, created count, error|null]. */
function import_location(string $path, bool $create, ?string $lastType = null, ?string $description = null): array
{
    $names = import_path($path);
    if (!$names) {
        return [null, 0, null];
    }
    $parent = null;
    $created = 0;
    foreach ($names as $i => $name) {
        $id = q('SELECT id FROM locations WHERE parent_id IS ? AND name = ? COLLATE NOCASE', [$parent, $name])->fetchColumn();
        if (!$id) {
            if (!$create) {
                return [null, 0, t('Location “{name}” does not exist.', ['name' => implode(' › ', array_slice($names, 0, $i + 1))])];
            }
            $parentType = $parent !== null ? (string)q('SELECT type FROM locations WHERE id = ?', [$parent])->fetchColumn() : null;
            $isLast = $i === count($names) - 1;
            // a new top level gets the largest type (e.g. building), deeper levels the type that follows their parent's
            $type = $isLast && $lastType !== null ? $lastType : ($parentType === null ? (string)array_key_first(location_types()) : location_child_type($parentType));
            $order = (int)q('SELECT COALESCE(MAX(sort_order), 0) + 10 FROM locations WHERE parent_id IS ?', [$parent])->fetchColumn();
            q('INSERT INTO locations (name, type, parent_id, description, sort_order) VALUES (?, ?, ?, ?, ?)',
                [mb_substr($name, 0, 200), $type, $parent, $isLast && $description !== null && $description !== '' ? $description : null, $order]);
            $id = (int)db()->lastInsertId();
            audit('import', 'location', $id, $name, ['Inside' => ['', $parent !== null ? location_path_text_db($parent) : '']]);
            $created++;
        }
        $parent = (int)$id;
    }
    return [$parent, $created, null];
}

/** A location type key from a name or key typed in the file (null = not found). */
function import_location_type(string $v): ?string
{
    foreach (location_types() as $key => $t) {
        if (import_norm($key) === import_norm($v) || import_norm($t['name']) === import_norm($v) || import_norm(t($t['name'])) === import_norm($v)) {
            return $key;
        }
    }
    return null;
}

/**
 * Import locations. Returns ['created' => n, 'updated' => n, 'errors' => [row => msg], 'rows' => n].
 */
function import_locations(array $headers, array $rows): array
{
    $col = [];
    foreach ($headers as $i => $hd) {
        $n = import_norm($hd);
        foreach (['path' => ['path', 'location', 'pfad', 'ort', 'chemin', 'emplacement', 'name', 'nom'], 'type' => ['type', 'typ', 'ortstyp'],
                  'description' => ['description', 'beschreibung', 'comment']] as $key => $names) {
            if (!isset($col[$key]) && in_array($n, $names, true)) {
                $col[$key] = $i;
            }
        }
    }
    if (!isset($col['path'])) {
        throw new RuntimeException(t('The file needs a column “Path” (e.g. House › Cellar › Workshop).'));
    }
    $res = ['created' => 0, 'updated' => 0, 'errors' => [], 'rows' => count($rows), 'columns' => array_map(fn($i) => $headers[$i], array_values($col))];
    foreach ($rows as $n => $r) {
        $line = $n + 2; // row number in the file (the header is row 1)
        $path = (string)($r[$col['path']] ?? '');
        if (!import_path($path)) {
            $res['errors'][$line] = t('The path is empty.');
            continue;
        }
        $type = null;
        if (isset($col['type']) && ($r[$col['type']] ?? '') !== '') {
            $type = import_location_type($r[$col['type']]);
            if ($type === null) {
                $res['errors'][$line] = t('Unknown location type “{name}”.', ['name' => $r[$col['type']]]);
                continue;
            }
        }
        $desc = isset($col['description']) ? (string)($r[$col['description']] ?? '') : null;
        [$id, $created] = import_location($path, true, $type, $desc);
        $res['created'] += $created;
        if (!$created && $id !== null && ($type !== null || ($desc ?? '') !== '')) {
            // an existing location: set its type / description from the file
            $cur = q('SELECT * FROM locations WHERE id = ?', [$id])->fetch();
            $new = ['type' => $type ?? $cur['type'], 'description' => ($desc ?? '') !== '' ? $desc : $cur['description']];
            if ($new['type'] !== $cur['type'] || (string)$new['description'] !== (string)$cur['description']) {
                q('UPDATE locations SET type = ?, description = ? WHERE id = ?', [$new['type'], $new['description'], $id]);
                audit('import', 'location', $id, $cur['name'], array_filter([
                    'Type' => $new['type'] !== $cur['type'] ? [$cur['type'], $new['type']] : null,
                    'Description' => (string)$new['description'] !== (string)$cur['description'] ? [(string)$cur['description'], (string)$new['description']] : null]));
                $res['updated']++;
            }
        }
    }
    locations_all(true);
    return $res;
}

/** Column key of an item CSV header: a standard field key, "f<id>" for a custom field, or null (ignored). */
function import_item_column(string $header): ?string
{
    static $map = null;
    if ($map === null) {
        $map = [];
        $std = ['code' => ['ID', 'Code'], 'active' => ['Status', 'Active'], 'name' => ['Name'], 'brand' => ['Brand'], 'model' => ['Model'],
                'quantity' => ['Quantity'], 'unit' => ['Unit'], 'best_before' => ['Best before'], 'category' => ['Category'], 'type' => ['Type'],
                'location' => ['Location', 'Path'], 'parent' => ['Part of'], 'collection' => ['Collection'], 'tags' => ['Tags'],
                'buy_date' => ['Purchase date'], 'purchase_from' => ['Purchased from'], 'purchase_price' => ['Purchase price'],
                'insert_date' => ['Insert date'], 'comment' => ['Comment']];
        foreach ($std as $key => $labels) {
            foreach ($labels as $l) {
                $map[import_norm($l)] ??= $key;
                $map[import_norm($key)] ??= $key;
                foreach (i18n_builtin()[$l] ?? [] as $tr) { // the German / French column names too
                    if ($tr !== '') {
                        $map[import_norm($tr)] ??= $key;
                    }
                }
            }
        }
        foreach (custom_fields_all() as $f) {
            $map[import_norm($f['name'])] ??= 'f' . $f['id'];
        }
    }
    return $map[import_norm($header)] ?? null;
}

/**
 * Import items. $opt: collection_id (for new items), update (bool: rows with an existing ID update it), create_locations (bool).
 * Returns ['created', 'updated', 'skipped', 'errors' => [row => msg], 'warnings' => [msg => count], 'rows', 'columns', 'ignored'].
 */
function import_items(array $headers, array $rows, array $opt): array
{
    $cols = [];
    $ignored = [];
    foreach ($headers as $i => $hd) {
        $key = import_item_column($hd);
        if ($key === null || isset($cols[$key])) {
            if ($hd !== '' && import_norm($hd) !== import_norm('Photos')) {
                $ignored[] = $hd;
            }
            continue;
        }
        $cols[$key] = $i;
    }
    if (!isset($cols['name']) && !isset($cols['code'])) {
        throw new RuntimeException(t('The file needs a column “Name” (or “ID” to update items).'));
    }
    $fields = [];
    foreach (custom_fields_all() as $f) {
        $fields['f' . $f['id']] = $f;
    }
    $catByName = [];
    foreach (item_categories_all() as $c) {
        $catByName[import_norm($c['name'])] = (int)$c['id'];
        $catByName[import_norm(t($c['name']))] ??= (int)$c['id'];
    }
    $colByName = [];
    foreach (collections_all() as $c) {
        $colByName[import_norm($c['name'])] = (int)$c['id'];
    }
    $res = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'locations' => 0, 'errors' => [], 'warnings' => [], 'rows' => count($rows),
            'columns' => array_map(fn($i) => $headers[$i], array_values($cols)), 'ignored' => $ignored];
    $warn = function (string $msg) use (&$res) { $res['warnings'][$msg] = ($res['warnings'][$msg] ?? 0) + 1; };

    foreach ($rows as $n => $r) {
        $line = $n + 2;
        $v = fn(string $k): ?string => isset($cols[$k]) ? (string)($r[$cols[$k]] ?? '') : null; // null = no such column
        $code = trim((string)$v('code'));
        $existing = $code !== '' ? item_by_code($code) : null;
        if ($existing && empty($opt['update'])) {
            $res['skipped']++;
            continue;
        }
        $errs = [];
        $set = []; // column => value for the items table
        if (($name = $v('name')) !== null && $name !== '') {
            $set['name'] = mb_substr($name, 0, 300);
        } elseif (!$existing) {
            $res['errors'][$line] = t('Name is required.');
            continue;
        }
        if (!$existing && $code !== '') {
            if (!valid_item_code($code)) {
                $res['errors'][$line] = t('“{name}” is not a valid item ID.', ['name' => $code]);
                continue;
            }
            $set['code'] = $code;
        }
        foreach (['brand', 'model', 'type', 'unit', 'purchase_from', 'comment'] as $k) {
            if (($x = $v($k)) !== null && $x !== '') {
                $set[$k] = $x;
            }
        }
        foreach (['buy_date', 'best_before', 'insert_date'] as $k) {
            if (($x = $v($k)) !== null && $x !== '') {
                valid_date($x) ? $set[$k] = $x : $errs[] = t('“{name}” is not a valid date (YYYY-MM-DD).', ['name' => $x]);
            }
        }
        if (($x = $v('quantity')) !== null && $x !== '') {
            $x = str_replace(',', '.', $x);
            is_numeric($x) && (float)$x >= 0 ? $set['quantity'] = (float)$x : $errs[] = t('The quantity must be a number.');
        }
        if (($x = $v('purchase_price')) !== null && $x !== '') {
            ($m = money_parse($x)) !== null ? $set['purchase_price'] = (float)$m : $errs[] = t('The purchase price must be an amount.');
        }
        if (($x = $v('active')) !== null && $x !== '') {
            $set['active'] = in_array(import_norm($x), ['0', 'no', 'nein', 'non', 'inactive', 'inaktiv', 'inactif'], true) ? 0 : 1;
        }
        if (($x = $v('category')) !== null && $x !== '') {
            isset($catByName[import_norm($x)]) ? $set['category_id'] = $catByName[import_norm($x)] : $errs[] = t('Unknown category “{name}”.', ['name' => $x]);
        }
        $collectionId = $existing ? item_collection_id($existing) : ($opt['collection_id'] ?? null);
        if (($x = $v('collection')) !== null && $x !== '') {
            isset($colByName[import_norm($x)]) ? $collectionId = $set['collection_id'] = $colByName[import_norm($x)] : $errs[] = t('Unknown collection “{name}”.', ['name' => $x]);
        } elseif (!$existing) {
            $set['collection_id'] = $collectionId;
        }
        if (($x = $v('location')) !== null && $x !== '') {
            [$lid, $made, $err] = import_location($x, !empty($opt['create_locations']));
            if (!$err && $lid !== null && !location_takes_items($lid)) {
                $err = location_no_items_message($lid);
            }
            $err ? $errs[] = $err : $set['location_id'] = $lid;
            $res['locations'] += $made;
        }
        $parentId = null;
        if (($x = $v('parent')) !== null && $x !== '') {
            $p = item_by_code($x);
            if (!$p) {
                $ps = q('SELECT * FROM items WHERE name = ? COLLATE NOCASE AND collection_id IS ? AND retired_on IS NULL', [$x, $collectionId])->fetchAll();
                $p = count($ps) === 1 ? $ps[0] : null;
            }
            if (!$p) {
                $errs[] = t('“{name}” (Part of) is no item ID or unique item name.', ['name' => $x]);
            } elseif ($e = item_parent_error($existing ? (int)$existing['id'] : 0, $p, $collectionId)) {
                $errs[] = $e;
            } else {
                $parentId = (int)$p['id'];
                $set['parent_id'] = $parentId;
                $set['location_id'] = $p['location_id']; // a sub-item shares its parent's location
            }
        }
        if (!$existing && !isset($set['location_id'])) {
            $errs[] = t('A new item needs a location.');
        }
        // custom fields (only those that apply to the item's category and collection)
        $category = array_key_exists('category_id', $set) ? $set['category_id'] : ($existing ? ($existing['category_id'] !== null ? (int)$existing['category_id'] : null) : null);
        $fieldValues = [];
        foreach ($cols as $k => $i) {
            if (!isset($fields[$k]) || ($raw = (string)($r[$i] ?? '')) === '') {
                continue;
            }
            $f = $fields[$k];
            if (!custom_field_applies($f, $category, $collectionId)) {
                $warn(t('“{name}” was left out where it does not apply to the item\'s category or collection', ['name' => $f['name']]));
                continue;
            }
            [$val, $err] = field_validate(['required' => 0] + $f, $raw);
            $err ? $errs[] = $err : $fieldValues[(int)$f['id']] = $val;
        }
        if ($collectionId !== null && !can_edit_collection($collectionId)) {
            $errs[] = t('You cannot edit items of this collection.');
        }
        if ($errs) {
            $res['errors'][$line] = implode(' ', array_unique($errs));
            continue;
        }

        if ($existing) {
            $id = (int)$existing['id'];
            $before = item_snapshot($id);
            if ($set) {
                q('UPDATE items SET ' . implode(', ', array_map(fn($c) => "$c = ?", array_keys($set))) . ", updated_at = datetime('now', 'localtime') WHERE id = ?",
                    [...array_values($set), $id]);
            }
        } else {
            $set += ['code' => item_code_generate(), 'quantity' => 1, 'insert_date' => date('Y-m-d'), 'active' => 1];
            q('INSERT INTO items (' . implode(', ', array_keys($set)) . ') VALUES (' . implode(', ', array_fill(0, count($set), '?')) . ')', array_values($set));
            $id = (int)db()->lastInsertId();
            // like a new item from the form: default values of the fields that were not in the file, the category's default tasks
            foreach (custom_fields_all() as $f) {
                if (!isset($fieldValues[(int)$f['id']]) && trim((string)($f['default_value'] ?? '')) !== '' && custom_field_applies($f, $category, $collectionId)) {
                    $fieldValues[(int)$f['id']] = $f['default_value'];
                }
            }
        }
        foreach ($fieldValues as $fid => $val) {
            if ($val === null) {
                continue;
            }
            q('INSERT INTO item_field_values (item_id, field_id, value) VALUES (?, ?, ?) ON CONFLICT(item_id, field_id) DO UPDATE SET value = excluded.value', [$id, $fid, (string)$val]);
        }
        if (($x = $v('tags')) !== null && $x !== '') {
            tags_save($id, array_values(array_unique(array_merge($existing ? item_tags($id) : [], array_filter(array_map('trim', explode(',', $x)), fn($t) => $t !== '')))));
        }
        if (isset($set['location_id'])) {
            item_sync_locations($id); // its sub-items follow
        }
        if ($existing) {
            if ($diff = audit_diff($before, item_snapshot($id))) {
                audit('import', 'item', $id, (string)($set['name'] ?? $existing['name']), $diff, item_collection_of($id));
                $res['updated']++;
            } else {
                $res['skipped']++; // nothing to change
            }
        } else {
            if ($category !== null) {
                category_tasks_apply($id, $category, false);
            }
            audit('import', 'item', $id, (string)$set['name'], audit_initial(item_snapshot($id)), $collectionId);
            $res['created']++;
        }
    }
    return $res;
}

/** Run an import in a transaction: committed when $commit, else rolled back (preview). */
function import_run(string $kind, string $path, array $opt, bool $commit): array
{
    [$headers, $rows] = import_read_csv($path);
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $res = $kind === 'locations' ? import_locations($headers, $rows) : import_items($headers, $rows, $opt);
        $commit && !$res['errors'] ? $pdo->commit() : $pdo->rollBack();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    $res['committed'] = $commit && !$res['errors'];
    return $res;
}
