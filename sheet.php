<?php
require __DIR__ . '/lib/bootstrap.php';

// Contents sheet of a location (/sheet/<location id>): an A4 page to print and stick on a box or cupboard,
// with the location's QR code and the list of what is inside (optionally its sub-locations, grouped by place).
// Items of the active collection, like the other lists; sub-items are listed under their parent item.

$id = (int)($_GET['id'] ?? 0);
$all = locations_all();
$loc = $all[$id] ?? null;
if (!$loc) {
    not_found('This location does not exist.');
}
// The options are remembered per location (setting sheet_options_<id>: {"cols": [column keys], "sub", "inactive", "photos"};
// none = the defaults). Opened without options (the Contents sheet button), the remembered ones apply; the options
// form always sends "sub" and "cols", and whatever it sends is remembered.
$defaultOptions = ['cols' => ['code', 'qty', 'category'], 'sub' => true, 'inactive' => false, 'photos' => false];
$raw = json_decode((string)(setting_get('sheet_options_' . $id) ?? setting_get('sheet_cols_' . $id) ?? ''), true);
$raw = is_array($raw) && array_is_list($raw) ? ['cols' => $raw] : (is_array($raw) ? $raw : []); // sheet_cols_<id>: only the columns
$saved = [
    'cols'     => is_array($raw['cols'] ?? null) ? array_values(array_filter($raw['cols'], 'is_string')) : $defaultOptions['cols'],
    'sub'      => (bool)($raw['sub'] ?? $defaultOptions['sub']),
    'inactive' => (bool)($raw['inactive'] ?? $defaultOptions['inactive']),
    'photos'   => (bool)($raw['photos'] ?? $defaultOptions['photos']),
];
$submitted = isset($_GET['cols']) || isset($_GET['sub']) || isset($_GET['inactive']) || isset($_GET['photos']);
$sub = $submitted ? ($_GET['sub'] ?? '1') === '1' : $saved['sub'];                // include sub-locations
$inactive = $submitted ? ($_GET['inactive'] ?? '0') === '1' : $saved['inactive']; // include inactive items
$photos = $submitted ? ($_GET['photos'] ?? '0') === '1' : $saved['photos'];         // the location's photos (and those of the sub-locations listed)

$locIds = $sub ? location_descendants($id) : [$id];
$items = q('SELECT i.*, t.name AS category_name FROM items i LEFT JOIN item_categories t ON t.id = i.category_id
            WHERE i.location_id IN (' . implode(',', array_map('intval', $locIds)) . ') AND ' . collection_scope_sql()
            . ($inactive ? '' : ' AND i.active = 1') . ' ORDER BY i.name COLLATE NOCASE')->fetchAll();

// Custom fields as columns (lib/helpers.php): those that apply to an item on the sheet
$fieldCols = custom_field_columns(array_filter(custom_fields_all(), function ($f) use ($items) {
    foreach ($items as $it) {
        if (custom_field_applies($f, $it['category_id'] !== null ? (int)$it['category_id'] : null, item_collection_id($it))) {
            return true;
        }
    }
    return false;
}));

// Columns: custom fields not offered right now (no item they apply to) stay remembered for when such items are back
$allCols = array_merge(['code', 'qty', 'category', 'brand'], array_keys($fieldCols));
$cols = array_values(array_intersect($allCols, isset($_GET['cols']) ? (array)$_GET['cols'] : $saved['cols']));
if ($submitted) {
    $new = ['cols' => array_values(array_unique(array_merge($cols, array_diff($saved['cols'], $allCols)))), 'sub' => $sub, 'inactive' => $inactive, 'photos' => $photos];
    if ($new !== $saved || setting_get('sheet_cols_' . $id) !== null) {
        setting_set('sheet_options_' . $id, $new === $defaultOptions ? null : json_encode($new));
        setting_set('sheet_cols_' . $id, null); // the earlier setting (only the columns)
    }
}

// values of the chosen field columns
$fieldValues = custom_field_values_for(array_column($items, 'id'),
    array_merge([], ...array_map(fn($k) => array_keys($fieldCols[$k]['fields']), array_filter($cols, fn($c) => isset($fieldCols[$c])))));
/** A custom field value as plain text for print (no links or copy buttons). */
$fieldText = function (array $it, string $key) use ($fieldCols, $fieldValues): string {
    [$f, $v] = custom_field_column_cell($fieldCols[$key], $it, $fieldValues) ?? [null, null];
    return match (true) {
        $f === null                     => '',
        $f['field_type'] === 'checkbox' => $v === '1' ? '✓' : '',
        $v === null || $v === ''        => '',
        $f['field_type'] === 'currency' => h(format_money($v)),
        default                         => h(preg_replace('/\s+/', ' ', field_text($f, $v))), // several values as "a; b"
    };
};

