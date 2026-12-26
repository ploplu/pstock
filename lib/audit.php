<?php
declare(strict_types=1);

/*
 * Audit log: which user made which change. One row per change; for edits the changed fields are stored as
 * {field: [old, new]} (human-readable values). Passwords are never logged.
 */

const AUDIT_ACTIONS = [
    'create'   => 'Created',
    'update'   => 'Changed',
    'delete'   => 'Deleted',
    'restore'  => 'Restored',
    'import'   => 'Imported',
    'move'     => 'Moved',
    'setting'  => 'Setting',
    'password' => 'Password',
    'login_failed' => 'Failed login',
    'backup'   => 'Backup',
    'restore'  => 'Restore',
    'upgrade'  => 'Update installed',
    'rollback' => 'Update rolled back',
];

const AUDIT_ENTITIES = [
    'item'          => 'Item',
    'location'      => 'Location',
    'location_type' => 'Location type',
    'item_category' => 'Item category',
    'packing_list'  => 'Packing list',
    'item_type'     => 'Item type',
    'custom_field'  => 'Custom field',
    'library_image' => 'Library picture',
    'collection'    => 'Collection',
    'user'          => 'User',
    'theme'         => 'Theme',
    'setting'       => 'Setting',
    'import'        => 'Import',
    'backup'        => 'Backup',
    'program'       => 'Program',
];

/** Write one audit entry for the current user. */
function audit(string $action, string $entity, ?int $id, string $label, array $changes = [], ?int $collectionId = null): void
{
    $u = current_user();
    q('INSERT INTO audit_log (user_id, username, action, entity, entity_id, label, collection_id, changes) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [
        $u['id'] ?? null,
        $u ? user_display_name($u) : 'system',
        $action, $entity, $id, mb_substr($label, 0, 255), $collectionId,
        // invalid UTF-8 (e.g. old imported data) is replaced instead of losing the whole entry
        $changes ? json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) : null,
    ]);
}

/** Changed fields between two snapshots: [field => [old, new]] (only fields whose value differs). */
function audit_diff(array $before, array $after): array
{
    $diff = [];
    foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $k) {
        $old = $before[$k] ?? '';
        $new = $after[$k] ?? '';
        if ((string)$old !== (string)$new) {
            $diff[$k] = [(string)$old, (string)$new];
        }
    }
    return $diff;
}

/** Initial values of a new record as a "diff" from nothing (empty values left out). */
function audit_initial(array $snapshot): array
{
    return array_map(fn($v) => ['', (string)$v], array_filter($snapshot, fn($v) => (string)$v !== ''));
}

