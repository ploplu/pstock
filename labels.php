<?php
require __DIR__ . '/lib/bootstrap.php';

// QR labels: designed here, drawn in the browser (assets/labels.js), printable and downloadable as PNG / ZIP.
//   kind = locations | items      id  = a single location / item
//   loc  = limit to this location  sub = include sub-locations (1/0)
// Design parameters (fields, layout, size…) come from the form, falling back to the saved default design.

$kind = ($_GET['kind'] ?? 'locations') === 'items' ? 'items' : 'locations';
$id   = (int)($_GET['id'] ?? 0);
$loc  = (int)($_GET['loc'] ?? 0);
$sub  = ($_GET['sub'] ?? '1') === '1';

// This page in path form (/labels/kind/items/id/5); the design parameters stay in the query string
$here = array_filter(['kind' => $kind, 'id' => $id ?: null, 'loc' => $loc ?: null]);
$hereUrl = url('labels', $here, array_diff_key($_GET, $here + ['d' => 1]));

$fieldChoices = $kind === 'locations'
    ? ['icon' => 'Icon', 'name' => 'Name', 'type' => 'Type', 'path' => 'Parent locations', 'code' => 'ID', 'description' => 'Description']
    : ['name' => 'Name', 'code' => 'ID', 'brand' => 'Brand', 'model' => 'Model', 'type' => 'Type', 'category' => 'Category', 'path' => 'Location', 'collection' => 'Collection', 'tags' => 'Tags'];
$qrModes = ['code' => 'Short code (' . ($kind === 'locations' ? 'SL:LOC:<id>' : 'SL:ITE:<code>') . ', PolStock scanner)', 'url' => 'Link (opens in any QR app)'];
$layouts = ['left' => 'QR left, text right', 'top' => 'QR on top, text below', 'qr' => 'QR code only'];

$factory = $kind === 'locations'
    ? ['fields' => ['icon', 'name', 'type', 'path'], 'layout' => 'left', 'width' => 600, 'height' => 300, 'font' => 100, 'border' => 1, 'print_mm' => 60, 'qr' => 'code']
    : ['fields' => ['name', 'code', 'brand', 'path'], 'layout' => 'left', 'width' => 600, 'height' => 300, 'font' => 100, 'border' => 1, 'print_mm' => 60, 'qr' => 'code'];
$saved = json_decode((string)setting_get('label_design_' . $kind, ''), true);
$default = is_array($saved) ? array_merge($factory, $saved) : $factory;

// The design comes from the form when it was submitted (marker "d"), otherwise from the saved default
$src = isset($_REQUEST['d']) ? $_REQUEST : $default;
$clamp = fn($v, int $min, int $max, int $def) => is_numeric($v) ? max($min, min($max, (int)$v)) : $def;
$design = [
    'fields'   => array_values(array_intersect(array_keys($fieldChoices), (array)($src['fields'] ?? []))),
    'layout'   => isset($layouts[$src['layout'] ?? '']) ? $src['layout'] : 'left',
    'width'    => $clamp($src['width'] ?? null, 100, 4000, 600),
    'height'   => $clamp($src['height'] ?? null, 50, 4000, 300),
    'font'     => $clamp($src['font'] ?? null, 30, 300, 100),
    'border'   => !empty($src['border']) ? 1 : 0,
    'print_mm' => $clamp($src['print_mm'] ?? null, 10, 300, 60),
    'qr'       => isset($qrModes[$src['qr'] ?? '']) ? $src['qr'] : 'code',
];
$asUrl = $design['qr'] === 'url';

if (is_post() && ($_POST['action'] ?? '') === 'save_design') {
    if (!can_edit_anything()) {
        forbidden('Only editors and administrators can change the default label design.');
    }
    audit_setting('Default label design (' . $kind . ')', (string)setting_get('label_design_' . $kind, ''), json_encode($design));
    setting_set('label_design_' . $kind, json_encode($design));
    flash('Label design saved as default for ' . $kind . '.');
    redirect($hereUrl);
}

$all = locations_all();
if ($loc && !isset($all[$loc])) {
    $loc = 0;
}
$scope = $loc ? ($sub ? location_descendants($loc) : [$loc]) : null;

