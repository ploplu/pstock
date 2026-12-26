<?php
require __DIR__ . '/lib/bootstrap.php';
require_once __DIR__ . '/lib/ean.php';

// Batch scan (assets/batch.js): scan a location label once, then product barcodes one after another. Each barcode is
// looked up (the item with this barcode in its EAN field or as ID, else the public product databases); enter the quantity
// and save: an existing item gets the quantity added (and optionally moves here), a new product becomes a new item in this
// location with the barcode in its EAN field (or as ID without one), its name, brand and photo. Then the camera scans the next barcode.

if (!can_edit_anything()) {
    forbidden(t('You do not have permission to do this'));
}
[$canAdd, $newCid, $why] = new_item_collection();

/** JSON answer for batch.js. */
function batch_answer(array $data): never
{
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if (is_post()) {
    $action = $_POST['action'] ?? '';
    $loc = (int)($_POST['location'] ?? 0);
    if (!isset(locations_all()[$loc])) {
        batch_answer(['ok' => false, 'message' => t('Scan or choose a location first.')]);
    }
    if (!location_takes_items($loc)) {
        batch_answer(['ok' => false, 'message' => location_no_items_message($loc)]);
    }
    $ean = ean_normalize((string)($_POST['ean'] ?? ''));
    if ($ean === null) {
        batch_answer(['ok' => false, 'message' => t('“{name}” is not a product barcode (EAN/UPC).', ['name' => mb_substr((string)($_POST['ean'] ?? ''), 0, 40)])]);
    }
    // the item with this barcode (EAN field, or as ID: lib/ean.php); with several, the one in this location
    $matches = ean_items($ean);
    $existing = array_values(array_filter($matches, fn($m) => (int)$m['location_id'] === $loc))[0] ?? $matches[0] ?? null;

    if ($action === 'lookup') {
        $product = $existing ? null : ean_lookup($ean);
        batch_answer(['ok' => true, 'ean' => $ean,
            'existing' => $existing ? [
                'id' => (int)$existing['id'], 'name' => $existing['name'], 'url' => url('item', ['id' => (int)$existing['id']]),
                'quantity' => fmt_quantity_unit($existing['quantity'], $existing['unit']),
                'location' => location_path_text($existing['location_id'] !== null ? (int)$existing['location_id'] : null),
                'here' => (int)$existing['location_id'] === $loc, 'editable' => can_edit_collection(item_collection_id($existing)),
            ] : null,
            'product' => $product ? ['name' => $product['name'], 'brand' => $product['brand'], 'quantity' => $product['quantity'],
                                     'image' => $product['image'] ?: ean_photo_url($product), 'source' => $product['source']] : null,
            'canAdd' => $canAdd, 'why' => $why,
        ]);
    }

    if ($action === 'save') {
        $qty = str_replace(',', '.', trim((string)($_POST['qty'] ?? '1')));
        if (!is_numeric($qty) || (float)$qty <= 0) {
            batch_answer(['ok' => false, 'message' => t('The amount must be a number above 0, e.g. 2 or 0.5')]);
        }
        $qty = round((float)$qty, 3);
        if ($existing) {
            if (!can_edit_collection(item_collection_id($existing))) {
                batch_answer(['ok' => false, 'message' => t('You cannot edit items of this collection')]);
            }
            $id = (int)$existing['id'];
            $before = item_snapshot($id);
            $move = !empty($_POST['move']) && (int)$existing['location_id'] !== $loc;
            q("UPDATE items SET quantity = COALESCE(quantity, 0) + ?, active = 1" . ($move ? ', location_id = ?, parent_id = NULL' : '')
                . ", updated_at = datetime('now', 'localtime') WHERE id = ?", $move ? [$qty, $loc, $id] : [$qty, $id]);
            if ($move) {
                item_sync_locations($id);
            }
            audit_item_update($id, $before);
            $now = q('SELECT quantity, unit FROM items WHERE id = ?', [$id])->fetch();
            batch_answer(['ok' => true, 'message' => t('{name}: +{n}, now {k}.', ['name' => $existing['name'], 'n' => fmt_quantity($qty), 'k' => fmt_quantity_unit($now['quantity'], $now['unit'])])
                . ($move ? ' ' . t('Moved here.') : ''), 'url' => url('item', ['id' => $id])]);
        }
        if (!$canAdd) {
            batch_answer(['ok' => false, 'message' => $why]);
        }
        $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 300);
        if ($name === '') {
            batch_answer(['ok' => false, 'message' => t('Name is required.')]);
        }
        $category = (int)($_POST['category'] ?? 0) ?: null;
        if ($category !== null && !isset(array_column(item_categories_all(), null, 'id')[$category])) {
            $category = null;
        }
        $product = ean_lookup($ean, true);
        // the barcode goes into the EAN field and the ID is generated; without an EAN field the barcode is the ID
        $eanField = ean_field_for($category, $newCid);
        $code = $eanField || item_by_code($ean) ? item_code_generate() : $ean;
        $brand = trim((string)($_POST['brand'] ?? '')) ?: ($product['brand'] ?? '');
        if ($product && $brand === ($product['brand'] ?? '') && ean_item_brand($product, custom_fields_for_item($category, $newCid)) === '') {
            $brand = ''; // a book's authors go into its Author field, not into Brand
        }
        $pdo = db();
        $pdo->beginTransaction();
        q('INSERT INTO items (code, name, brand, location_id, collection_id, category_id, quantity, insert_date) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$code, $name, $brand !== '' ? $brand : null, $loc, $newCid, $category, $qty, date('Y-m-d')]);
        $id = (int)$pdo->lastInsertId();
        // custom fields like the item form: from the product data (Brand, Package quantity, Description …), then the fields' defaults
        $vals = $product ? ean_custom_field_values($product, custom_fields_for_item($category, $newCid)) : [];
        if ($eanField) {
            $vals[(int)$eanField['id']] = $ean;
        }
        foreach (custom_fields_for_item($category, $newCid) as $f) {
            if (!isset($vals[(int)$f['id']]) && trim((string)($f['default_value'] ?? '')) !== '') {
                $vals[(int)$f['id']] = $f['default_value'];
            }
        }
        foreach ($vals as $fid => $v) {
            q('INSERT INTO item_field_values (item_id, field_id, value) VALUES (?, ?, ?)', [$id, $fid, (string)$v]);
        }
        if ($category !== null) {
            category_tasks_apply($id, $category, false);
        }
        $pdo->commit();
        // the product photo (cached by the lookup when possible)
        $photo = false;
        if ($product && ($url = ean_photo_url($product)) !== '' && ($dl = ean_photo_for_item($ean, $url))) {
            try {
                q('INSERT INTO item_images (item_id, file, sort_order, is_default) VALUES (?, ?, 1, 1)', [$id, image_save_file($dl[0], $dl[1])]);
                $photo = true;
            } catch (Throwable $e) {
                // no photo then
            }
        }
        audit('create', 'item', $id, $name, audit_initial(item_snapshot($id)) + ['Batch scan' => ['', 'barcode ' . $ean]], $newCid);
        batch_answer(['ok' => true, 'message' => t('“{name}” created ({n}).', ['name' => $name, 'n' => fmt_quantity($qty)]) . ($photo ? ' 📷' : ''),
                      'url' => url('item', ['id' => $id])]);
    }
    batch_answer(['ok' => false, 'message' => 'Unknown action']);
}

$loc = (int)($_GET['location'] ?? 0);
$loc = isset(locations_all()[$loc]) ? $loc : 0;
$loc = isset(locations_all()[$loc]) && location_takes_items($loc) ? $loc : 0;
layout_header('Batch scan', 'batch');
?>
<div class="page-head">
    <div>
        <h1>Batch scan</h1>
        <p class="muted">Scan a location label, then the barcodes of the products one after another: enter the quantity, save, next.</p>
    </div>
</div>
<?php if (!$canAdd): ?><div class="alert alert-warning small"><?= h($why) ?> <span>Existing items can still be counted.</span></div><?php endif; ?>

<?php $msg = [ // texts of assets/batch.js, in the user's language
    'scanLocation' => t('Scan a location label, or choose the location above.'),
    'scanProduct'  => t('Scan the barcode of a product.'),
    'locationSet'  => t('Location: {name}. Now scan the products.'),
    'looking'      => t('Looking up {code}…'),
    'saving'       => t('Saving…'),
    'known'        => t('Already here as {name} ({qty}) in {where}.'),
    'notFound'     => t('Not found in the product databases: enter a name.'),
    'from'         => t('From {source}'),
    'noLocation'   => t('Scan or choose a location first.'),
    'notEan'       => t('This is not a product barcode or location label: {code}'),
    'failed'       => t('Something went wrong. Try again.'),
    'cantAdd'      => t('You cannot add new items here.'),
    'cantEdit'     => t('You cannot edit items of this collection'),
    'noCamera'     => t('The camera is not available here (it needs HTTPS). Use “Photo” or type the barcode.'),
    'denied'       => t('Camera access was denied. Allow the camera for this site in the browser settings, or use “Photo”.'),
    'noPhotoCode'  => t('No code found in the photo. Try again closer and sharper.'),
]; ?>
<div class="batch" id="batch" data-csrf="<?= h(csrf_token()) ?>" data-post="<?= h(url('batch')) ?>" data-msg="<?= h(json_encode($msg, JSON_UNESCAPED_UNICODE)) ?>"
     data-zxing="<?= h(ROOT) ?>assets/vendor/zxing.min.js?v=<?= (int)@filemtime(__DIR__ . '/assets/vendor/zxing.min.js') ?>">
    <div class="card batch-where">
        <label>Location
            <select id="batch-location">
                <option value="">— scan a location label or choose —</option>
                <?php foreach (locations_all() as $lid => $l): ?>
                    <option value="<?= (int)$lid ?>"<?= $lid === $loc ? ' selected' : '' ?><?= location_takes_items((int)$lid) ? '' : ' disabled' ?>><?= h(location_path_text((int)$lid)) ?><?= location_takes_items((int)$lid) ? '' : ' (' . h(t('content in description')) . ')' ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <div class="batch-options">
            <label>Category of new items
                <select id="batch-category">
                    <option value="">— none —</option>
                    <?php foreach (item_categories_all() as $c): ?><option value="<?= (int)$c['id'] ?>"><?= h($c['name']) ?></option><?php endforeach; ?>
                </select>
            </label>
            <label class="check"><input type="checkbox" id="batch-move" checked> Move items found elsewhere to this location</label>
            <?php if ($canAdd): ?><p class="muted small">New items go into <?= $ac ? '<strong>' . h($ac['name']) . '</strong>' : h(t('the collection you can edit')) ?>.</p><?php endif; ?>
        </div>
    </div>

    <div class="scan-view batch-view">
        <video playsinline muted autoplay></video>
        <div class="scan-frame" aria-hidden="true"></div>
    </div>
    <p class="scan-status batch-status" aria-live="polite">Starting the camera…</p>

    <div class="card batch-result" hidden>
        <div class="batch-product">
            <img class="batch-image" alt="" hidden referrerpolicy="no-referrer">
            <div>
                <p class="muted small batch-ean"></p>
                <p class="batch-known" hidden></p>
                <label class="batch-name-wrap">Name <input type="text" class="batch-name" maxlength="300"></label>
                <p class="muted small batch-source" hidden></p>
            </div>
        </div>
        <form class="inline-form batch-save">
            <label>Quantity <input type="text" inputmode="decimal" class="batch-qty input-num" value="1" required></label>
            <button class="btn btn-primary" type="submit">Save &amp; next</button>
            <button class="btn btn-ghost batch-skip" type="button">Skip</button>
        </form>
    </div>

    <div class="scan-actions">
        <button type="button" class="btn scan-torch" hidden>🔦 Light</button>
        <label class="btn scan-photo">🖼️ Photo<input type="file" accept="image/*" capture="environment" hidden></label>
    </div>
    <form class="scan-manual batch-manual">
        <label for="batch-code">Or type the barcode</label>
        <div class="scan-manual-row">
            <input type="text" id="batch-code" inputmode="numeric" autocomplete="off" maxlength="40" placeholder="e.g. 4006381333931 or SL:LOC:12">
            <button class="btn btn-primary" type="submit">Look up</button>
        </div>
    </form>

    <div class="card batch-log-card" hidden>
        <h2>Done <span class="count batch-count">0</span></h2>
        <ul class="batch-log"></ul>
    </div>
</div>
<script src="<?= h(ROOT) ?>assets/vendor/jsQR.min.js"></script>
<script src="<?= h(ROOT) ?>assets/batch.js?v=<?= (int)@filemtime(__DIR__ . '/assets/batch.js') ?>"></script>
<?php layout_footer();
