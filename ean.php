<?php
require __DIR__ . '/lib/bootstrap.php';
require_once __DIR__ . '/lib/ean.php';

// A scanned product barcode (/ean/<code>): the item with this barcode (EAN field, or as ID), or the product from the
// public databases with "Create item" (name = product name, barcode in the EAN field, or as ID where there is none).

// /ean/<code> from the scanner, /ean?code=… from the manual entry on the scan page
$typed = isset($_GET['code']);
$raw = trim((string)($_GET['code'] ?? $_GET['id'] ?? ''));
// PolStock label short codes typed by hand: SL:LOC:<location id> / SL:ITE:<item code> (see item_qr_code())
if (preg_match('/^SL:LOC:(\d+)$/i', $raw, $m)) {
    redirect(url('locations', ['id' => (int)$m[1]]));
}
if (preg_match('/^SL:ITE:([A-Za-z0-9_-]{1,32})$/i', $raw, $m)) {
    redirect(url('item', ['c' => $m[1]]));
}
// a typed ISBN-10 becomes the book's ISBN-13, unless an item has exactly this ID
if (isbn10_to_13(preg_replace('/[\s-]/', '', $raw)) !== null && ($byCode = item_by_code($raw))) {
    redirect(url('item', ['id' => (int)$byCode['id']]));
}
$ean = ean_normalize($raw);
// ?location=<id> (scanned from a location page): "Create item" puts the new item there
$loc = (int)($_GET['location'] ?? 0);
if (!isset(locations_all()[$loc]) || !location_takes_items($loc)) {
    $loc = 0; // a location with "content in description" takes no items: like scanning without a location
}
$locQuery = ['location' => $loc ?: null];
if ($ean === null) {
    if ($typed) {
        flash($raw === '' ? 'Enter the digits below the barcode.'
            : '“' . $raw . '” is no valid product barcode (EAN-13, EAN-8, UPC-A/E or GTIN-14): check the digits.', 'error');
        redirect(url('scan', [], ['code' => $raw] + $locQuery));
    }
    redirect(url('items', [], ['q' => $raw]));
}
if ($ean !== $raw) {
    redirect(url('ean', ['id' => $ean], $locQuery)); // one URL per product (UPC-E → UPC-A, spaces removed)
}

// Background request from this page (see the script below): download the product photo into the cache, so saving the
// new item doesn't wait for it. The session is released first, so other pages don't wait for the download either.
if (is_post() && ($_POST['action'] ?? '') === 'prefetch') {
    session_write_close();
    ignore_user_abort(true);
    set_time_limit(60);
    $product = ean_lookup($ean, true);
    $url = $product ? ean_photo_url($product) : '';
    header('Content-Type: application/json');
    echo json_encode(['photo' => $url !== '' && ean_photo_prefetch($ean, $url)]);
    exit;
}

// The items with this barcode (EAN field, or as ID: lib/ean.php); scanned from a location page, one already there wins
$matches = ean_items($ean);
$here = $loc ? array_values(array_filter($matches, fn($m) => (int)$m['location_id'] === $loc)) : [];
if ($here) {
    flash('“' . $here[0]['name'] . '” is already in ' . location_path_text($loc) . '.');
    redirect(url('item', ['id' => (int)$here[0]['id']]));
}
if (!$loc && count($matches) === 1) {
    redirect(url('item', ['id' => (int)$matches[0]['id']]));
}

// "Move here": the item (and its sub-items) go to the scanned-from location; a sub-item leaves its parent
if ($loc && $matches && is_post() && ($_POST['action'] ?? '') === 'move') {
    $move = array_values(array_filter($matches, fn($m) => (int)$m['id'] === (int)($_POST['item'] ?? 0)))[0] ?? null;
    if ($move && can_edit_collection(item_collection_id($move))) {
        $itemId = (int)$move['id'];
        $before = item_snapshot($itemId);
        q("UPDATE items SET location_id = ?, parent_id = NULL, missing_since = NULL, missing_by = NULL, updated_at = datetime('now', 'localtime') WHERE id = ?", [$loc, $itemId]);
        audit_item_update($itemId, $before);
        item_sync_locations($itemId);
        flash('“' . $move['name'] . '” moved to ' . location_path_text($loc) . '.');
        redirect(url('locations', ['id' => $loc]));
    }
}

