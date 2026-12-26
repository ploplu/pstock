<?php
declare(strict_types=1);

/*
 * Recycle bin: a deleted item is kept as a JSON snapshot (item row, custom field values, tags, photos, maintenance
 * tasks, loans, journal, its shopping-list links and former sub-items) for TRASH_DAYS days, then removed for good with its
 * photo files. Restoring re-creates the item with its old id; what no longer exists (location, category, collection,
 * parent, custom field) is left out and reported.
 */

const TRASH_DAYS = 30;

/** Snapshot of an item for the bin (call before it is deleted). */
function trash_snapshot(int $id): ?array
{
    $item = q('SELECT * FROM items WHERE id = ?', [$id])->fetch();
    if (!$item) {
        return null;
    }
    $tasks = q('SELECT * FROM maintenance_tasks WHERE item_id = ?', [$id])->fetchAll();
    foreach ($tasks as &$t) {
        $t['log'] = q('SELECT done_on, user_id, note, cost, supplier, created_at FROM maintenance_log WHERE task_id = ?', [(int)$t['id']])->fetchAll();
    }
    unset($t);
    return [
        'item'     => $item,
        'fields'   => q('SELECT field_id, value FROM item_field_values WHERE item_id = ?', [$id])->fetchAll(),
        'tags'     => item_tags($id),
        'images'   => q('SELECT file, sort_order, created_at, label, is_default FROM item_images WHERE item_id = ? ORDER BY sort_order, id', [$id])->fetchAll(),
        'tasks'    => $tasks,
        'loans'    => q('SELECT borrower, lent_on, due_on, returned_on, note, created_by, created_at FROM item_loans WHERE item_id = ?', [$id])->fetchAll(),
        'journal'  => q('SELECT entry_date, text, user_id, created_at FROM item_journal WHERE item_id = ?', [$id])->fetchAll(),
        'reservations' => q('SELECT who, from_date, to_date, note, created_by, created_at FROM reservations WHERE item_id = ?', [$id])->fetchAll(),
        'shopping' => array_map('intval', q('SELECT id FROM shopping_items WHERE item_id = ?', [$id])->fetchAll(PDO::FETCH_COLUMN)),
        'children' => array_map('intval', q('SELECT id FROM items WHERE parent_id = ?', [$id])->fetchAll(PDO::FETCH_COLUMN)),
    ];
}

/**
 * Move items to the bin: snapshot, audit "deleted", sub-items become top-level, then the rows are deleted.
 * The photo files stay on disk until the bin entry is removed. Runs inside the caller's transaction, if any.
 */
function trash_items(array $ids, string $auditNote = ''): int
{
    $ids = array_values(array_unique(array_map('intval', $ids)));
    $n = 0;
    foreach ($ids as $id) {
        $snap = trash_snapshot($id);
        if (!$snap) {
            continue;
        }
        $it = $snap['item'];
        $before = item_snapshot($id);
        audit('delete', 'item', $id, $it['name'], array_map(fn($v) => [$v, ''], array_filter($before, fn($v) => (string)$v !== ''))
            + ['Recycle bin' => ['', 'moved to the recycle bin' . ($auditNote !== '' ? " ($auditNote)" : '')]], item_collection_id($it));
        q('INSERT INTO trash_items (item_id, code, name, collection_id, location_id, data, deleted_by) VALUES (?, ?, ?, ?, ?, ?, ?)', [
            $id, $it['code'], $it['name'], $it['collection_id'], $it['location_id'],
            json_encode($snap, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), current_user()['id'] ?? null,
        ]);
        $n++;
    }
    if ($n) {
        item_detach_children($ids); // their sub-items become top-level items (remembered for a restore)
        q('DELETE FROM items WHERE id IN (' . implode(',', $ids) . ')'); // field values, tags, photo rows, tasks, loans go by cascade
        tags_cleanup();
    }
    return $n;
}