$slug = fn(string $s) => trim(preg_replace('/[^A-Za-z0-9]+/', '-', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s) ?: $s), '-');
$labels = [];
if ($kind === 'locations') {
    $ids = $id ? [$id] : ($scope ?? array_keys($all));
    foreach ($all as $lid => $l) {
        if (in_array($lid, $ids, true)) {
            $labels[] = [
                'url'  => $asUrl ? location_url($lid) : location_qr_code($lid),
                'file' => 'L' . $lid . '-' . $slug($l['name']) . '.png',
                'data' => [
                    'icon'        => location_icon($l),
                    'name'        => $l['name'],
                    'type'        => location_type_name($l['type']),
                    'path'        => location_path_text($l['parent_id'] !== null ? (int)$l['parent_id'] : null),
                    'code'        => 'L' . $lid,
                    'description' => (string)$l['description'],
                ],
            ];
        }
    }
} else {
    $where = collection_scope_sql();
    if ($id) {
        $where .= ' AND i.id = ' . $id;
    } elseif ($scope) {
        $where .= ' AND i.location_id IN (' . implode(',', array_map('intval', $scope)) . ')';
    }
    $rows = q("SELECT i.*, t.name AS category_name, c.name AS collection_name FROM items i
               LEFT JOIN item_categories t ON t.id = i.category_id LEFT JOIN collections c ON c.id = i.collection_id
               WHERE $where ORDER BY i.name COLLATE NOCASE")->fetchAll();
    $tags = tags_for_items(array_column($rows, 'id'));
    foreach ($rows as $it) {
        $labels[] = [
            'url'  => $asUrl ? item_url($it['code']) : item_qr_code($it['code']),
            'file' => $it['code'] . '-' . $slug($it['name']) . '.png',
            'data' => [
                'name'       => $it['name'],
                'code'       => $it['code'],
                'brand'      => (string)$it['brand'],
                'model'      => (string)$it['model'],
                'category'   => (string)$it['category_name'],
                'type'       => (string)$it['type'],
                'path'       => location_path_text($it['location_id'] !== null ? (int)$it['location_id'] : null),
                'collection' => (string)$it['collection_name'],
                'tags'       => implode(', ', array_map(fn($t) => '#' . $t, $tags[(int)$it['id']] ?? [])),
            ],
        ];
    }
}

// ?export=xlsx: the listed locations / items as an Excel sheet (with their QR short code and link)
$exportQuery = ['export' => 'xlsx', 'sub' => $loc && !$sub ? '0' : null];
if ($kind === 'items' && ($_GET['export'] ?? '') === 'xlsx') {
    require_once __DIR__ . '/lib/export.php';
    $out = [];
    foreach ($rows as $it) {
        $out[] = [
            $it['code'],
            item_qr_code($it['code']),
            $it['name'],
            (string)$it['brand'],
            (string)$it['model'],
            (string)$it['type'],
            (string)$it['category_name'],
            location_path_text($it['location_id'] !== null ? (int)$it['location_id'] : null),
            (string)$it['collection_name'],
            implode(', ', array_map(fn($t) => '#' . $t, $tags[(int)$it['id']] ?? [])),
            item_url($it['code']),
        ];
    }
    export_xlsx(['ID', 'QR code', 'Name', 'Brand', 'Model', 'Type', 'Category', 'Location', 'Collection', 'Tags', 'Link'],
        $out, 'Items', 'items-' . date('Y-m-d') . '.xlsx', [14, 20, 32, 18, 18, 16, 18, 45, 18, 25, 40]);
    exit;
}
if ($kind === 'locations' && ($_GET['export'] ?? '') === 'xlsx') {
    require_once __DIR__ . '/lib/export.php';
    $ids = $id ? [$id] : ($scope ?? array_keys($all));
    $counts = [];
    foreach (q('SELECT location_id, COUNT(*) FROM items i WHERE ' . collection_scope_sql() . ' AND location_id IS NOT NULL GROUP BY location_id')->fetchAll(PDO::FETCH_NUM) as [$lid, $n]) {
        $counts[(int)$lid] = (int)$n;
    }
    $counts = location_item_counts($counts); // "content in description" = 1 item
    $rows = [];
    foreach ($ids as $lid) {
        if (!isset($all[$lid])) {
            continue;
        }
        $l = $all[$lid];
        $rows[] = [
            $lid,
            location_qr_code($lid),
            $l['name'],
            location_type_name($l['type']),
            location_path_text($l['parent_id'] !== null ? (int)$l['parent_id'] : null),
            location_path_text($lid),
            (string)$l['description'],
            $counts[$lid] ?? 0,
            location_url($lid),
        ];
    }
    usort($rows, fn($a, $b) => strnatcasecmp($a[5], $b[5]));
    export_xlsx(['ID', 'QR code', 'Name', 'Type', 'Parent locations', 'Full path', 'Description', 'Items', 'Link'],
        $rows, 'Locations', 'locations-' . date('Y-m-d') . '.xlsx', [8, 14, 28, 16, 40, 50, 40, 8, 40]);
    exit;
}

layout_header('Labels', 'labels');
?>
<div class="page-head no-print">
    <div>
        <h1>QR labels <span class="count"><?= count($labels) ?></span></h1>
        <p class="muted small">Designed labels can be printed or downloaded as PNG images.</p>
    </div>
    <div class="actions">
        <?php if ($labels): ?>
            <a class="btn" href="<?= h(url('labels', $here, $exportQuery)) ?>" title="The listed <?= $kind ?> as an Excel file">Export (Excel)</a>
        <?php endif; ?>
        <button class="btn" type="button" id="dl-zip"<?= $labels ? '' : ' disabled' ?>>Download all (ZIP)</button>
        <button class="btn btn-primary" type="button" onclick="window.print()"<?= $labels ? '' : ' disabled' ?>>Print</button>
    </div>
</div>

<?php if ($asUrl && is_local_url(public_base_url())): ?>
    <div class="alert alert-warning no-print">
        These QR codes point to <strong><?= h(public_base_url()) ?></strong>, which your phone can't open.
        <?php if (is_admin()): ?>Set the public URL in the <a href="<?= ROOT ?>admin/#public-url">admin dashboard</a><?php else: ?>Ask an administrator to set the public URL<?php endif; ?>
        before printing.
    </div>
<?php endif; ?>

<form method="get" class="no-print" id="label-form">
    <input type="hidden" name="d" value="1">
    <div class="grid-2">
        <div class="card">
            <h2>What</h2>
            <div class="form">
                <label>Labels for
                    <select name="kind" data-reload>
                        <option value="locations"<?= $kind === 'locations' ? ' selected' : '' ?>>Locations</option>
                        <option value="items"<?= $kind === 'items' ? ' selected' : '' ?>>Items<?= ($ac = active_collection()) ? ' (' . h($ac['name']) . ')' : '' ?></option>
                    </select>
                </label>
                <?php if ($id): ?>
                    <input type="hidden" name="id" value="<?= $id ?>">
                    <p class="muted small">Showing a single label. <a href="<?= h(url('labels', ['kind' => $kind])) ?>">Show all</a></p>
                <?php else: ?>
                    <label>Location
                        <select name="loc" data-reload>
                            <option value="">All locations</option>
                            <?= location_options($loc ?: null) ?>
                        </select>
                    </label>
                    <label>Include
                        <select name="sub" data-reload>
                            <option value="1"<?= $sub ? ' selected' : '' ?>>this location and everything inside</option>
                            <option value="0"<?= !$sub ? ' selected' : '' ?>>only this location</option>
                        </select>
                    </label>
                <?php endif; ?>
                <fieldset>
                    <legend>Text on the label</legend>
                    <div class="checks">
                        <?php foreach ($fieldChoices as $k => $label): ?>
                            <label class="check"><input type="checkbox" name="fields[]" value="<?= $k ?>"<?= in_array($k, $design['fields'], true) ? ' checked' : '' ?>> <?= h($label) ?></label>
                        <?php endforeach; ?>
                    </div>
                </fieldset>
            </div>
        </div>

        <div class="card">
            <h2>Design</h2>
            <div class="form">
                <label>QR content
                    <select name="qr" data-reload>
                        <?php foreach ($qrModes as $k => $label): ?>
                            <option value="<?= $k ?>"<?= $design['qr'] === $k ? ' selected' : '' ?>><?= h($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Layout
                    <select name="layout">
                        <?php foreach ($layouts as $k => $label): ?>
                            <option value="<?= $k ?>"<?= $design['layout'] === $k ? ' selected' : '' ?>><?= h($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <div class="form-grid form-grid-tight">
                    <label>PNG width (px) <input type="number" name="width" min="100" max="4000" step="10" value="<?= $design['width'] ?>"></label>
                    <label>PNG height (px) <input type="number" name="height" min="50" max="4000" step="10" value="<?= $design['height'] ?>"></label>
                    <label>Text size (%) <input type="number" name="font" min="30" max="300" step="5" value="<?= $design['font'] ?>"></label>
                    <label>Print width (mm) <input type="number" name="print_mm" min="10" max="300" value="<?= $design['print_mm'] ?>"></label>
                </div>
                <p class="muted small hint-under">Presets:
                    <a href="#" data-size="600x300">600×300</a> ·
                    <a href="#" data-size="800x400">800×400</a> ·
                    <a href="#" data-size="400x400">400×400</a> ·
                    <a href="#" data-size="1200x600">1200×600</a> ·
                    <a href="#" data-size="400x600">400×600</a>
                </p>
                <input type="hidden" name="border" value="0">
                <label class="check"><input type="checkbox" name="border" value="1"<?= $design['border'] ? ' checked' : '' ?>> Border</label>
                <div class="form-actions">
                    <?php if (can_edit_anything()): ?>
                        <button class="btn" type="submit" formmethod="post" name="action" value="save_design"
                                formaction="<?= h($hereUrl) ?>">Save as default design</button>
                    <?php endif; ?>
                </div>
                <?= csrf_field() ?>
            </div>
        </div>
    </div>
</form>

<?php if (!$labels): ?>
    <div class="card empty"><p>Nothing to show.</p></div>
<?php else: ?>
    <div class="labels" id="labels" style="--print-w: <?= $design['print_mm'] ?>mm"></div>
<?php endif; ?>

<script>window.LABELS = <?= json_encode(['labels' => $labels, 'design' => $design, 'kind' => $kind], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
<script src="<?= ROOT ?>assets/vendor/jszip.min.js?v=<?= (int)@filemtime(APP_DIR . '/assets/vendor/jszip.min.js') ?>"></script>
<script src="<?= ROOT ?>assets/labels.js?v=<?= (int)@filemtime(APP_DIR . '/assets/labels.js') ?>"></script>
<?php layout_footer();
