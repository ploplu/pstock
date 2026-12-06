<?php
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/export.php';

// Export of the items as PDF, CSV or XML: same filters as the item list, plus a choice of which fields are exported.
// PDF is a printable list (values formatted, long texts shortened); CSV and XML carry the raw, complete values.

$formats = ['pdf' => 'PDF', 'xlsx' => 'Excel (.xlsx)', 'csv' => 'CSV', 'xml' => 'XML'];
$format = isset($formats[$_GET['format'] ?? '']) ? $_GET['format'] : ($_SESSION['export_format'] ?? 'pdf');
$delimiter = ($_GET['delimiter'] ?? $_SESSION['export_delimiter'] ?? ';') === ',' ? ',' : ';';

$fields = custom_fields_all();

// key => [label, relative width]
$columns = [
    'code'        => ['ID', 1.1],
    'active'      => ['Status', 1],
    'name'        => ['Name', 3],
    'brand'       => ['Brand', 1.6],
    'model'       => ['Model', 1.6],
    'quantity'    => ['Quantity', 0.9],
    'unit'        => ['Unit', 0.8],
    'best_before' => ['Best before', 1.25],
    'category'    => ['Category', 1.5],
    'type'        => ['Type', 1.4],
    'location'    => ['Location', 3],
    'parent'      => ['Part of', 1.6],
    'collection'  => ['Collection', 1.5],
    'tags'        => ['Tags', 2],
    'buy_date'    => ['Purchase date', 1.25],
    'purchase_from'  => ['Purchased from', 1.6],
    'purchase_price' => ['Purchase price', 1.3],
    'insert_date' => ['Insert date', 1.25],
    'comment'     => ['Comment', 4],
    'photo'       => ['Photos', 0], // fixed width, see $photoSizes
];
foreach ($fields as $f) {
    $columns['f' . $f['id']] = [$f['name'], $f['field_type'] === 'textarea' ? 3 : 1.5];
}
$defaultCols = ['code', 'name', 'brand', 'category', 'location', 'buy_date'];

$sorts = ['name' => 'Name', 'location' => 'Location', 'category' => 'Category', 'type' => 'Type', 'brand' => 'Brand', 'buy_date' => 'Purchase date', 'best_before' => 'Best before', 'insert_date' => 'Insert date'];

$filter = item_filter_input($_GET);
$selected = array_values(array_intersect(array_keys($columns), (array)($_GET['cols'] ?? $_SESSION['export_cols'] ?? $defaultCols)));
$sort = isset($sorts[$_GET['sort'] ?? '']) ? $_GET['sort'] : 'location';
$group = ($_GET['group'] ?? '1') === '1';
$orientation = in_array($_GET['orientation'] ?? '', ['P', 'L'], true) ? $_GET['orientation'] : 'auto';
$title = trim((string)($_GET['title'] ?? ''));
$photoSizes = ['s' => 15, 'm' => 25, 'l' => 40]; // mm
$photoSize = isset($photoSizes[$_GET['photo_size'] ?? '']) ? $_GET['photo_size'] : 'm';
$photoCount = in_array($_GET['photo_count'] ?? '', ['1', '3', 'all'], true) ? $_GET['photo_count'] : '1';

[$whereSql, $params] = item_filter_sql($filter);
$count = (int)q("SELECT COUNT(*) FROM items i $whereSql", $params)->fetchColumn();