/** Human-readable state of an item (standard fields, tags, custom fields, photos) for audit diffs. */
function item_snapshot(int $id): array
{
    $it = q('SELECT i.*, t.name AS category_name, c.name AS collection_name, p.name AS parent_name, p.code AS parent_code FROM items i
             LEFT JOIN item_categories t ON t.id = i.category_id LEFT JOIN collections c ON c.id = i.collection_id
             LEFT JOIN items p ON p.id = i.parent_id WHERE i.id = ?', [$id])->fetch();
    if (!$it) {
        return [];
    }
    $snap = [
        'Name'           => $it['name'],
        'ID'             => $it['code'],
        'Active'         => $it['active'] ? 'Yes' : 'No',
        'Brand'          => (string)$it['brand'],
        'Model'          => (string)$it['model'],
        'Category'       => (string)$it['category_name'],
        'Type'           => (string)$it['type'],
        'Location'       => $it['location_id'] !== null ? location_path_text_db((int)$it['location_id']) : '',
        'Part of'        => $it['parent_name'] !== null ? $it['parent_name'] . ' (' . $it['parent_code'] . ')' : '',
        'Quantity'       => fmt_quantity_unit($it['quantity'], $it['unit']),
        'Best before'    => (string)$it['best_before'],
        'Purchase date'  => (string)$it['buy_date'],
        'Purchased from' => (string)$it['purchase_from'],
        'Purchase price' => $it['purchase_price'] !== null ? format_money((string)$it['purchase_price']) : '',
        'Insert date'    => (string)$it['insert_date'],
        'Collection'     => (string)$it['collection_name'],
        'Comment'        => (string)$it['comment'],
        'Tags'           => implode(', ', item_tags($id)),
        'In charge'      => $it['owner_id'] !== null ? (string)(people_all()[(int)$it['owner_id']]['name'] ?? '') : '',
        'Missing'        => !empty($it['missing_since']) ? 'since ' . substr((string)$it['missing_since'], 0, 10) : '',
        'Retired'        => retire_text($it),
    ];
    foreach (q('SELECT f.*, v.value FROM item_field_values v JOIN custom_fields f ON f.id = v.field_id
                WHERE v.item_id = ? ORDER BY f.sort_order, f.name', [$id])->fetchAll() as $v) {
        $snap[$v['name']] = field_text($v, $v['value']); // e.g. checkbox Yes / No, several values as "a; b"
    }
    $photos = item_images($id);
    $snap['Photos'] = $photos ? count($photos) . ' (' . implode(', ', array_map(fn($p) => ($p['is_default'] ? '★ ' : '') . ((string)$p['label'] !== '' ? $p['label'] : '#' . $p['id']), $photos)) . ')' : '';
    return $snap;
}

/** Location path from the database (not cached, so it is correct right after changes). */
function location_path_text_db(int $id): string
{
    $parts = [];
    for ($guard = 0; $id && $guard < 50; $guard++) {
        $row = q('SELECT name, parent_id FROM locations WHERE id = ?', [$id])->fetch();
        if (!$row) {
            break;
        }
        array_unshift($parts, $row['name']);
        $id = (int)$row['parent_id'];
    }
    return implode(' › ', $parts);
}

/** Log a change of an item from a snapshot taken before the change (no entry when nothing changed). */
function audit_item_update(int $id, array $before): void
{
    $after = item_snapshot($id);
    if ($diff = audit_diff($before, $after)) {
        audit('update', 'item', $id, $after['Name'] ?? '', $diff, item_collection_of($id));
    }
}

function item_collection_of(int $id): ?int
{
    $c = q('SELECT collection_id FROM items WHERE id = ?', [$id])->fetchColumn();
    return $c !== false && $c !== null ? (int)$c : null;
}

/** Log a changed setting (old/new are shown as text). */
function audit_setting(string $name, $old, $new): void
{
    if ((string)$old !== (string)$new) {
        audit('setting', 'setting', null, $name, [$name => [(string)$old, (string)$new]]);
    }
}

/* ---------- Snapshots of admin records (readable values for diffs) ---------- */

function audit_snapshot(string $entity, $id): array
{
    switch ($entity) {
        case 'location':
            $r = q('SELECT * FROM locations WHERE id = ?', [$id])->fetch();
            return $r ? ['Name' => $r['name'], 'Type' => location_type_name($r['type']),
                         'Inside' => $r['parent_id'] ? location_path_text_db((int)$r['parent_id']) : '(top level)',
                         'Description' => (string)$r['description'],
                         'Content in description' => !empty($r['content_in_description']) ? 'Yes' : 'No',
                         'Photos' => ($photos = location_images((int)$id)) ? count($photos) . ' (' . implode(', ', array_map(fn($p) => ($p['is_default'] ? '★ ' : '') . ((string)$p['label'] !== '' ? $p['label'] : '#' . $p['id']), $photos)) . ')' : ''] : [];
        case 'location_type':
            $r = q('SELECT * FROM location_types WHERE key = ?', [$id])->fetch();
            return $r ? ['Name' => $r['name'], 'Icon' => (string)$r['icon'], 'Colour' => (string)$r['color']] : [];
        case 'item_type':
            $r = q('SELECT * FROM item_types WHERE id = ?', [$id])->fetch();
            return $r ? ['Name' => $r['name']] : [];
        case 'item_category':
            $r = q('SELECT * FROM item_categories WHERE id = ?', [$id])->fetch();
            return $r ? ['Name' => $r['name'], 'Description' => (string)$r['description'],
                         'Shopping list' => !empty($r['shopping']) ? 'Yes' : 'No']
                + array_combine(array_column(CATEGORY_FEATURES, 0), array_map(fn($k) => !isset($r[$k]) || $r[$k] ? 'Yes' : 'No', array_keys(CATEGORY_FEATURES))) : [];
        case 'custom_field':
            $r = q('SELECT f.*, t.name AS category_name, c.name AS collection_name FROM custom_fields f
                    LEFT JOIN item_categories t ON t.id = f.item_category_id LEFT JOIN collections c ON c.id = f.collection_id WHERE f.id = ?', [$id])->fetch();
            return $r ? ['Name' => $r['name'], 'Kind' => FIELD_TYPES[$r['field_type']] ?? $r['field_type'],
                         'Options' => str_replace(["\r\n", "\n"], ', ', (string)$r['options']), 'Required' => $r['required'] ? 'Yes' : 'No',
                         'Guest pages' => !empty($r['guest_visible']) ? 'Yes' : 'No', 'Multiple values' => field_allows_many($r) ? 'Yes' : 'No', 'Comment' => (string)($r['comment'] ?? ''),
                         'Sort order' => (string)$r['sort_order'], 'Applies to' => $r['category_name'] ?? ($r['collection_name'] !== null ? 'All item categories in ' . $r['collection_name'] : 'All item categories'),
                         'Validity check' => $r['field_type'] === 'date' && $r['validity'] ? 'Yes, warn ' . (int)$r['warn_days'] . ' days before' : 'No'] : [];
        case 'theme':
            $r = q('SELECT * FROM themes WHERE id = ?', [$id])->fetch();
            return $r ? ['Name' => $r['name'], 'Sort order' => (string)$r['sort_order'], 'CSS' => $r['css']] : [];
        case 'collection':
            $r = q('SELECT * FROM collections WHERE id = ?', [$id])->fetch();
            return $r ? ['Name' => $r['name'], 'Kind' => COLLECTION_KINDS[$r['kind']] ?? $r['kind'],
                         'Default category' => (string)q('SELECT name FROM item_categories WHERE id = ?', [(int)$r['default_category_id']])->fetchColumn(),
                         'Description' => (string)$r['description']] : [];
        case 'user':
            $r = q('SELECT * FROM users WHERE id = ?', [$id])->fetch();
            if (!$r) {
                return [];
            }
            $snap = ['Username' => $r['username'], 'Display name' => (string)$r['display_name'], 'E-mail' => (string)$r['email'],
                     'Administrator' => $r['is_admin'] ? 'Yes' : 'No', 'Audit' => $r['can_audit'] ? 'Yes' : 'No',
                     'Theme' => (string)q('SELECT name FROM themes WHERE id = ?', [(int)$r['theme_id']])->fetchColumn()];
            foreach (q('SELECT c.name, uc.role FROM user_collections uc JOIN collections c ON c.id = uc.collection_id WHERE uc.user_id = ? ORDER BY c.name', [$id])->fetchAll() as $uc) {
                $snap['Access: ' . $uc['name']] = ROLES[$uc['role']] ?? $uc['role'];
            }
            return $snap;
    }
    return [];
}

/** Log create/update of an admin record: pass the snapshot taken before (empty for new records). */
function audit_record(string $entity, $id, string $label, array $before): void
{
    $after = audit_snapshot($entity, $id);
    if (!$before) {
        audit('create', $entity, is_numeric($id) ? (int)$id : null, $label, audit_initial($after));
    } elseif ($diff = audit_diff($before, $after)) {
        audit('update', $entity, is_numeric($id) ? (int)$id : null, $label, $diff);
    }
}

/** Log deletion of an admin record (with its last values). */
function audit_record_delete(string $entity, $id, string $label): void
{
    $before = audit_snapshot($entity, $id);
    audit('delete', $entity, is_numeric($id) ? (int)$id : null, $label, array_map(fn($v) => [$v, ''], array_filter($before, fn($v) => (string)$v !== '')));
}

/** Short one-line summary of an entry's changes (for lists). */
function audit_summary(?string $changesJson, int $max = 3): string
{
    $changes = json_decode((string)$changesJson, true);
    if (!is_array($changes) || !$changes) {
        return '';
    }
    $parts = [];
    foreach (array_slice($changes, 0, $max, true) as $field => $pair) {
        $parts[] = $field . ': ' . (is_array($pair) ? mb_strimwidth((string)$pair[1] !== '' ? (string)$pair[1] : '(empty)', 0, 40, '…') : (string)$pair);
    }
    return implode(' · ', $parts) . (count($changes) > $max ? ' · +' . (count($changes) - $max) . ' more' : '');
}