// Several items with this barcode (e.g. the same product in two places): choose one
if (count($matches) > 1) {
    layout_header('Barcode ' . $ean, 'scan');
    ?>
    <div class="page-head">
        <div>
            <p class="crumbs"><a href="<?= h(url('scan', [], $locQuery)) ?>">Scan</a></p>
            <h1>Barcode <code class="code"><?= h($ean) ?></code></h1>
        </div>
    </div>
    <div class="card table-wrap ean-card">
        <h2><?= count($matches) ?> items have this barcode</h2>
        <table class="table">
            <thead><tr><th>Item</th><th>Location</th><th>Quantity</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($matches as $m): ?>
                <tr>
                    <td><a href="<?= h(url('item', ['id' => (int)$m['id']])) ?>"><strong><?= h($m['name']) ?></strong></a> <span class="muted small"><?= h($m['code']) ?></span></td>
                    <td><?= location_path($m['location_id'] !== null ? (int)$m['location_id'] : null) ?></td>
                    <td class="nowrap"><?= h(fmt_quantity_unit($m['quantity'], $m['unit'])) ?></td>
                    <td class="nowrap"><?php if ($loc && can_edit_collection(item_collection_id($m))): ?>
                        <form method="post" class="inline">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="move"><input type="hidden" name="item" value="<?= (int)$m['id'] ?>">
                            <button class="btn btn-sm" type="submit">Move to <?= h(locations_all()[$loc]['name']) ?></button>
                        </form>
                    <?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <div class="form-actions" style="padding: 0 1.25rem 1.25rem">
            <?php [$canAdd] = new_item_collection(); if ($canAdd): ?>
                <a class="btn" href="<?= h(url('item_edit', [], ['ean' => $ean] + $locQuery)) ?>">Create another item</a>
            <?php endif; ?>
            <a class="btn btn-ghost" href="<?= h(url('scan', [], $locQuery)) ?>">Scan again</a>
        </div>
    </div>
    <?php
    layout_footer();
    exit;
}

$existing = $matches[0] ?? null;
if ($existing) {
    // scanned from a location page, the item is somewhere else: offer to move it here
    $itemId = (int)$existing['id'];
    $canMove = can_edit_collection(item_collection_id($existing));
    $parent = $existing['parent_id'] !== null ? q('SELECT id, name FROM items WHERE id = ?', [(int)$existing['parent_id']])->fetch() : null;

    layout_header('Barcode ' . $ean, 'scan');
    ?>
    <div class="page-head">
        <div>
            <p class="crumbs"><a href="<?= h(url('scan', [], $locQuery)) ?>">Scan</a></p>
            <h1>Barcode <code class="code"><?= h($ean) ?></code></h1>
        </div>
    </div>
    <div class="card ean-card">
        <p>This barcode belongs to the item <a href="<?= h(url('item', ['id' => $itemId])) ?>"><strong><?= h($existing['name']) ?></strong></a>,
            now in <?= location_path($existing['location_id'] !== null ? (int)$existing['location_id'] : null) ?>.</p>
        <?php if ($parent): ?>
            <p class="muted small">It is part of “<?= h($parent['name']) ?>”; moving it here makes it a separate item.</p>
        <?php endif; ?>
        <div class="form-actions">
            <?php if ($canMove): ?>
                <form method="post">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="move"><input type="hidden" name="item" value="<?= $itemId ?>">
                    <button class="btn btn-primary" type="submit">Move to <?= h(locations_all()[$loc]['name']) ?></button>
                </form>
            <?php else: ?>
                <span class="muted small">You cannot edit items of this collection, so it cannot be moved.</span>
            <?php endif; ?>
            <a class="btn" href="<?= h(url('item', ['id' => $itemId])) ?>">Open item</a>
            <a class="btn btn-ghost" href="<?= h(url('scan', [], $locQuery)) ?>">Scan again</a>
        </div>
    </div>
    <?php
    layout_footer();
    exit;
}

// "Look up again": forget a cached "not found" (kept 7 days), e.g. after the product was added to Open Pet Food Facts
if (is_post() && ($_POST['action'] ?? '') === 'relookup') {
    q('DELETE FROM ean_cache WHERE ean = ? AND data IS NULL', [$ean]);
    redirect($_SERVER['REQUEST_URI']);
}
$product = ean_lookup($ean);
[$canAdd, $newCid, $why] = new_item_collection();
$ac = active_collection();