if (isset($_GET['download'])) {
    if (!$selected) {
        $selected = $defaultCols;
    }
    $_SESSION['export_cols'] = $selected;
    $_SESSION['export_format'] = $format;
    $_SESSION['export_delimiter'] = $delimiter;

    $items = q("SELECT i.*, t.name AS category_name, c.name AS collection_name, p.name AS parent_name FROM items i
                LEFT JOIN item_categories t ON t.id = i.category_id
                LEFT JOIN collections c ON c.id = i.collection_id
                LEFT JOIN items p ON p.id = i.parent_id
                $whereSql", $params)->fetchAll();
    $ids = array_map('intval', array_column($items, 'id'));
    $tags = tags_for_items($ids);
    // CSV/XML list the photos as links (image.php checks the permission when they are opened).
    // The PDF embeds the small thumbnails (JPEG); without GD it falls back to the JPEG/PNG originals.
    $photos = $photoUrls = $photoFiles = [];
    if (in_array('photo', $selected, true) && $ids) {
        foreach (q('SELECT id, item_id, file FROM item_images WHERE item_id IN (' . implode(',', $ids) . ') ORDER BY is_default DESC, sort_order, id')->fetchAll() as $im) {
            $photoUrls[(int)$im['item_id']][] = public_base_url() . 'image/' . (int)$im['id'];
            $photoFiles[(int)$im['item_id']][] = $im['file'];
        }
    }
    if ($format === 'pdf') {
        set_time_limit(0); // thumbnails missing so far are made now
        foreach ($photoFiles as $itemId => $files) {
            foreach ($photoCount === 'all' ? $files : array_slice($files, 0, (int)$photoCount) as $file) {
                $path = image_thumb_path($file) ?? image_dir() . '/' . basename($file);
                $info = is_file($path) ? @getimagesize($path) : false;
                if ($info && in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
                    $photos[$itemId][] = $path;
                }
            }
        }
    }
    $values = [];
    if ($ids) {
        foreach (q('SELECT item_id, field_id, value FROM item_field_values WHERE item_id IN (' . implode(',', $ids) . ')')->fetchAll() as $v) {
            $values[(int)$v['item_id']][(int)$v['field_id']] = $v['value'];
        }
    }
    $fieldsById = [];
    foreach ($fields as $f) {
        $fieldsById[(int)$f['id']] = $f;
    }

    foreach ($items as &$it) {
        $it['_path'] = location_path_text($it['location_id'] !== null ? (int)$it['location_id'] : null);
    }
    unset($it);
    $sortKey = ['name' => 'name', 'location' => '_path', 'category' => 'category_name', 'type' => 'type', 'brand' => 'brand', 'buy_date' => 'buy_date', 'best_before' => 'best_before', 'insert_date' => 'insert_date'][$sort];
    usort($items, function ($a, $b) use ($sortKey, $group) {
        if ($group && ($c = strnatcasecmp($a['_path'], $b['_path'])) !== 0) {
            return $c;
        }
        return strnatcasecmp((string)$a[$sortKey], (string)$b[$sortKey]) ?: strnatcasecmp($a['name'], $b['name']);
    });

    $cellValue = function (array $it, string $key) use ($tags, $values, $fieldsById, $group, $photos, $photoSizes, $photoSize): string|array {
        switch ($key) {
            case 'photo':       return ['images' => $photos[(int)$it['id']] ?? [], 'size' => $photoSizes[$photoSize]];
            case 'code':        return (string)$it['code'];
            case 'active':      return $it['active'] ? 'Active' : 'Inactive';
            case 'name':        return (string)$it['name'];
            case 'brand':       return (string)$it['brand'];
            case 'model':       return (string)$it['model'];
            case 'quantity':    return fmt_quantity_unit($it['quantity'], $it['unit']);
            case 'unit':        return (string)$it['unit'];
            case 'best_before': return (string)$it['best_before'];
            case 'purchase_from':  return (string)$it['purchase_from'];
            case 'purchase_price': return $it['purchase_price'] !== null ? format_money((string)$it['purchase_price'], null, true) : '';
            case 'category':    return (string)$it['category_name'];
            case 'type':        return (string)$it['type'];
            case 'location':    return $group ? '' : $it['_path'];
            case 'parent':      return (string)$it['parent_name'];
            case 'collection':  return (string)$it['collection_name'];
            case 'tags':        return implode(', ', $tags[(int)$it['id']] ?? []);
            case 'buy_date':    return (string)$it['buy_date'];
            case 'insert_date': return (string)$it['insert_date'];
            case 'comment':     return mb_strimwidth((string)$it['comment'], 0, 600, '…');
        }
        $f = $fieldsById[(int)substr($key, 1)] ?? null;
        if (!$f || !custom_field_applies($f, $it['category_id'] !== null ? (int)$it['category_id'] : null, item_collection_id($it))) {
            return ''; // field doesn't apply to this item's category or collection
        }
        $v = $values[(int)$it['id']][(int)$f['id']] ?? null;
        if ($f['field_type'] === 'checkbox') {
            return $v === '1' ? 'Yes' : 'No';
        }
        if ($f['field_type'] === 'currency') {
            return format_money($v, null, true);
        }
        return mb_strimwidth(field_text($f, $v), 0, 600, '…'); // several values as "a; b"
    };

    // What this list contains (PDF subtitle, XML <filter>)
    $info = [];
    if ($ac = active_collection()) {
        $info[] = 'Collection: ' . $ac['name'];
    }
    $info = array_merge($info, item_filter_describe($filter));
    $docTitle = $title !== '' ? $title : cfg('app_name') . ' inventory';
    $filename = preg_replace('/[^A-Za-z0-9_-]+/', '-', $title !== '' ? $title : 'inventory') . '-' . date('Y-m-d') . '.' . $format;

    if ($format !== 'pdf') {
        // Raw values: complete texts, ISO dates, plain numbers, 1/0 for yes/no, the full location path, photo links
        $cur = site_currency();
        $rawValue = function (array $it, string $key) use ($tags, $values, $fieldsById, $photoUrls, $cur): string|array {
            switch ($key) {
                case 'photo':          return $photoUrls[(int)$it['id']] ?? [];
                case 'active':         return $it['active'] ? '1' : '0';
                case 'quantity':       return fmt_quantity($it['quantity']);
                case 'unit':           return (string)$it['unit'];
                case 'purchase_price': return $it['purchase_price'] !== null ? number_format((float)$it['purchase_price'], $cur['decimals'], '.', '') : '';
                case 'category':       return (string)$it['category_name'];
                case 'location':       return $it['_path'];
                case 'parent':         return (string)$it['parent_name'];
                case 'collection':     return (string)$it['collection_name'];
                case 'tags':           return $tags[(int)$it['id']] ?? [];
            }
            if (isset(ITEM_FIELDS[$key])) {
                return (string)$it[$key];
            }
            $f = $fieldsById[(int)substr($key, 1)] ?? null;
            if (!$f || !custom_field_applies($f, $it['category_id'] !== null ? (int)$it['category_id'] : null, item_collection_id($it))) {
                return '';
            }
            $v = $values[(int)$it['id']][(int)$f['id']] ?? null;
            // several values / NICs as text that the import reads back: "a; b", "WLAN, 192.168.1.20, AA:BB:…; LAN, DHCP"
            return field_is_list($f) ? field_text($f, $v) : (string)$v;
        };
        if ($format === 'xlsx') {
            // Amounts, quantities and number fields as numbers; everything else as text (item IDs keep leading zeros)
            $numeric = fn(string $k): bool => in_array($k, ['quantity', 'purchase_price'], true)
                || (preg_match('/^f(\d+)$/', $k, $m) && in_array($fieldsById[(int)$m[1]]['field_type'] ?? '', ['number', 'currency'], true));
            $rows = [];
            foreach ($items as $it) {
                $row = [];
                foreach ($selected as $k) {
                    $v = $rawValue($it, $k);
                    $v = is_array($v) ? implode(', ', $v) : $v;
                    $row[] = $numeric($k) && is_numeric($v) ? $v + 0 : $v;
                }
                $rows[] = $row;
            }
            export_xlsx(array_map(fn($k) => $columns[$k][0], $selected), $rows, 'Items', $filename,
                array_map(fn($k) => $k === 'photo' ? 40 : max(8, (int)round($columns[$k][1] * 9)), $selected));
        } elseif ($format === 'csv') {
            export_csv($items, $selected, $columns, $rawValue, $delimiter, $filename);
        } else {
            export_xml($items, $selected, $columns, $fieldsById, $rawValue, $docTitle, $info, $filename);
        }
        exit;
    }

    require __DIR__ . '/lib/pdf.php';

    // When grouping by location the location is the group heading, not a column
    $pdfCols = array_values(array_filter($selected, fn($k) => !($group && $k === 'location')));
    if (!$pdfCols) {
        $pdfCols = ['name'];
    }
    $orient = $orientation === 'auto' ? (count($pdfCols) > 6 || ($photoCount !== '1' && in_array('photo', $pdfCols, true)) ? 'L' : 'P') : $orientation;

    $pdf = new StockPdf($orient, 'mm', 'A4');
    $pdf->SetMargins(10, 10, 10);
    $pdf->SetAutoPageBreak(true, 14);
    $pdf->AliasNbPages();
    $pdf->SetTitle($title !== '' ? $title : 'Inventory', true);
    $pdf->SetCreator(cfg('app_name'), true);

    $available = ($orient === 'L' ? 297 : 210) - 20;
    // The photo column has a fixed width (room for 1 or up to 3 photos per line), the others share the rest
    $photoW = in_array('photo', $pdfCols, true) ? ($photoCount === '1' ? 1 : 3) * ($photoSizes[$photoSize] + 1) + 2 : 0;
    $weights = array_map(fn($k) => $columns[$k][1], $pdfCols);
    $sum = array_sum($weights) ?: 1;
    foreach ($pdfCols as $i => $k) {
        $pdf->columns[] = ['label' => $columns[$k][0], 'width' => $k === 'photo' ? $photoW : ($available - $photoW) * $weights[$i] / $sum];
    }

    $info[] = count($items) . ' item(s)';
    $pdf->title = $docTitle;
    $pdf->subtitle = implode('  ·  ', $info);
    $pdf->AddPage();

    $lastGroup = null;
    $n = 0;
    foreach ($items as $it) {
        if ($group && $it['_path'] !== $lastGroup) {
            $pdf->groupRow($it['_path'] !== '' ? $it['_path'] : '(no location)');
            $lastGroup = $it['_path'];
            $n = 0;
        }
        $pdf->row(array_map(fn($k) => $cellValue($it, $k), $pdfCols), $n++ % 2 === 1);
    }
    if (!$items) {
        $pdf->Ln(4);
        $pdf->Cell(0, 6, 'No items match the filters.');
    }

    $pdf->Output('D', $filename);
    exit;
}

layout_header('Export', 'items');
?>
<div class="page-head">
    <div>
        <p class="crumbs"><a href="<?= ROOT ?>items">Items</a></p>
        <h1>Export</h1>
    </div>
</div>

<form method="get" class="form">
    <div class="card">
        <h2>Which items?</h2>
        <div class="item-filter item-filter-flat">
            <?= item_filter_controls($filter, '<button class="btn" type="submit">Update count</button>') ?>
        </div>
        <p class="muted small">
            <strong><?= $count ?></strong> item(s) match<?php if ($ac = active_collection()): ?> in collection <strong><?= h($ac['name']) ?></strong><?php endif; ?>.
        </p>
    </div>

    <div class="card">
        <h2>Which fields?</h2>
        <p class="muted small">
            <a href="#" data-cols="all">All</a> · <a href="#" data-cols="none">None</a> · <a href="#" data-cols="default">Default</a>
        </p>
        <div class="checks">
            <?php foreach ($columns as $key => [$label]): if (!preg_match('/^f\d+$/', $key)): ?>
                <label class="check"><input type="checkbox" name="cols[]" value="<?= h($key) ?>"<?= in_array($key, $selected, true) ? ' checked' : '' ?>> <?= h($label) ?></label>
            <?php endif; endforeach; ?>
        </div>
        <?php if ($fields): ?>
            <h3 class="small muted">Custom fields</h3>
            <div class="checks">
                <?php foreach ($fields as $f): $key = 'f' . $f['id']; ?>
                    <label class="check"><input type="checkbox" name="cols[]" value="<?= h($key) ?>"<?= in_array($key, $selected, true) ? ' checked' : '' ?>>
                        <?= h($f['name']) ?><?php if ($f['category_name']): ?> <span class="tag tag-sm"><?= h($f['category_name']) ?></span><?php endif; ?></label>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <div class="card">
        <h2>Format &amp; order</h2>
        <div class="checks">
            <?php foreach ($formats as $k => $label): ?>
                <label class="check"><input type="radio" name="format" value="<?= $k ?>"<?= $format === $k ? ' checked' : '' ?>> <?= h($label) ?></label>
            <?php endforeach; ?>
        </div>
        <p class="muted small hint-under">PDF: a printable list. CSV (spreadsheets) and XML (other programs): complete, unformatted values; photos as links.</p>
        <div class="form-grid">
            <label>Title
                <input type="text" name="title" value="<?= h($title) ?>" placeholder="<?= h(cfg('app_name')) ?> inventory">
            </label>
            <label>Sort by
                <select name="sort">
                    <?php foreach ($sorts as $k => $label): ?>
                        <option value="<?= $k ?>"<?= $sort === $k ? ' selected' : '' ?>><?= h($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label data-format="csv">Separator
                <select name="delimiter">
                    <option value=";"<?= $delimiter === ';' ? ' selected' : '' ?>>Semicolon ; (Excel in most of Europe)</option>
                    <option value=","<?= $delimiter === ',' ? ' selected' : '' ?>>Comma ,</option>
                </select>
            </label>
        </div>
        <input type="hidden" name="group" value="0">
        <label class="check"><input type="checkbox" name="group" value="1"<?= $group ? ' checked' : '' ?>> Group by location</label>
    </div>

    <div class="card" data-format="pdf">
        <h2>PDF layout</h2>
        <div class="form-grid">
            <label>Photo size
                <select name="photo_size">
                    <option value="s"<?= $photoSize === 's' ? ' selected' : '' ?>>Small (15 mm)</option>
                    <option value="m"<?= $photoSize === 'm' ? ' selected' : '' ?>>Medium (25 mm)</option>
                    <option value="l"<?= $photoSize === 'l' ? ' selected' : '' ?>>Large (40 mm)</option>
                </select>
            </label>
            <label>Photos per item
                <select name="photo_count">
                    <option value="1"<?= $photoCount === '1' ? ' selected' : '' ?>>First photo</option>
                    <option value="3"<?= $photoCount === '3' ? ' selected' : '' ?>>Up to 3</option>
                    <option value="all"<?= $photoCount === 'all' ? ' selected' : '' ?>>All</option>
                </select>
            </label>
            <label>Page orientation
                <select name="orientation">
                    <option value="auto"<?= $orientation === 'auto' ? ' selected' : '' ?>>Automatic</option>
                    <option value="P"<?= $orientation === 'P' ? ' selected' : '' ?>>Portrait</option>
                    <option value="L"<?= $orientation === 'L' ? ' selected' : '' ?>>Landscape</option>
                </select>
            </label>
        </div>
    </div>

    <div class="form-actions">
        <button class="btn btn-primary" type="submit" name="download" value="1">Download</button>
        <a class="btn btn-ghost" href="<?= ROOT ?>items">Cancel</a>
    </div>
</form>

<script>
    (function () {
        const defaults = <?= json_encode($defaultCols) ?>;
        document.querySelectorAll('[data-cols]').forEach(a => a.addEventListener('click', e => {
            e.preventDefault();
            document.querySelectorAll('input[name="cols[]"]').forEach(cb => {
                cb.checked = a.dataset.cols === 'all' || (a.dataset.cols === 'default' && defaults.includes(cb.value));
            });
        }));
        // Show only the options of the chosen format
        const radios = document.querySelectorAll('input[name="format"]');
        const sync = () => {
            const format = document.querySelector('input[name="format"]:checked').value;
            document.querySelectorAll('[data-format]').forEach(el => el.hidden = el.dataset.format !== format);
        };
        radios.forEach(r => r.addEventListener('change', sync));
        sync();
    })();
</script>
<?php layout_footer();