/** Bin entries the current user may restore (editors of the item's collection; admins all), newest first. */
function trash_list(): array
{
    $rows = q("SELECT t.*, COALESCE(NULLIF(trim(u.display_name), ''), u.username) AS deleted_by_name FROM trash_items t
               LEFT JOIN users u ON u.id = t.deleted_by ORDER BY t.deleted_at DESC, t.id DESC")->fetchAll();
    return array_values(array_filter($rows, fn($r) => trash_can_edit($r)));
}

function trash_can_edit(array $row): bool
{
    $cid = $row['collection_id'] !== null ? (int)$row['collection_id'] : null;
    return is_admin() || ($cid !== null && can_edit_collection($cid));
}

function trash_get(int $id): ?array
{
    $row = q('SELECT * FROM trash_items WHERE id = ?', [$id])->fetch();
    return $row && trash_can_edit($row) ? $row : null;
}

/**
 * Restore a bin entry. Returns [item id or null, notes]: notes list what could not be restored as it was.
 */
function trash_restore(array $row): array
{
    $snap = json_decode((string)$row['data'], true);
    if (!is_array($snap) || empty($snap['item'])) {
        return [null, ['The saved data of this item is damaged.']];
    }
    $notes = [];
    $it = $snap['item'];
    $exists = fn(string $table, $id): bool => $id !== null && (bool)q("SELECT 1 FROM $table WHERE id = ?", [(int)$id])->fetchColumn();

    $pdo = db();
    $pdo->beginTransaction();
    try {
        // the old id, unless taken (ids are not reused, so this is only a safety net)
        if ($exists('items', $it['id'])) {
            unset($it['id']);
        }
        if (q('SELECT 1 FROM items WHERE code = ? COLLATE NOCASE', [(string)$it['code']])->fetchColumn()) {
            $notes[] = 'Its ID “' . $it['code'] . '” is used by another item now: it got the new ID ' . ($it['code'] = item_code_generate()) . '.';
        }
        if ($it['location_id'] !== null && !$exists('locations', $it['location_id'])) {
            $it['location_id'] = null;
            $notes[] = 'Its location no longer exists: choose a new one.';
        } elseif ($it['location_id'] !== null && !location_takes_items((int)$it['location_id'])) {
            $it['location_id'] = null;
            $notes[] = 'Its location takes no items now (content in description): choose a new one.';
        }
        if ($it['category_id'] !== null && !$exists('item_categories', $it['category_id'])) {
            $it['category_id'] = null;
            $notes[] = 'Its category no longer exists.';
        }
        if ($it['collection_id'] !== null && !$exists('collections', $it['collection_id'])) {
            $it['collection_id'] = null;
            $notes[] = 'Its collection no longer exists.';
        }
        if ($it['parent_id'] !== null && !$exists('items', $it['parent_id'])) {
            $it['parent_id'] = null;
            $notes[] = 'The item it was part of no longer exists.';
        }
        if (!empty($it['owner_id']) && !$exists('users', $it['owner_id'])) {
            $it['owner_id'] = null; // the person in charge was deleted
        }
        $it['updated_at'] = date('Y-m-d H:i:s');
        // only columns the table still has (a newer schema may have added or dropped some)
        $cols = array_column(q('PRAGMA table_info(items)')->fetchAll(), 'name');
        $it = array_intersect_key($it, array_flip($cols));
        q('INSERT INTO items (' . implode(', ', array_keys($it)) . ') VALUES (' . implode(', ', array_fill(0, count($it), '?')) . ')', array_values($it));
        $id = (int)$pdo->lastInsertId();

        $skipped = 0;
        foreach ($snap['fields'] ?? [] as $f) {
            if ($exists('custom_fields', $f['field_id'])) {
                q('INSERT INTO item_field_values (item_id, field_id, value) VALUES (?, ?, ?)', [$id, (int)$f['field_id'], $f['value']]);
            } else {
                $skipped++;
            }
        }
        if ($skipped) {
            $notes[] = "$skipped custom field value(s) belonged to fields that were deleted in the meantime.";
        }
        if ($snap['tags'] ?? []) {
            tags_save($id, $snap['tags']);
        }
        $missing = 0;
        foreach ($snap['images'] ?? [] as $im) {
            if (!is_file(image_dir() . '/' . basename((string)$im['file']))) {
                $missing++;
                continue;
            }
            q('INSERT INTO item_images (item_id, file, sort_order, created_at, label, is_default) VALUES (?, ?, ?, ?, ?, ?)',
                [$id, $im['file'], (int)$im['sort_order'], $im['created_at'], $im['label'], (int)$im['is_default']]);
        }
        if ($missing) {
            $notes[] = "$missing photo file(s) were missing.";
        }
        foreach ($snap['tasks'] ?? [] as $t) {
            q('INSERT INTO maintenance_tasks (item_id, name, every, unit, next_due, last_done, warn_days, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$id, $t['name'], (int)$t['every'], $t['unit'], $t['next_due'], $t['last_done'], (int)$t['warn_days'], $t['created_at']]);
            $tid = (int)$pdo->lastInsertId();
            foreach ($t['log'] ?? [] as $l) {
                q('INSERT INTO maintenance_log (task_id, done_on, user_id, note, cost, supplier, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
                    [$tid, $l['done_on'], $exists('users', $l['user_id']) ? (int)$l['user_id'] : null, $l['note'], $l['cost'] ?? null, $l['supplier'] ?? null, $l['created_at']]);
            }
        }
        foreach ($snap['loans'] ?? [] as $l) {
            q('INSERT INTO item_loans (item_id, borrower, lent_on, due_on, returned_on, note, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$id, $l['borrower'], $l['lent_on'], $l['due_on'], $l['returned_on'], $l['note'], $exists('users', $l['created_by']) ? (int)$l['created_by'] : null, $l['created_at']]);
        }
        foreach ($snap['journal'] ?? [] as $j) {
            q('INSERT INTO item_journal (item_id, entry_date, text, user_id, created_at) VALUES (?, ?, ?, ?, ?)',
                [$id, $j['entry_date'], $j['text'], $exists('users', $j['user_id']) ? (int)$j['user_id'] : null, $j['created_at']]);
        }
        foreach ($snap['reservations'] ?? [] as $r) {
            q('INSERT INTO reservations (item_id, who, from_date, to_date, note, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$id, $r['who'], $r['from_date'], $r['to_date'], $r['note'], $exists('users', $r['created_by']) ? (int)$r['created_by'] : null, $r['created_at']]);
        }
        // shopping-list entries that pointed to it (and still exist, unlinked)
        if ($shop = array_map('intval', $snap['shopping'] ?? [])) {
            q('UPDATE shopping_items SET item_id = ? WHERE item_id IS NULL AND id IN (' . implode(',', $shop) . ')', [$id]);
        }
        // former sub-items that are still top-level become sub-items again (and follow its location)
        $back = 0;
        foreach (array_map('intval', $snap['children'] ?? []) as $child) {
            $c = q('SELECT id, parent_id, collection_id FROM items WHERE id = ?', [$child])->fetch();
            if ($c && $c['parent_id'] === null && $c['collection_id'] === $it['collection_id']) {
                $before = item_snapshot($child);
                q("UPDATE items SET parent_id = ?, updated_at = datetime('now', 'localtime') WHERE id = ?", [$id, $child]);
                audit_item_update($child, $before);
                $back++;
            }
        }
        if ($back) {
            item_sync_locations($id);
            $notes[] = "$back former sub-item(s) are part of it again.";
        }

        audit('restore', 'item', $id, (string)$it['name'], array_map(fn($v) => ['', $v], array_filter(item_snapshot($id), fn($v) => (string)$v !== ''))
            + ['Recycle bin' => ['', 'restored from the recycle bin']], $it['collection_id'] !== null ? (int)$it['collection_id'] : null);
        q('DELETE FROM trash_items WHERE id = ?', [(int)$row['id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return [$id, $notes];
}

/** Remove bin entries for good, with their photo files (files still used by another item are kept). */
function trash_purge(array $rows): int
{
    $n = 0;
    foreach ($rows as $row) {
        $snap = json_decode((string)$row['data'], true);
        q('DELETE FROM trash_items WHERE id = ?', [(int)$row['id']]);
        foreach (is_array($snap) ? ($snap['images'] ?? []) : [] as $im) {
            $file = basename((string)$im['file']);
            if (!q('SELECT 1 FROM item_images WHERE file = ?', [$file])->fetchColumn()) {
                image_delete_file($file);
            }
        }
        $n++;
    }
    return $n;
}

/** Remove entries older than TRASH_DAYS days; at most once a day (called after page requests, see lib/bootstrap.php). */
function trash_purge_daily(): void
{
    $today = date('Y-m-d');
    if (setting_get('trash_purge_day') === $today) {
        return;
    }
    setting_set('trash_purge_day', $today);
    try {
        trash_purge(q("SELECT * FROM trash_items WHERE deleted_at < datetime('now', 'localtime', ?)", ['-' . TRASH_DAYS . ' days'])->fetchAll());
    } catch (Throwable $e) {
        error_log('PolStock recycle bin: ' . $e->getMessage());
    }
}

/** Days until an entry is removed for good. */
function trash_days_left(array $row): int
{
    $deleted = new DateTimeImmutable(substr((string)$row['deleted_at'], 0, 10));
    return max(0, TRASH_DAYS - (int)$deleted->diff(new DateTimeImmutable(date('Y-m-d')))->format('%a'));
}