// What "Create item" fills in: custom fields named like Brand, Package quantity, Description
$fills = [];
if ($product) {
    $byId = array_column(array_filter(custom_fields_all(), fn($f) => $f['item_category_id'] !== null
        || custom_field_applies($f, null, $newCid !== null ? (int)$newCid : null)), null, 'id'); // like the item form
    foreach (ean_custom_field_values($product, $byId) as $fid => $v) {
        $fills[$byId[$fid]['name']] = $v;
    }
}
$prefetch = $product && $canAdd && ean_photo_url($product) !== ''
    && !ean_photo_cached($ean, ean_photo_url($product));

layout_header('Barcode ' . $ean, 'scan');
?>
<div class="page-head">
    <div>
        <p class="crumbs"><a href="<?= h(url('scan', [], $locQuery)) ?>">Scan</a></p>
        <h1>Barcode <code class="code"><?= h($ean) ?></code></h1>
    </div>
</div>

<div class="card ean-card">
    <?php if ($product): ?>
        <div class="ean-product">
            <?php if ($product['image'] !== ''): ?><img src="<?= h($product['image']) ?>" alt="" class="ean-image" referrerpolicy="no-referrer" loading="lazy"><?php endif; ?>
            <div>
                <h2><?= h($product['name']) ?></h2>
                <?php if ($product['brand'] !== ''): ?><p><strong>Brand:</strong> <?= h($product['brand']) ?></p><?php endif; ?>
                <?php if ($product['quantity'] !== ''): ?><p><strong>Package:</strong> <?= h($product['quantity']) ?></p><?php endif; ?>
                <?php if ($product['description'] !== ''): ?><p><strong>Description:</strong> <?= nl2br(h(mb_strimwidth($product['description'], 0, 400, '…'))) ?></p><?php endif; ?>
                <?php if ($fills): ?>
                    <p class="muted small ean-fills"><strong>Fills the custom fields:</strong>
                        <?= implode(' · ', array_map(fn($n, $v) => h($n) . ' = ' . h(mb_strimwidth(preg_replace('/\s+/', ' ', (string)$v), 0, 40, '…')), array_keys($fills), $fills)) ?></p>
                <?php endif; ?>
                <p class="muted small">From <a href="<?= h($product['url']) ?>" target="_blank" rel="noopener noreferrer"><?= h($product['source']) ?></a> (public database).</p>
            </div>
        </div>
    <?php else: ?>
        <p><span>This product was not found in</span> <?= h(implode(', ', ean_sources_enabled()) ?: '—') ?>.
            <span>Or they could not be reached. You can still create an item with this barcode.</span></p>
        <form method="post" class="inline">
            <?= csrf_field() ?><input type="hidden" name="action" value="relookup">
            <button class="btn btn-sm" type="submit" title="“Not found” is remembered for 7 days; ask the databases again now">↻ Look up again</button>
        </form>
    <?php endif; ?>

    <div class="form-actions">
        <?php if ($canAdd): ?>
            <a class="btn btn-primary" href="<?= h(url('item_edit', [], ['ean' => $ean] + $locQuery)) ?>">Create item<?= $loc ? ' in ' . h(locations_all()[$loc]['name']) : ($ac ? ' in ' . h($ac['name']) : '') ?></a>
        <?php else: ?>
            <span class="muted small"><?= h($why) ?></span>
        <?php endif; ?>
        <a class="btn" href="<?= h(url('items', [], ['q' => $product['name'] ?? $ean])) ?>">Search items<?= $product ? ' for “' . h(mb_strimwidth($product['name'], 0, 30, '…')) . '”' : '' ?></a>
        <a class="btn btn-ghost" href="<?= h(url('scan', [], $locQuery)) ?>">Scan again</a>
    </div>
</div>
<?php if ($prefetch): ?>
<script>
    // Prefetch the product photo on the server while this page is read (used when the new item is saved)
    (function () {
        var body = new FormData();
        body.append('_csrf', <?= json_encode(csrf_token()) ?>);
        body.append('action', 'prefetch');
        fetch(<?= json_encode(url('ean', ['id' => $ean])) ?>, { method: 'POST', body: body, credentials: 'same-origin', keepalive: true })
            .catch(function () { /* the item form downloads it on save instead */ });
    })();
</script>
<?php endif; ?>
<?php layout_footer();
