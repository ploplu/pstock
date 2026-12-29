<?php
require __DIR__ . '/lib/bootstrap.php';

// Saved filters (lib/filters.php): save the current query under a name, delete, show on the dashboard or not
if (is_post() && in_array($_POST['action'] ?? '', ['filter_save', 'filter_delete', 'filter_dashboard', 'filter_share_on', 'filter_share_off'], true)) {
    $action = $_POST['action'];
    if ($action === 'filter_save') {
        $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 60);
        $query = saved_filter_query((array)json_decode((string)($_POST['query'] ?? '{}'), true));
        if ($name === '') {
            flash(t('Give the filter a name.'), 'error');
        } else {
            q('INSERT INTO saved_filters (user_id, shared, name, query, on_dashboard) VALUES (?, ?, ?, ?, ?)',
                [current_user()['id'], isset($_POST['shared']) ? 1 : 0, $name, $query, isset($_POST['on_dashboard']) ? 1 : 0]);
            flash(t('Filter “{name}” saved.', ['name' => $name]));
        }
        redirect(url('items') . ($query !== '' ? '?' . $query : '?all=1'));
    }
    $sf = q('SELECT * FROM saved_filters WHERE id = ?', [(int)($_POST['id'] ?? 0)])->fetch();
    if ($sf && saved_filter_can_edit($sf)) {
        if ($action === 'filter_share_on' || $action === 'filter_share_off') {
            $token = $action === 'filter_share_on' ? bin2hex(random_bytes(16)) : null;
            q('UPDATE saved_filters SET share_token = ? WHERE id = ?', [$token, (int)$sf['id']]);
            audit('setting', 'setting', null, 'Saved filter “' . $sf['name'] . '”', ['Share link' => [$sf['share_token'] ? 'on' : 'off', $token ? 'on' : 'off']]);
            flash($token ? t('Share link created. Anyone with the link can see the items of this filter (names and quantities only).') : t('Sharing stopped: the link no longer works.'));
            redirect(saved_filter_url($sf));
        }
        if ($action === 'filter_delete') {
            q('DELETE FROM saved_filters WHERE id = ?', [(int)$sf['id']]);
            flash(t('Filter “{name}” deleted.', ['name' => $sf['name']]));
        } else {
            q('UPDATE saved_filters SET on_dashboard = 1 - on_dashboard WHERE id = ?', [(int)$sf['id']]);
        }
    }
    redirect(($_POST['back'] ?? '') === 'dashboard' ? ROOT : url('items'));
}

// Columns of the list (besides the name), chosen per user ("Columns" menu); custom fields of the same name share a column
$stdCols = [
    'brand' => 'Brand', 'model' => 'Model', 'type' => 'Type', 'category' => 'Category', 'location' => 'Location',
    'quantity' => 'Quantity', 'best_before' => 'Best before', 'buy_date' => 'Purchased', 'purchase_from' => 'Purchased from',
    'purchase_price' => 'Price', 'insert_date' => 'Added', 'updated_at' => 'Changed',
];
$defaultCols = ['brand', 'type', 'category', 'location', 'buy_date', 'insert_date'];
// custom fields offered: those that apply to items in the current collection(s)
$combos = q('SELECT DISTINCT i.category_id, i.collection_id FROM items i WHERE ' . collection_scope_sql())->fetchAll();
$fieldCols = custom_field_columns(array_filter(custom_fields_all(), function ($f) use ($combos) {
    foreach ($combos as $c) {
        if (custom_field_applies($f, $c['category_id'] !== null ? (int)$c['category_id'] : null, $c['collection_id'] !== null ? (int)$c['collection_id'] : null)) {
            return true;
        }
    }
    return false;
}));
// standard fields hidden (Admin → Item fields) for the kinds of all collections in view lose their column; the choice
// stays saved for when another collection is active
$viewKinds = array_unique(array_map(fn($c) => collection_kind($c['collection_id'] !== null ? (int)$c['collection_id'] : null), $combos))
    ?: [collection_kind(active_collection_id())];