// Group by location (this one first, then the sub-locations in path order); sub-items under their parent
$byLoc = [];
$ids = array_flip(array_map(fn($i) => (int)$i['id'], $items));
$kids = [];
foreach ($items as $it) {
    if ($it['parent_id'] !== null && isset($ids[(int)$it['parent_id']])) {
        $kids[(int)$it['parent_id']][] = $it;
    } else {
        $byLoc[(int)$it['location_id']][] = $it;
    }
}
$order = $locIds;
usort($order, fn($a, $b) => $a === $id ? -1 : ($b === $id ? 1 : strnatcasecmp(location_path_text($a), location_path_text($b))));
// a location with "content in description" has no items: its description is printed as its content (and counts as 1 item)
$described = array_values(array_filter($locIds, fn($lid) => !location_takes_items((int)$lid)));
$order = array_values(array_filter($order, fn($lid) => !empty($byLoc[$lid]) || in_array($lid, $described, true)));
$itemCount = count($items) + count($described);

$heads = ['code' => 'ID', 'qty' => 'Qty', 'category' => 'Category', 'brand' => 'Brand'];
$fieldHeads = array_map(fn($c) => $c['name'], $fieldCols);
$cell = fn(array $it, string $c): string => isset($fieldCols[$c]) ? $fieldText($it, $c) : match ($c) {
    'code'     => '<code>' . h($it['code']) . '</code>',
    'qty'      => h(fmt_quantity_unit($it['quantity'], $it['unit'])),
    'category' => h((string)$it['category_name']),
    'brand'    => h(trim($it['brand'] . ' ' . $it['model'])),
};
$rows = function (array $list, int $depth) use (&$rows, $kids, $cols, $cell, $fieldCols): string {
    $out = '';
    foreach ($list as $it) {
        $out .= '<tr class="' . ($it['active'] ? '' : 'sheet-inactive') . ($depth ? ' sheet-sub' : '') . '"><td class="sheet-check"><span class="sheet-box" aria-hidden="true"></span></td>'
            . '<td class="sheet-name" style="--depth:' . $depth . '">' . ($depth ? '<span class="sheet-arrow">↳</span>' : '') . h($it['name'])
            . ($it['active'] ? '' : ' <span class="sheet-tag">inactive</span>') . '</td>';
        foreach ($cols as $c) {
            $out .= '<td class="sheet-col-' . (isset($fieldCols[$c]) ? 'field' : $c) . '">' . $cell($it, $c) . '</td>';
        }
        $out .= '</tr>' . $rows($kids[(int)$it['id']] ?? [], $depth + 1);
    }
    return $out;
};

layout_header('Contents sheet: ' . $loc['name'], 'locations', array_map(fn($pid) => $all[$pid]['name'], location_path_ids($id)));
?>
<form method="get" class="card no-print sheet-options" action="<?= h(url('sheet', ['id' => $id])) ?>">
    <div class="sheet-options-row">
        <a class="btn btn-ghost btn-sm" href="<?= h(url('locations', ['id' => $id])) ?>">← <?= h($loc['name']) ?></a>
        <input type="hidden" name="sub" value="0"><?php // unticked = 0; a ticked box below overrides it ?>
        <label class="check"><input type="checkbox" name="sub" value="1"<?= $sub ? ' checked' : '' ?> onchange="this.form.submit()"> Sub-locations</label>
        <label class="check"><input type="checkbox" name="inactive" value="1"<?= $inactive ? ' checked' : '' ?> onchange="this.form.submit()"> Inactive items</label>
        <label class="check"><input type="checkbox" name="photos" value="1"<?= $photos ? ' checked' : '' ?> onchange="this.form.submit()"> Photos</label>
        <span class="muted small">Columns:</span>
        <?php foreach ($heads as $k => $label): ?>
            <label class="check"><input type="checkbox" name="cols[]" value="<?= $k ?>"<?= in_array($k, $cols, true) ? ' checked' : '' ?> onchange="this.form.submit()"> <?= h($label) ?></label>
        <?php endforeach; ?>
        <?php if ($fieldCols): ?>
            <details class="sheet-fields"<?= array_intersect($cols, array_keys($fieldCols)) ? ' open' : '' ?>>
                <summary class="small">Custom fields <span class="muted">(<?= count($fieldCols) ?>)</span></summary>
                <?php foreach ($fieldHeads as $k => $label): ?>
                    <label class="check"><input type="checkbox" name="cols[]" value="<?= h($k) ?>"<?= in_array($k, $cols, true) ? ' checked' : '' ?> onchange="this.form.submit()"> <?= h($label) ?></label>
                <?php endforeach; ?>
            </details>
        <?php endif; ?>
        <input type="hidden" name="cols[]" value="">
        <button class="btn btn-primary" type="button" onclick="window.print()">🖨 Print</button>
    </div>
