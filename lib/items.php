<?php
declare(strict_types=1);

/* ---------- Active collection ----------
 * Collections are separate inventories that share the same locations. The active one is chosen once
 * in the header; lists, labels and exports only show its items and new items are added to it.
 */

const COLLECTION_COOKIE = 'polstock_collection';

function active_collection_id(): ?int
{
    static $cache = false;
    if ($cache !== false) {
        return $cache;
    }
    $raw = $_SESSION['collection'] ?? $_COOKIE[COLLECTION_COOKIE] ?? null;
    $cache = null;
    if ($raw !== null && (int)$raw > 0 && can_view_collection((int)$raw)) {
        $cache = (int)$raw;
    }
    return $cache;
}

function active_collection(): ?array
{
    $id = active_collection_id();
    return $id ? (q('SELECT * FROM collections WHERE id = ?', [$id])->fetch() ?: null) : null;
}

function set_active_collection(?int $id): void
{
    $_SESSION['collection'] = $id ?: 0;
    setcookie(COLLECTION_COOKIE, (string)($id ?: 0), [
        'expires'  => time() + 365 * 24 * 3600,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

/**
 * SQL condition restricting items (alias i) to the active collection, or to everything the user may see.
 * Retired items (sold, given away, …, lib/journal.php) are left out unless $withRetired; pass true for other tables (shopping list).
 */
function collection_scope_sql(string $alias = 'i', bool $withRetired = false): string
{
    $retired = $withRetired ? '' : " AND $alias.retired_on IS NULL";
    $id = active_collection_id();
    if ($id) {
        return "$alias.collection_id = " . $id . $retired;
    }
    if (is_admin()) {
        return $withRetired ? '1' : "$alias.retired_on IS NULL";
    }
    $ids = readable_collection_ids();
    return $ids ? "$alias.collection_id IN (" . implode(',', array_map('intval', $ids)) . ')' . $retired : '0';
}

/** Collections shown in the header switcher. */
function switchable_collections(): array
{
    $ids = readable_collection_ids();
    return array_values(array_filter(collections_all(), fn($c) => in_array((int)$c['id'], $ids, true)));
}

/* ---------- Sub-items (an item can be part of another item; it then has its parent's location) ---------- */

function item_by_code(string $code): ?array
{
    return q('SELECT * FROM items WHERE code = ? COLLATE NOCASE', [trim($code)])->fetch() ?: null;
}

/** Ids of all sub-items of an item, at any depth. */
function item_descendant_ids(int $id): array
{
    // UNION (not UNION ALL) also stops on a loop
    return array_map('intval', q('WITH RECURSIVE d(id) AS (SELECT id FROM items WHERE parent_id = ?
                                   UNION SELECT i.id FROM items i JOIN d ON i.parent_id = d.id) SELECT id FROM d', [$id])->fetchAll(PDO::FETCH_COLUMN));
}

/** Parent chain of an item, from the top-level item down to its direct parent: rows with id, name, code. */
function item_ancestors(?int $parentId): array
{
    $chain = [];
    $seen = [];
    while ($parentId !== null && !isset($seen[$parentId])) {
        $seen[$parentId] = true;
        $p = q('SELECT id, name, code, parent_id FROM items WHERE id = ?', [$parentId])->fetch();
        if (!$p) {
            break;
        }
        array_unshift($chain, $p);
        $parentId = $p['parent_id'] !== null ? (int)$p['parent_id'] : null;
    }
    return $chain;
}

/** Why $parent cannot be the parent of item $itemId (0 = new item) in this collection; null = it can. */
function item_parent_error(int $itemId, array $parent, ?int $collectionId): ?string
{
    if ($itemId && (int)$parent['id'] === $itemId) {
        return 'An item cannot be part of itself.';
    }
    if ($itemId && in_array((int)$parent['id'], item_descendant_ids($itemId), true)) {
        return '“' . $parent['name'] . '” is part of this item - that would create a loop.';
    }
    if (item_collection_id($parent) !== $collectionId) {
        return '“' . $parent['name'] . '” belongs to another collection.';
    }
    $parentCategory = array_key_exists('category_id', $parent) ? $parent['category_id']
        : q('SELECT category_id FROM items WHERE id = ?', [(int)$parent['id']])->fetchColumn();
    if (!category_feature($parentCategory !== null && $parentCategory !== false ? (int)$parentCategory : null, 'feat_subitems')) {
        return '“' . $parent['name'] . '” cannot have sub-items (switched off for its category).';
    }
    return null;
}

/** Give all sub-items (any depth) the location of the item; each moved sub-item gets an audit entry. */
function item_sync_locations(int $id): void
{
    $loc = q('SELECT location_id FROM items WHERE id = ?', [$id])->fetchColumn();
    foreach (item_descendant_ids($id) as $sub) {
        $before = item_snapshot($sub);
        if (q("UPDATE items SET location_id = ?, updated_at = datetime('now', 'localtime') WHERE id = ? AND location_id IS NOT ?", [$loc, $sub, $loc])->rowCount()) {
            audit_item_update($sub, $before);
        }
    }
}

/** Before items are deleted: their sub-items that are not deleted too become top-level items (same location). */
function item_detach_children(array $ids): void
{
    $in = implode(',', array_map('intval', $ids));
    if ($in === '') {
        return;
    }
    foreach (q("SELECT id FROM items WHERE parent_id IN ($in) AND id NOT IN ($in)")->fetchAll(PDO::FETCH_COLUMN) as $sub) {
        $before = item_snapshot((int)$sub);
        q("UPDATE items SET parent_id = NULL, updated_at = datetime('now', 'localtime') WHERE id = ?", [$sub]);
        audit_item_update((int)$sub, $before);
    }
}

/** After items moved to another collection: links between items of different collections are removed (with audit entries). */
function item_fix_collection_links(): void
{
    foreach (q('SELECT i.id FROM items i JOIN items p ON p.id = i.parent_id WHERE i.collection_id IS NOT p.collection_id')->fetchAll(PDO::FETCH_COLUMN) as $sub) {
        $before = item_snapshot((int)$sub);
        q("UPDATE items SET parent_id = NULL, updated_at = datetime('now', 'localtime') WHERE id = ?", [$sub]);
        audit_item_update((int)$sub, $before);
    }
}

/** <datalist> for "Part of" inputs (value = ID, label = name): items of a collection, or (false) all items the user sees. */
function item_parent_datalist(int|false|null $collectionId, int $excludeId = 0): string
{
    $rows = $collectionId === false
        ? q('SELECT code, name FROM items i WHERE ' . collection_scope_sql() . ' AND id <> ? ORDER BY name COLLATE NOCASE', [$excludeId])->fetchAll()
        : q('SELECT code, name FROM items WHERE collection_id IS ? AND id <> ? ORDER BY name COLLATE NOCASE', [$collectionId, $excludeId])->fetchAll();
    return '<datalist id="item-parent-list">'
        . implode('', array_map(fn($r) => '<option value="' . h($r['code']) . '" label="' . h($r['name']) . '">', $rows))
        . '</datalist>';
}

/**
 * Puts sub-items right after their parent when the parent is in the same list, keeping the list's order otherwise.
 * Adds '_depth' to each row (0 = top level). Sub-items whose parent is not in the list stay top level.
 */
function items_nest(array $items): array
{
    $inList = array_flip(array_map(fn($it) => (int)$it['id'], $items));
    $byParent = [];
    foreach ($items as $it) {
        $p = $it['parent_id'] !== null && isset($inList[(int)$it['parent_id']]) ? (int)$it['parent_id'] : 0;
        $byParent[$p][] = $it;
    }
    $ordered = [];
    $seen = [];
    $walk = function (int $parent, int $depth) use (&$walk, &$ordered, &$seen, $byParent) {
        foreach ($byParent[$parent] ?? [] as $it) {
            if (isset($seen[(int)$it['id']])) continue;
            $seen[(int)$it['id']] = true;
            $ordered[] = $it + ['_depth' => $depth];
            $walk((int)$it['id'], $depth + 1);
        }
    };
    $walk(0, 0);
    foreach ($items as $it) { // safety net (parent loops): nothing gets lost
        if (!isset($seen[(int)$it['id']])) $ordered[] = $it + ['_depth' => 0];
    }
    return $ordered;
}

/** Inline style indenting a nested row's name cell (see items_nest()). */
function nest_indent_attr(array $it): string
{
    return !empty($it['_depth']) ? ' style="padding-left: calc(1rem + ' . ((int)$it['_depth'] * 1.75) . 'rem)"' : '';
}

/** "↳" marker for a nested row. */
function nest_marker(array $it): string
{
    return !empty($it['_depth']) ? '<span class="muted" aria-hidden="true">↳</span>' : '';
}

/** Family hint for a list row: a nested row skips the (redundant) "part of" line, its parent is the row above. */
function item_nested_family_hint(array $it, array $info): string
{
    return item_family_hint(!empty($it['_depth']) ? ['parent_id' => null] + $it : $it, $info);
}

/** For a list of items: parent rows by parent id, and the number of direct sub-items by item id. */
function item_family_info(array $items): array
{
    $ids = implode(',', array_map(fn($it) => (int)$it['id'], $items));
    $parentIds = implode(',', array_unique(array_map('intval', array_filter(array_column($items, 'parent_id')))));
    return [
        'parents' => $parentIds !== '' ? q("SELECT id, name, code FROM items WHERE id IN ($parentIds)")->fetchAll(PDO::FETCH_UNIQUE) : [],
        'counts'  => $ids !== '' ? q("SELECT parent_id, COUNT(*) FROM items WHERE parent_id IN ($ids) GROUP BY parent_id")->fetchAll(PDO::FETCH_KEY_PAIR) : [],
    ];
}

/** "↳ part of X" / "N sub-items" hint under an item's name in lists. */
function item_family_hint(array $it, array $info): string
{
    $out = '';
    $parent = $it['parent_id'] !== null ? ($info['parents'][(int)$it['parent_id']] ?? null) : null;
    if ($parent) {
        $out .= '<div class="muted small">↳ part of <a href="' . url('item', ['id' => (int)$it['parent_id']]) . '">' . h($parent['name']) . '</a></div>';
    }
    if ($n = (int)($info['counts'][(int)$it['id']] ?? 0)) {
        $out .= '<div class="muted small"><a href="' . url('item', ['id' => (int)$it['id']]) . '#sub-items">' . $n . ' sub-item' . ($n === 1 ? '' : 's') . '</a></div>';
    }
    return $out;
}

/* ---------- Item filters (shared by the item list and the export) ---------- */

/**
 * Fields usable in filter conditions: key => [label, kind, sql, options, custom].
 * Built-in fields use their column name as key, custom fields "cf<id>".
 */
function item_filter_fields(): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $cache = [];
    $builtin = [
        'name'           => ['Name', 'text'],
        'code'           => ['ID', 'text'],
        'brand'          => ['Brand', 'text'],
        'model'          => ['Model', 'text'],
        'type'           => ['Type', 'text'],
        'purchase_from'  => ['Purchased from', 'text'],
        'purchase_price' => ['Purchase price', 'number'],
        'quantity'       => ['Quantity', 'number'],
        'buy_date'       => ['Purchase date', 'date'],
        'best_before'    => ['Best before', 'date'],
        'unit'           => ['Unit', 'text'],
        'insert_date'    => ['Added on', 'date'],
        'comment'        => ['Comment', 'text'],
    ];
    foreach ($builtin as $col => [$label, $kind]) {
        $cache[$col] = ['label' => $label, 'group' => null, 'kind' => $kind, 'sql' => "i.$col", 'options' => [], 'custom' => false];
    }
    // name of the parent item ("is empty" = top-level items only)
    $cache['parent'] = ['label' => 'Part of', 'group' => null, 'kind' => 'text', 'sql' => '(SELECT p.name FROM items p WHERE p.id = i.parent_id)', 'options' => [], 'custom' => false];
    foreach (custom_fields_all() as $cf) {
        $kind = in_array($cf['field_type'], ['number', 'date', 'checkbox', 'select'], true) ? $cf['field_type'] : 'text';
        $mac = $cf['field_type'] === 'mac';
        $value = $cf['field_type'] !== 'nic' && field_is_list($cf) // several values: all of them, as "a; b" (see the view item_field_entries)
            ? "(SELECT group_concat(e.value, '; ') FROM item_field_entries e WHERE e.item_id = i.id AND e.field_id = " . (int)$cf['id'] . ')'
            : '(SELECT v.value FROM item_field_values v WHERE v.item_id = i.id AND v.field_id = ' . (int)$cf['id'] . ')';
        $cache['cf' . (int)$cf['id']] = [
            'label'   => $cf['name'],
            'group'   => $cf['category_name'],
            'kind'    => $kind,
            // MAC addresses are compared without separators, so "aabbcc", "aa-bb-cc" and "AA:BB:CC" all match
            'sql'     => $mac ? "REPLACE($value, ':', '')" : $value,
            'mac'     => $mac,
            'ip'      => $cf['field_type'] === 'ip',
            'options' => $kind === 'select' ? field_options($cf) : [],
            'custom'  => true,
        ];
    }
    return $cache;
}

/** Operators available for a field kind: op => label. */
function item_filter_ops(string $kind): array
{
    return match ($kind) {
        'select'   => ['eq' => 'is', 'neq' => 'is not', 'empty' => 'is empty', 'set' => 'is set'],
        'number'   => ['eq' => '=', 'lt' => '<', 'gt' => '>', 'empty' => 'is empty', 'set' => 'is set'],
        'date'     => ['eq' => 'is', 'lt' => 'before', 'gt' => 'after', 'empty' => 'is empty', 'set' => 'is set'],
        'checkbox' => ['yes' => 'is checked', 'no' => 'is not checked'],
        default    => ['contains' => 'contains', 'not_contains' => "doesn't contain", 'starts' => 'starts with', 'ends' => 'ends with',
                       'eq' => 'is', 'neq' => 'is not', 'empty' => 'is empty', 'set' => 'is set'],
    };
}

/** Operators that don't take a value. */
const FILTER_OPS_NO_VALUE = ['empty', 'set', 'yes', 'no'];

/** Read the filter parameters from a request array (usually $_GET). */
function item_filter_input(array $in): array
{
    $fields = item_filter_fields();
    $conds = [];
    if (isset($in['ff']) && !is_array($in['ff'])) {
        // Old single custom-field filter (?ff=<id>&fv=<value>), kept for bookmarks and stored bulk-edit filters
        $key = 'cf' . (int)$in['ff'];
        $v = trim((string)($in['fv'] ?? ''));
        if (isset($fields[$key]) && $v !== '') {
            $op = match ($fields[$key]['kind']) {
                'checkbox' => $v === '1' ? 'yes' : 'no',
                'select'   => 'eq',
                default    => 'contains',
            };
            $conds[] = ['f' => $key, 'op' => $op, 'v' => in_array($op, FILTER_OPS_NO_VALUE, true) ? '' : $v];
        }
    } else {
        foreach ((array)($in['ff'] ?? []) as $i => $key) {
            $key = (string)$key;
            $op = (string)($in['op'][$i] ?? '');
            $v = trim((string)($in['fv'][$i] ?? ''));
            if (!isset($fields[$key]) || !isset(item_filter_ops($fields[$key]['kind'])[$op])) {
                continue;
            }
            if (in_array($op, FILTER_OPS_NO_VALUE, true)) {
                $v = '';
            } elseif ($v === '' || ($fields[$key]['kind'] === 'number' && !is_numeric($v))) {
                continue;
            }
            $conds[] = ['f' => $key, 'op' => $op, 'v' => $v];
        }
    }

    $photo = (string)($in['photo'] ?? '');
    $status = (string)($in['status'] ?? '');
    $charge = (string)($in['charge'] ?? '');
    return [
        'status'   => in_array($status, ['active', 'inactive', 'missing', 'retired', 'all'], true) ? $status : '',
        'charge'   => $charge === 'me' ? (int)(current_user()['id'] ?? 0) : (int)$charge, // person in charge (user id), 0 = any
        'q'        => trim((string)($in['q'] ?? '')),
        'location' => (int)($in['location'] ?? 0),
        'category' => (string)($in['category'] ?? ''), // '' = all, 'none' = without category, or id
        'tag'      => trim((string)($in['tag'] ?? '')),
        'photo'    => in_array($photo, ['yes', 'no'], true) ? $photo : '',
        'conds'    => $conds,                         // field conditions, all must match
    ];
}

function item_filter_active(array $f): bool
{
    return $f['q'] !== '' || $f['location'] || $f['category'] !== '' || $f['tag'] !== '' || $f['photo'] !== '' || $f['status'] !== '' || $f['charge'] || $f['conds'];
}

/** Build [whereSql, params] for the given filters, always limited to the active collection. */
function item_filter_sql(array $f, ?string $scope = null): array // $scope: instead of the current user's collections (share.php)
{
    $where = [$scope ?? collection_scope_sql('i', in_array($f['status'], ['retired', 'all'], true))];
    $params = [];

    if ($f['q'] !== '') {
        $any = ['i.name LIKE :q', 'i.code LIKE :q', 'i.brand LIKE :q', 'i.model LIKE :q', 'i.type LIKE :q', 'i.purchase_from LIKE :q', 'i.comment LIKE :q',
                'EXISTS (SELECT 1 FROM item_journal j WHERE j.item_id = i.id AND j.text LIKE :q)',
                'EXISTS (SELECT 1 FROM item_field_values v WHERE v.item_id = i.id AND v.value LIKE :q)',
                'EXISTS (SELECT 1 FROM item_tags it JOIN tags tg ON tg.id = it.tag_id WHERE it.item_id = i.id AND tg.name LIKE :q)'];
        $params['q'] = '%' . $f['q'] . '%';
        // Search text that looks like (part of) a MAC address, in any notation: also match MAC fields without separators
        $hex = preg_replace('/[\s:.\-]/', '', $f['q']);
        if (preg_match('/^[0-9A-Fa-f]{2,12}$/', $hex)) {
            $any[] = "EXISTS (SELECT 1 FROM item_addresses a WHERE a.item_id = i.id AND a.kind = 'mac' AND REPLACE(a.value, ':', '') LIKE :qmac)";
            $params['qmac'] = '%' . $hex . '%';
        }
        // A complete IP address (any notation, e.g. IPv6 written out): items whose IP field is that address
        // or a network (/prefix) containing it
        $ip = str_contains($f['q'], '/') ? null : ip_normalize($f['q']);
        if ($ip !== null) {
            $ids = [];
            foreach (q("SELECT item_id, value FROM item_addresses WHERE kind = 'ip'")->fetchAll() as $r) { // IP, NIC fields, several values
                if (ip_matches($ip, (string)$r['value'])) {
                    $ids[] = (int)$r['item_id'];
                }
            }
            if ($ids) {
                $any[] = 'i.id IN (' . implode(',', array_unique($ids)) . ')';
            }
        }
        $where[] = '(' . implode(' OR ', $any) . ')';
    }
    if ($f['location'] && isset(locations_all()[$f['location']])) {
        $where[] = 'i.location_id IN (' . implode(',', array_map('intval', location_descendants($f['location']))) . ')';
    }
    if ($f['category'] === 'none') {
        $where[] = 'i.category_id IS NULL';
    } elseif ((int)$f['category'] > 0) {
        $where[] = 'i.category_id = :category';
        $params['category'] = (int)$f['category'];
    }
    if ($f['tag'] !== '') {
        $where[] = 'EXISTS (SELECT 1 FROM item_tags it JOIN tags tg ON tg.id = it.tag_id WHERE it.item_id = i.id AND tg.name = :tag)';
        $params['tag'] = $f['tag'];
    }
    if ($f['photo'] !== '') {
        $where[] = ($f['photo'] === 'no' ? 'NOT ' : '') . 'EXISTS (SELECT 1 FROM item_images im WHERE im.item_id = i.id)';
    }
    if ($f['status'] === 'retired') {
        $where[] = 'i.retired_on IS NOT NULL';
    } elseif ($f['status'] === 'missing') {
        $where[] = 'i.missing_since IS NOT NULL';
    } elseif ($f['status'] === 'active' || $f['status'] === 'inactive') {
        $where[] = 'i.active = ' . ($f['status'] === 'active' ? 1 : 0);
    }
    if ($f['charge']) {
        $where[] = charge_sql($f['charge']);
    }

    $fields = item_filter_fields();
    foreach ($f['conds'] as $n => $c) {
        $field = $fields[$c['f']];
        $e = $field['sql'];
        $p = ":c$n";
        if (!empty($field['mac'])) {
            $c['v'] = preg_replace('/[\s:.\-]/', '', $c['v']); // compared without separators, see item_filter_fields()
        } elseif (!empty($field['ip']) && ($ip = ip_normalize($c['v'])) !== null) {
            $c['v'] = $ip; // a complete address in another notation (e.g. IPv6 written out) → as saved
        }
        $isSet = "COALESCE(TRIM($e), '') <> ''";
        $esc = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $c['v']);
        $num = $field['kind'] === 'number';
        $val = $num ? (float)$c['v'] : $c['v'];
        $cmp = $num ? "CAST($e AS REAL)" : $e;
        [$sql, $bind] = match ($c['op']) {
            'empty'        => ["NOT $isSet", null],
            'set'          => [$isSet, null],
            'yes'          => ["COALESCE($e, '') = '1'", null],
            'no'           => ["COALESCE($e, '') <> '1'", null],
            'contains'     => ["$e LIKE $p ESCAPE '\\'", "%$esc%"],
            'not_contains' => ["COALESCE($e, '') NOT LIKE $p ESCAPE '\\'", "%$esc%"],
            'starts'       => ["$e LIKE $p ESCAPE '\\'", "$esc%"],
            'ends'         => ["$e LIKE $p ESCAPE '\\'", "%$esc"],
            'eq'           => [$num ? "($isSet AND $cmp = $p)" : "$e = $p COLLATE NOCASE", $val],
            'neq'          => [$num ? "(NOT $isSet OR $cmp <> $p)" : "COALESCE($e, '') <> $p COLLATE NOCASE", $val],
            'lt'           => ["($isSet AND $cmp < $p)", $val],
            'gt'           => ["($isSet AND $cmp > $p)", $val],
        };
        $where[] = $sql;
        if ($bind !== null) {
            $params["c$n"] = $bind;
        }
    }
    return ['WHERE ' . implode(' AND ', $where), $params];
}

/** Human-readable description of the active filters (e.g. for the export subtitle). */
function item_filter_describe(array $f): array
{
    $info = [];
    if ($f['q'] !== '') {
        $info[] = 'Search: "' . $f['q'] . '"';
    }
    if ($f['location']) {
        $info[] = 'Location: ' . location_path_text($f['location']) . ' (incl. sub-locations)';
    }
    if ($f['category'] === 'none') {
        $info[] = 'Category: none';
    } elseif ((int)$f['category']) {
        $info[] = 'Category: ' . q('SELECT name FROM item_categories WHERE id = ?', [(int)$f['category']])->fetchColumn();
    }
    if ($f['tag'] !== '') {
        $info[] = 'Tag: #' . $f['tag'];
    }
    if ($f['photo'] !== '') {
        $info[] = $f['photo'] === 'yes' ? 'With photo' : 'Without photo';
    }
    if ($f['status'] !== '') {
        $info[] = ['active' => 'Active items', 'inactive' => 'Inactive items', 'missing' => 'Missing items', 'retired' => 'Retired items', 'all' => 'Including retired items'][$f['status']];
    }
    if ($f['charge']) {
        $info[] = 'In charge: ' . (people_all()[$f['charge']]['name'] ?? '?');
    }
    $fields = item_filter_fields();
    foreach ($f['conds'] as $c) {
        $field = $fields[$c['f']];
        $info[] = $field['label'] . ' ' . item_filter_ops($field['kind'])[$c['op']] . ($c['v'] !== '' ? ' "' . $c['v'] . '"' : '');
    }
    return $info;
}

/** One condition row of the filter form: field, operator, value. */
function item_filter_cond_row(int $i, array $c): string
{
    $fields = item_filter_fields();
    $kind = $fields[$c['f']]['kind'] ?? 'text';
    $off = $c['f'] === '' ? ' disabled' : '';
    $groups = [];
    foreach ($fields as $key => $fd) {
        $groups[$fd['custom'] ? 'Custom fields' : 'Item fields'][$key] = $fd;
    }
    ob_start(); ?>
    <div class="cond-row">
        <select name="ff[<?= $i ?>]" class="cf-field">
            <option value="">Field…</option>
            <?php foreach ($groups as $glabel => $gfields): ?>
                <optgroup label="<?= h($glabel) ?>">
                    <?php foreach ($gfields as $key => $fd): ?>
                        <option value="<?= h($key) ?>" data-kind="<?= h($fd['kind']) ?>"<?= $fd['options'] ? ' data-options="' . h(json_encode($fd['options'], JSON_INVALID_UTF8_SUBSTITUTE)) . '"' : '' ?><?= $c['f'] === $key ? ' selected' : '' ?>>
                            <?= h($fd['label']) ?><?= $fd['group'] ? ' (' . h($fd['group']) . ')' : '' ?>
                        </option>
                    <?php endforeach; ?>
                </optgroup>
            <?php endforeach; ?>
        </select>
        <select name="op[<?= $i ?>]" class="cf-op"<?= $off ?>>
            <?php foreach (item_filter_ops($kind) as $op => $label): ?>
                <option value="<?= h($op) ?>"<?= $c['op'] === $op ? ' selected' : '' ?>><?= h($label) ?></option>
            <?php endforeach; ?>
        </select>
        <input type="text" name="fv[<?= $i ?>]" class="cf-value" value="<?= h($c['v']) ?>" placeholder="value…"<?= $off ?>>
        <button type="button" class="btn btn-ghost cf-remove" title="Remove condition">✕</button>
    </div>
    <?php
    return ob_get_clean();
}

/**
 * Filter form controls (without <form>), used on the item list and the export page: a search bar with the
 * given action buttons, and a foldable panel with the other filters and the field conditions.
 */
function item_filter_controls(array $f, string $actions = '', bool $open = false): string
{
    $categories = item_categories_all();
    $opsByKind = [];
    foreach (['text', 'select', 'number', 'date', 'checkbox'] as $kind) {
        $opsByKind[$kind] = item_filter_ops($kind);
    }
    $conds = $f['conds'] ?: [['f' => '', 'op' => '', 'v' => '']];
    // filters inside the panel that are in use (shown on the fold toggle, and the panel starts open)
    $inPanel = ($f['location'] ? 1 : 0) + ($f['category'] !== '' ? 1 : 0) + ($f['tag'] !== '' ? 1 : 0) + ($f['photo'] !== '' ? 1 : 0) + ($f['status'] !== '' ? 1 : 0) + ($f['charge'] ? 1 : 0) + count($f['conds']);
    ob_start(); ?>
    <div class="filter-bar">
        <input type="search" name="q" value="<?= h($f['q']) ?>" placeholder="Search name, ID, brand, type, tags, custom fields…" aria-label="Search">
        <?= $actions ?>
    </div>
    <details class="filter-panel"<?= $inPanel || $open ? ' open' : '' ?>>
        <summary>More filters<?php if ($inPanel): ?> <span class="count"><?= $inPanel ?> active</span><?php endif; ?></summary>
        <div class="filter-grid">
            <label>Location
                <select name="location">
                    <option value="">All locations</option>
                    <?= location_options($f['location'] ?: null) ?>
                </select>
            </label>
            <label>Category
                <select name="category">
                    <option value="">All categories</option>
                    <option value="none"<?= $f['category'] === 'none' ? ' selected' : '' ?>>(no category)</option>
                    <?php foreach ($categories as $t): ?>
                        <option value="<?= (int)$t['id'] ?>"<?= (int)$f['category'] === (int)$t['id'] ? ' selected' : '' ?>><?= h($t['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <?php if ($allTags = tags_all()): ?>
                <label>Tag
                    <select name="tag">
                        <option value="">All tags</option>
                        <?php foreach ($allTags as $tn => $cnt): ?>
                            <option value="<?= h($tn) ?>"<?= mb_strtolower($f['tag']) === mb_strtolower($tn) ? ' selected' : '' ?>>#<?= h($tn) ?> (<?= (int)$cnt ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </label>
            <?php endif; ?>
            <label>Photo
                <select name="photo">
                    <option value="">Any</option>
                    <option value="yes"<?= $f['photo'] === 'yes' ? ' selected' : '' ?>>With photo</option>
                    <option value="no"<?= $f['photo'] === 'no' ? ' selected' : '' ?>>Without photo</option>
                </select>
            </label>
            <label>Status
                <select name="status">
                    <option value="">In use (active and inactive)</option>
                    <option value="active"<?= $f['status'] === 'active' ? ' selected' : '' ?>>Active</option>
                    <option value="inactive"<?= $f['status'] === 'inactive' ? ' selected' : '' ?>>Inactive</option>
                    <option value="missing"<?= $f['status'] === 'missing' ? ' selected' : '' ?>>Missing (can't find them)</option>
                    <option value="retired"<?= $f['status'] === 'retired' ? ' selected' : '' ?>>Retired (sold, given away, …)</option>
                    <option value="all"<?= $f['status'] === 'all' ? ' selected' : '' ?>>All, including retired</option>
                </select>
            </label>
            <label>In charge
                <?= charge_select('charge', $f['charge'] ?: null, null, 'Anyone') ?>
            </label>
        </div>
        <div class="filter-sub">Field conditions <span class="muted">(all must match)</span></div>
        <div class="cond-list" data-ops="<?= h(json_encode($opsByKind)) ?>">
            <?php foreach (array_values($conds) as $i => $c): ?>
                <?= item_filter_cond_row($i, $c) ?>
            <?php endforeach; ?>
            <button type="button" class="btn btn-sm cf-add">+ Add condition</button>
        </div>
    </details>
    <script>
        // Field conditions: the operator list and value input adapt to the chosen field; rows can be added and removed
        document.querySelectorAll('.cond-list').forEach(function (list) {
            var ops = JSON.parse(list.dataset.ops), next = list.querySelectorAll('.cond-row').length;
            function sync(row) {
                var sel = row.querySelector('.cf-field'), opt = sel.options[sel.selectedIndex];
                var kind = opt.dataset.kind || 'text', opSel = row.querySelector('.cf-op');
                var cur = row.querySelector('.cf-value'), val = cur.value, op = opSel.value;
                opSel.innerHTML = '';
                Object.keys(ops[kind]).forEach(function (k) { var o = new Option(ops[kind][k], k); o.selected = k === op; opSel.add(o); });
                var noValue = ['empty', 'set', 'yes', 'no'].indexOf(opSel.value) >= 0, el;
                if (kind === 'select') {
                    el = document.createElement('select');
                    JSON.parse(opt.dataset.options || '[]').forEach(function (v) { var o = new Option(v, v); o.selected = v === val; el.add(o); });
                } else {
                    el = document.createElement('input');
                    el.type = kind === 'number' ? 'number' : kind === 'date' ? 'date' : 'text';
                    if (kind === 'number') el.step = 'any';
                    el.placeholder = 'value…';
                    el.value = val;
                }
                el.name = cur.name;
                el.className = 'cf-value';
                el.hidden = noValue;
                el.disabled = noValue || !sel.value;
                opSel.disabled = !sel.value;
                cur.replaceWith(el);
            }
            list.addEventListener('change', function (e) {
                if (e.target.matches('.cf-field, .cf-op')) sync(e.target.closest('.cond-row'));
            });
            list.addEventListener('click', function (e) {
                var row = e.target.closest('.cond-row');
                if (e.target.matches('.cf-remove')) {
                    if (list.querySelectorAll('.cond-row').length > 1) {
                        row.remove();
                    } else {
                        row.querySelector('.cf-field').value = '';
                        row.querySelector('.cf-value').value = '';
                        sync(row);
                    }
                } else if (e.target.matches('.cf-add')) {
                    var tpl = list.querySelector('.cond-row').cloneNode(true), n = next++;
                    tpl.querySelectorAll('[name]').forEach(function (el) { el.name = el.name.replace(/\[\d+\]/, '[' + n + ']'); });
                    tpl.querySelector('.cf-field').value = '';
                    tpl.querySelector('.cf-value').value = '';
                    list.insertBefore(tpl, e.target);
                    sync(tpl);
                }
            });
            // Rows without a field are left out of the URL
            var form = list.closest('form');
            if (form) form.addEventListener('submit', function () {
                var empty = Array.prototype.filter.call(list.querySelectorAll('.cf-field'), function (s) { return !s.value; });
                empty.forEach(function (s) { s.disabled = true; });
                setTimeout(function () { empty.forEach(function (s) { s.disabled = false; }); });
            });
            list.querySelectorAll('.cond-row').forEach(sync);
        });
    </script>
    <?php
    return ob_get_clean();
}

/* ---------- Duplicate IP / MAC addresses ---------- */

/**
 * Other items (that the user can see) with the same IP or MAC address as this item, in any IP / MAC field:
 * [field id => [['id' => …, 'name' => …], …]]. MACs are compared without separators; empty IPs (DHCP) and networks are skipped.
 */
function item_address_duplicates(int $itemId): array
{
    $out = [];
    // every address of the item's IP, MAC and NIC fields (several per field possible, see the view item_addresses)
    $own = q("SELECT field_id, kind AS field_type, value FROM item_addresses WHERE item_id = ?", [$itemId])->fetchAll();
    foreach ($own as $o) {
        if ($o['field_type'] === 'mac') {
            $mac = mac_normalize((string)$o['value']);
            if ($mac === null) {
                continue;
            }
            $match = "REPLACE(UPPER(a.value), ':', '') = ?";
            $key = str_replace(':', '', $mac);
        } else {
            if (str_contains((string)$o['value'], '/') || ($key = ip_normalize((string)$o['value'])) === null) {
                continue;
            }
            $match = 'a.value = ?';
        }
        $others = q("SELECT DISTINCT i.id, i.name, i.collection_id FROM item_addresses a
                     JOIN items i ON i.id = a.item_id AND i.retired_on IS NULL
                     WHERE a.kind = ? AND a.item_id <> ? AND $match ORDER BY i.name COLLATE NOCASE", [$o['field_type'], $itemId, $key])->fetchAll();
        $others = array_values(array_filter($others, fn($r) => can_view_collection(item_collection_id($r))));
        if ($others) {
            $out[(int)$o['field_id']] = array_values(array_column(array_merge($out[(int)$o['field_id']] ?? [], $others), null, 'id'));
        }
    }
    return $out;
}

/** All IP / MAC addresses used by more than one item: list of ['kind' => 'IP'|'MAC', 'value' => …, 'items' => [[id, name], …]]. */
function address_duplicates_all(): array
{
    $groups = [];
    $sql = [
        'MAC' => ["REPLACE(UPPER(v.value), ':', '')", "v.kind = 'mac'"],
        'IP'  => ['v.value', "v.kind = 'ip' AND v.value NOT LIKE '%/%'"],
    ];
    foreach ($sql as $kind => [$key, $where]) {
        $rows = q("SELECT $key AS k, MIN(v.value) AS value, GROUP_CONCAT(DISTINCT i.id) AS ids FROM item_addresses v
                   JOIN items i ON i.id = v.item_id AND i.retired_on IS NULL
                   WHERE $where AND v.value <> '' GROUP BY k HAVING COUNT(DISTINCT v.item_id) > 1 ORDER BY k")->fetchAll();
        foreach ($rows as $r) {
            $ids = array_map('intval', explode(',', $r['ids']));
            $items = q('SELECT id, name FROM items WHERE id IN (' . implode(',', $ids) . ') ORDER BY name COLLATE NOCASE')->fetchAll();
            $groups[] = ['kind' => $kind, 'value' => $kind === 'MAC' ? (mac_normalize($r['value']) ?? $r['value']) : $r['value'], 'items' => $items];
        }
    }
    return $groups;
}