$stdCols = array_filter($stdCols, fn($k) => !in_array($k, ITEM_FIELDS_HIDEABLE, true)
    || array_filter($viewKinds, fn($kind) => !item_field_hidden($k, $kind)), ARRAY_FILTER_USE_KEY);
$colsKey = 'items_cols_u' . (int)current_user()['id'];
if (is_post() && ($_POST['action'] ?? '') === 'columns') {
    $chosen = array_values(array_filter((array)($_POST['cols'] ?? []), 'is_string'));
    $valid = array_merge(array_keys($stdCols), array_keys($fieldCols));
    $old = json_decode((string)setting_get($colsKey, ''), true);
    // custom fields not offered in this collection stay chosen for when another collection is active
    $keep = array_values(array_unique(array_merge(array_intersect($valid, $chosen), is_array($old) ? array_diff(array_filter($old, 'is_string'), $valid) : [])));
    setting_set($colsKey, isset($_POST['reset']) || $keep === $defaultCols ? null : json_encode($keep));
    $back = (string)($_POST['back'] ?? '');
    redirect(url('items') . ($back !== '' ? '?' . $back : ''));
}
$saved = json_decode((string)setting_get($colsKey, ''), true);
$cols = array_values(array_intersect(array_merge(array_keys($stdCols), array_keys($fieldCols)), is_array($saved) ? $saved : $defaultCols));

$filter = item_filter_input($_GET);
$search = $filter['q'];
$page   = max(1, (int)($_GET['page'] ?? 1));
$perPage = (int)cfg('per_page');

$sortMap = [
    'name'           => 'i.name COLLATE NOCASE',
    'brand'          => 'i.brand COLLATE NOCASE',
    'model'          => 'i.model COLLATE NOCASE',
    'type'           => 'i.type COLLATE NOCASE',
    'category'       => 't.name COLLATE NOCASE',
    'quantity'       => 'i.quantity',
    'buy_date'       => 'i.buy_date',
    'purchase_from'  => 'i.purchase_from COLLATE NOCASE',
    'purchase_price' => 'i.purchase_price',
    'insert_date'    => 'i.insert_date',
    'updated_at'     => 'i.updated_at',
    'best_before'    => 'i.best_before IS NULL, i.best_before', // items without a date last
];
$sort = array_key_exists($_GET['sort'] ?? '', $sortMap) ? $_GET['sort'] : 'name';
$dir  = ($_GET['dir'] ?? 'asc') === 'desc' ? 'desc' : 'asc';

// Typing an item's exact ID jumps straight to it
if ($search !== '' && valid_item_code($search)) {
    $hit = q('SELECT id FROM items WHERE code = ? COLLATE NOCASE', [$search])->fetchColumn();
    if ($hit) {
        redirect(url('item', ['id' => (int)$hit]));
    }
}

// Without a search or filter nothing is listed (the filters are shown open), unless "Show all items" was clicked
// or the list is sorted / paged (links like "All items →" on the dashboard)
$listing = item_filter_active($filter) || isset($_GET['all']) || isset($_GET['sort']) || isset($_GET['page']);

[$whereSql, $params] = item_filter_sql($filter);
$total = (int)q("SELECT COUNT(*) FROM items i $whereSql", $params)->fetchColumn();
$pages = max(1, (int)ceil($total / $perPage));
$page = min($page, $pages);
$offset = ($page - 1) * $perPage;