</form>

<?php
// items in a group, sub-items included
$countTree = function (array $list) use (&$countTree, $kids): int {
    $n = 0;
    foreach ($list as $it) {
        $n += 1 + $countTree($kids[(int)$it['id']] ?? []);
    }
    return $n;
};
$parentPath = location_path_text($loc['parent_id'] !== null ? (int)$loc['parent_id'] : null);
$code = label_qr_mode('locations') === 'code' ? location_qr_code($id) : 'L' . $id;
/** Photos of a location for the sheet (default photo first), at most $max (null = all). */
$photoStrip = function (int $lid, ?int $max, string $class) use ($photos, $all): string {
    $imgs = $photos ? array_slice(location_images($lid), 0, $max) : [];
    return $imgs ? '<div class="item-sheet-photos ' . $class . '">' . implode('', array_map(fn($im) => '<img src="' . image_url($im) . '" alt="'
        . h((string)($im['label'] ?: $all[$lid]['name'])) . '">', $imgs)) . '</div>' : '';
};
?>
<article class="sheet">
    <header class="sheet-head">
        <div class="sheet-icon" aria-hidden="true"><?= h(location_icon($loc)) ?></div>
        <div class="sheet-title">
            <?php if ($parentPath !== ''): ?><p class="sheet-path"><?= h($parentPath) ?></p><?php endif; ?>
            <h1><?= h($loc['name']) ?></h1>
            <p class="sheet-meta">
                <span class="sheet-chip"><strong><?= $itemCount ?></strong> item<?= $itemCount === 1 ? '' : 's' ?></span>
                <?php if (count($order) > 1): ?><span class="sheet-chip"><strong><?= count($order) ?></strong> places</span><?php endif; ?>
                <span class="sheet-chip"><?= h(location_type_name($loc['type'])) ?></span>
                <?php if ($ac = active_collection()): ?><span class="sheet-chip"><?= h($ac['name']) ?></span><?php endif; ?>
            </p>
            <?php if ((string)$loc['description'] !== '' && !in_array($id, $described, true)): ?><p class="sheet-desc"><?= nl2br(h($loc['description'])) ?></p><?php endif; ?>
        </div>
        <figure class="sheet-qr">
            <?= qr_tag(location_qr($id), 'qr sheet-qr-code') ?>
            <figcaption>Scan to open<br><code><?= h($code) ?></code></figcaption>
        </figure>
    </header>
    <?= $photoStrip($id, null, 'sheet-photos') ?>

    <?php if (!$order): ?>
        <p class="sheet-empty">Nothing here<?= $sub ? '' : ' (sub-locations not included)' ?>.</p>
    <?php endif; ?>
    <?php foreach ($order as $lid): ?>
        <section class="sheet-section">
            <?php if ($lid !== $id || count($order) > 1): ?>
                <h2 class="sheet-group">
                    <span class="sheet-group-icon" aria-hidden="true"><?= h(location_icon($all[$lid])) ?></span>
                    <span class="sheet-group-name"><?= $lid === $id ? h($loc['name']) . ' <span class="sheet-group-note">directly here</span>'
                        : h(substr(location_path_text($lid), strlen(location_path_text($id)) + strlen(' › '))) ?></span>
                    <span class="sheet-count"><?= $countTree($byLoc[$lid] ?? []) + (in_array($lid, $described, true) ? 1 : 0) ?></span>
                </h2>
            <?php endif; ?>
            <?= $lid !== $id ? $photoStrip($lid, 3, 'sheet-photos-sub') : '' ?>
            <?php if (in_array($lid, $described, true)): ?>
                <div class="sheet-content-desc"><?= (string)$all[$lid]['description'] !== '' ? nl2br(h($all[$lid]['description'])) : '—' ?></div>
            <?php else: ?>
            <table class="sheet-table">
                <thead><tr><th class="sheet-check"><span class="sr-only">Checked</span></th><th>Item</th><?php foreach ($cols as $c): ?><th class="sheet-col-<?= isset($fieldCols[$c]) ? 'field' : $c ?>"><?= h($heads[$c] ?? $fieldHeads[$c]) ?></th><?php endforeach; ?></tr></thead>
                <tbody><?= $rows($byLoc[$lid], 0) ?></tbody>
            </table>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>

    <footer class="sheet-foot">
        <span><?= h(app_icon() . ' ' . cfg('app_name')) ?></span>
        <span>Printed <?= date('Y-m-d') ?></span>
        <span><?= h($code) ?></span>
    </footer>
</article>
<?php layout_footer();