$items = !$listing ? [] : q("SELECT i.*, t.name AS category_name, c.name AS collection_name FROM items i
            LEFT JOIN item_categories t ON t.id = i.category_id
            LEFT JOIN collections c ON c.id = i.collection_id
            $whereSql
            ORDER BY {$sortMap[$sort]} " . strtoupper($dir) . ", i.id
            LIMIT $perPage OFFSET $offset", $params)->fetchAll();
$items = items_nest($items); // sub-items right below their parent (when on the same page), indented

$itemTags = tags_for_items(array_column($items, 'id'));
$thumbs = item_first_images(array_column($items, 'id'));
require_once __DIR__ . '/lib/ean.php';
$productThumbs = ean_list_thumbs($items, $thumbs); // items with a barcode as ID but no own photo
$family = item_family_info($items); // "part of" / sub-item hints
$fieldValues = custom_field_values_for(array_column($items, 'id'),
    array_merge([], ...array_map(fn($k) => array_keys($fieldCols[$k]['fields']), array_filter($cols, fn($c) => isset($fieldCols[$c])))));

/** One cell of the list: a standard column or a custom field column. */
function items_cell(array $it, string $c, array $fieldCols, array $fieldValues): string
{
    $none = '<span class="muted">—</span>';
    $text = fn($v) => $v !== null && trim((string)$v) !== '' ? h($v) : $none;
    if (isset($fieldCols[$c])) {
        [$f, $v] = custom_field_column_cell($fieldCols[$c], $it, $fieldValues) ?? [null, null];
        return '<td>' . ($f === null ? '' : field_display($f, $v) . ($it['active'] ? date_validity_badge($f, $v) : '')) . '</td>';
    }
    return match ($c) {
        'brand', 'model', 'type', 'purchase_from' => '<td>' . $text($it[$c]) . '</td>',
        'category'       => '<td class="nowrap">' . ($it['category_name'] ? '<span class="tag">' . h($it['category_name']) . '</span>' : $none) . '</td>',
        'location'       => '<td>' . location_path($it['location_id'] !== null ? (int)$it['location_id'] : null)
            . ($it['collection_name'] && !active_collection_id() ? '<div><a class="tag tag-col tag-sm" href="' . h(url('items', [], ['use_collection' => (int)$it['collection_id']]))
                . '" title="Switch to this collection">' . h($it['collection_name']) . '</a></div>' : '') . '</td>',
        'quantity'       => '<td class="nowrap num">' . h(fmt_quantity_unit($it['quantity'], $it['unit'])) . '</td>',
        'best_before'    => '<td class="nowrap">' . ($it['best_before'] ? fmt_date($it['best_before']) . ($it['active'] ? date_validity_badge(best_before_field(), $it['best_before']) : '') : $none) . '</td>',
        'purchase_price' => '<td class="nowrap num">' . ($it['purchase_price'] !== null ? h(format_money((string)$it['purchase_price'])) : $none) . '</td>',
        'buy_date', 'insert_date' => '<td class="nowrap">' . fmt_date($it[$c]) . '</td>',
        'updated_at'     => '<td class="nowrap">' . fmt_date($it['updated_at'] !== null ? substr((string)$it['updated_at'], 0, 10) : null) . '</td>',
        default          => '<td></td>',
    };
}

function sort_link(string $key, string $label, string $sort, string $dir): string
{
    $newDir = ($sort === $key && $dir === 'asc') ? 'desc' : 'asc';
    $arrow = $sort === $key ? ($dir === 'asc' ? ' ▲' : ' ▼') : '';
    return '<a href="' . h(query_with(['sort' => $key, 'dir' => $newDir, 'page' => null])) . '">' . h($label) . $arrow . '</a>';
}

layout_header('Items', 'items');
?>
<div class="page-head">
    <h1>Items <span class="count"><?= $total ?></span>
        <?php if ($ac = active_collection()): ?><span class="muted h-sub">in <?= h($ac['name']) ?></span><?php endif; ?></h1>
    <div class="actions">
        <details class="cols-menu">
            <summary class="btn">Columns</summary>
            <form method="post" class="cols-menu-pop">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="columns">
                <input type="hidden" name="back" value="<?= h((string)($_SERVER['QUERY_STRING'] ?? '')) ?>">
                <p class="muted small">Shown in the list (just for you):</p>
                <div class="cols-menu-list">
                    <?php foreach ($stdCols as $k => $label): ?>
                        <label class="check"><input type="checkbox" name="cols[]" value="<?= $k ?>"<?= in_array($k, $cols, true) ? ' checked' : '' ?>> <?= h($label) ?></label>
                    <?php endforeach; ?>
                </div>
                <?php if ($fieldCols): ?>
                    <p class="muted small">Custom fields:</p>
                    <div class="cols-menu-list">
                        <?php foreach ($fieldCols as $k => $fc): ?>
                            <label class="check"><input type="checkbox" name="cols[]" value="<?= h($k) ?>"<?= in_array($k, $cols, true) ? ' checked' : '' ?>> <?= h($fc['name']) ?></label>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <div class="form-actions">
                    <button class="btn btn-sm btn-primary" type="submit">Apply</button>
                    <button class="btn btn-sm btn-ghost" type="submit" name="reset" value="1">Default columns</button>
                </div>
            </form>
        </details>
        <a class="btn" href="<?= ROOT ?>export<?= h(query_with(['page' => null, 'sort' => null, 'dir' => null])) ?>">Export</a>
    </div>
</div>

<?php $savedFilters = saved_filters(); $currentQuery = saved_filter_query($_GET);
if ($savedFilters || ($listing && item_filter_active($filter))): ?>
    <div class="saved-filters">
        <?php foreach ($savedFilters as $sf): ?>
            <span class="saved-filter<?= $sf['query'] === $currentQuery && $listing ? ' active' : '' ?>">
                <a href="<?= h(saved_filter_url($sf)) ?>" title="<?= $sf['shared'] ? h(t('Shared by {name}', ['name' => (string)$sf['owner_name']])) : '' ?>"><?= $sf['shared'] ? '👥 ' : '' ?><?= h($sf['name']) ?></a>
                <?php if (saved_filter_can_edit($sf)): ?>
                    <form method="post" class="inline">
                        <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$sf['id'] ?>">
                        <button class="btn-link" type="submit" name="action" value="filter_dashboard" title="<?= $sf['on_dashboard'] ? 'Shown on the dashboard: click to remove it there' : 'Show on the dashboard' ?>" aria-pressed="<?= $sf['on_dashboard'] ? 'true' : 'false' ?>"><?= $sf['on_dashboard'] ? '🏠' : '<span class="muted">🏠</span>' ?></button>
                    </form>
                    <form method="post" class="inline" data-confirm="Delete the saved filter “<?= h($sf['name']) ?>”?">
                        <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$sf['id'] ?>">
                        <button class="btn-link" type="submit" name="action" value="filter_delete" title="Delete this saved filter" aria-label="Delete this saved filter">✕</button>
                    </form>
                <?php endif; ?>
            </span>
        <?php endforeach; ?>
        <?php foreach ($savedFilters as $sf): if ($sf['query'] !== $currentQuery || !$listing || !saved_filter_can_edit($sf)) continue; ?>
            <span class="saved-filter-share small">
                <?php if ($sf['share_token']): $shareUrl = public_base_url() . 'share?t=' . $sf['share_token']; ?>
                    🔗 <a href="<?= h($shareUrl) ?>" target="_blank" rel="noopener">Shared</a> <?= copy_button($shareUrl) ?>
                    <form method="post" class="inline" data-confirm="Stop sharing? The link stops working."><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$sf['id'] ?>">
                        <button class="btn-link" type="submit" name="action" value="filter_share_off">Stop sharing</button></form>
                <?php else: ?>
                    <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$sf['id'] ?>">
                        <button class="btn btn-sm btn-ghost" type="submit" name="action" value="filter_share_on" title="A read-only link for people without an account: the item names and quantities, no locations">🔗 Share</button></form>
                <?php endif; ?>
            </span>
        <?php endforeach; ?>
        <?php if ($listing && item_filter_active($filter) && !in_array($currentQuery, array_column($savedFilters, 'query'), true)): ?>
            <details class="saved-filter-new">
                <summary class="btn btn-sm">☆ Save this filter</summary>
                <form method="post" class="inline-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="filter_save">
                    <input type="hidden" name="query" value="<?= h(json_encode(array_diff_key($_GET, ['page' => 1]))) ?>">
                    <input type="text" name="name" maxlength="60" required placeholder="Name, e.g. Smoke detectors" aria-label="Name of the filter">
                    <label class="check"><input type="checkbox" name="on_dashboard" value="1"> On the dashboard</label>
                    <label class="check"><input type="checkbox" name="shared" value="1"> For everyone</label>
                    <button class="btn btn-sm btn-primary" type="submit">Save</button>
                </form>
            </details>
        <?php endif; ?>
    </div>
<?php endif; ?>

<form class="item-filter card" method="get">
    <?= item_filter_controls($filter, '<button class="btn btn-primary" type="submit">Filter</button>'
        . (item_filter_active($filter) || $listing ? '<a class="btn btn-ghost" href="' . url('items') . '">Reset</a>' : ''), !$listing) ?>
</form>

<?php if (!$listing && $total): ?>
    <div class="card empty">
        <p>Search or choose a filter to list items.</p>
        <p><a class="btn" href="<?= h(url('items', [], ['all' => 1])) ?>">Show all <?= $total ?> items</a></p>
    </div>
<?php elseif (!$items): ?>
    <div class="card empty">
        <?php if ($total === 0 && !item_filter_active($filter)): ?>
            <p>No items yet.</p>
            <?php if (!locations_all()): ?>
                <p class="muted">Start by creating some locations in the <a href="<?= ROOT ?>admin/locations">admin area</a>.</p>
            <?php else: ?>
                <?php if (new_item_collection()[0]): ?><p><a class="btn btn-primary" href="<?= ROOT ?>item_edit">+ Add your first item</a></p><?php endif; ?>
            <?php endif; ?>
        <?php else: ?>
            <p>No items match your filters.</p>
        <?php endif; ?>
    </div>
<?php else: ?>
    <?php $bulk = can_edit_anything(); ?>
    <form method="post" action="<?= ROOT ?>bulk_edit" id="bulk-form">
        <?php if ($bulk): ?>
            <?= csrf_field() ?>
            <input type="hidden" name="step" value="select">
            <input type="hidden" name="all" value="0" id="bulk-all">
            <input type="hidden" name="filter" value="<?= h(http_build_query(array_diff_key($_GET, ['page' => 1]))) ?>">
            <div class="bulk-bar" id="bulk-bar" hidden>
                <span id="bulk-count"></span>
                <a href="#" id="bulk-select-all" hidden>Select all <?= $total ?> items matching the filter</a>
                <span class="bulk-actions">
                    <button class="btn btn-sm btn-primary" type="submit" name="bulk_action" value="edit">Edit selected…</button>
                    <button class="btn btn-sm btn-danger" type="submit" name="bulk_action" value="delete">Delete selected…</button>
                    <button class="btn btn-sm btn-ghost" type="button" id="bulk-clear">Clear selection</button>
                </span>
            </div>
        <?php endif; ?>
        <div class="card table-wrap">
            <table class="table">
                <thead>
                <tr>
                    <?php if ($bulk): ?><th class="check-col"><input type="checkbox" id="bulk-page" title="Select all on this page" aria-label="Select all on this page"></th><?php endif; ?>
                    <th><?= sort_link('name', 'Name', $sort, $dir) ?></th>
                    <?php foreach ($cols as $c): $label = $stdCols[$c] ?? $fieldCols[$c]['name']; ?>
                        <th<?= in_array($c, ['quantity', 'purchase_price'], true) ? ' class="num"' : '' ?>><?= isset($sortMap[$c]) ? sort_link($c, $label, $sort, $dir) : h($label) ?></th>
                    <?php endforeach; ?>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($items as $it): $editable = can_edit_collection(item_collection_id($it)); ?>
                    <tr<?= $it['active'] ? '' : ' class="is-inactive"' ?>>
                        <?php if ($bulk): ?>
                            <td class="check-col">
                                <?php if ($editable): ?>
                                    <input type="checkbox" name="ids[]" value="<?= (int)$it['id'] ?>" class="bulk-item" aria-label="Select <?= h($it['name']) ?>">
                                <?php endif; ?>
                            </td>
                        <?php endif; ?>
                        <td class="name-cell"<?= nest_indent_attr($it) ?>>
                            <?= nest_marker($it) ?><a class="thumb-link" href="<?= h(url('item', ['id' => (int)$it['id']])) ?>"><?= isset($thumbs[$it['id']]) ? image_tag($thumbs[$it['id']]) : ($productThumbs[$it['id']] ?? '<span class="item-thumb item-thumb-empty"></span>') ?></a>
                            <div><a class="strong" href="<?= h(url('item', ['id' => (int)$it['id']])) ?>"><?= h($it['name']) ?></a> <code class="code code-sm"><?= h($it['code']) ?></code><?= missing_badge($it) ?><?php if (item_retired($it)): ?><?= retire_badge($it) ?><?php elseif (!$it['active']): ?> <span class="badge badge-inactive">Inactive</span><?php endif; ?>
                            <?php if (!empty($itemTags[$it['id']])): ?><div class="tags-inline"><?= tag_chips($itemTags[$it['id']]) ?></div><?php endif; ?><?= item_nested_family_hint($it, $family) ?></div></td>
                        <?php foreach ($cols as $c): ?><?= items_cell($it, $c, $fieldCols, $fieldValues) ?><?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </form>
    <?php if ($bulk): ?>
        <script>
            // Selection for bulk editing: per item, whole page, or all items matching the filter (across pages)
            (function () {
                const boxes = [...document.querySelectorAll('.bulk-item')], page = document.getElementById('bulk-page');
                const bar = document.getElementById('bulk-bar'), count = document.getElementById('bulk-count');
                const allLink = document.getElementById('bulk-select-all'), all = document.getElementById('bulk-all');
                const total = <?= (int)$total ?>;
                function sync() {
                    const n = boxes.filter(b => b.checked).length;
                    const everything = all.value === '1';
                    bar.hidden = n === 0 && !everything;
                    count.textContent = everything ? 'All ' + total + ' matching items selected' : n + ' selected';
                    allLink.hidden = everything || n !== boxes.length || total <= boxes.length;
                    page.checked = boxes.length > 0 && n === boxes.length;
                    page.indeterminate = n > 0 && n < boxes.length;
                }
                boxes.forEach(b => b.addEventListener('change', () => { all.value = '0'; sync(); }));
                page.addEventListener('change', () => { boxes.forEach(b => b.checked = page.checked); all.value = '0'; sync(); });
                allLink.addEventListener('click', e => { e.preventDefault(); all.value = '1'; sync(); });
                document.getElementById('bulk-clear').addEventListener('click', () => { boxes.forEach(b => b.checked = false); all.value = '0'; sync(); });
                sync();
            })();
        </script>
    <?php endif; ?>

    <?php if ($pages > 1): ?>
        <nav class="pager">
            <?php for ($p = 1; $p <= $pages; $p++): ?>
                <a class="<?= $p === $page ? 'active' : '' ?>" href="<?= h(query_with(['page' => $p])) ?>"><?= $p ?></a>
            <?php endfor; ?>
        </nav>
    <?php endif; ?>
<?php endif; ?>

<?php layout_footer();
