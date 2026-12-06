<?php
require __DIR__ . '/lib/bootstrap.php';

// Scanner: reads PolStock QR labels (opens the location / item) and other codes such as product barcodes
// (searches the items) with the phone camera. Decoding happens in the browser, see assets/scan.js.

// ?location=<id> (Scan button on a location page): new barcode items are created in that location
$loc = (int)($_GET['location'] ?? 0);
if (!isset(locations_all()[$loc])) {
    $loc = 0;
}

layout_header('Scan', 'scan');
?>
<div class="scanner" id="scanner" data-root="<?= h(ROOT) ?>" data-location="<?= $loc ?: '' ?>" data-zxing="<?= h(ROOT) ?>assets/vendor/zxing.min.js?v=<?= (int)@filemtime(__DIR__ . '/assets/vendor/zxing.min.js') ?>">
    <?php if ($loc): ?>
        <p class="muted small scan-location">New barcode items go into <strong><?= h(location_path_text($loc)) ?></strong>.</p>
    <?php endif; ?>
    <div class="scan-view">
        <video playsinline muted autoplay></video>
        <div class="scan-frame" aria-hidden="true"></div>
    </div>
    <p class="scan-status" aria-live="polite">Starting the camera…</p>
    <div class="scan-result card" hidden>
        <p>Found: <code class="scan-text"></code></p>
        <p class="muted small scan-foreign" hidden>This is a link to another website; it is not opened automatically.</p>
        <div class="form-actions">
            <a class="btn btn-primary scan-search" href="#">Search items for it</a>
            <button type="button" class="btn scan-again">Scan again</button>
        </div>
    </div>
    <div class="scan-actions">
        <button type="button" class="btn scan-torch" hidden>🔦 Light</button>
        <label class="btn scan-photo">🖼️ Photo<input type="file" accept="image/*" capture="environment" hidden></label>
        <?php if (can_edit_anything()): ?><a class="btn" href="<?= h(url('batch', [], $loc ? ['location' => $loc] : [])) ?>" title="Scan many products in a row into one location">🔁 Batch scan</a><?php endif; ?>
        <a class="btn btn-ghost scan-close" href="<?= h(ROOT) ?>">Close</a>
    </div>
    <form class="scan-manual" method="get" action="<?= h(ROOT) ?>ean">
        <?php if ($loc): ?><input type="hidden" name="location" value="<?= $loc ?>"><?php endif; ?>
        <label for="scan-code">Or type the barcode or label code</label>
        <div class="scan-manual-row">
            <input type="text" id="scan-code" name="code" autocomplete="off" autocapitalize="characters" maxlength="40"
                   placeholder="e.g. 4006381333931 or SL:LOC:12" value="<?= h(mb_substr((string)($_GET['code'] ?? ''), 0, 40)) ?>">
            <button class="btn btn-primary" type="submit">Look up</button>
        </div>
    </form>
    <p class="muted small scan-hint">Point the camera at a PolStock label (<code>SL:LOC:…</code> / <code>SL:ITE:…</code>) or a QR code with a <code>url:</code> link to a location or item (opens it), a product barcode (EAN/UPC: opens the item with this barcode, or looks the product up to create an item) or any other code (searches the items).</p>
    <p class="muted small scan-qr-only" hidden>The barcode reader could not be loaded; only QR codes can be read. Reload the page to try again.</p>
</div>
<script src="<?= h(ROOT) ?>assets/vendor/jsQR.min.js"></script>
<script src="<?= h(ROOT) ?>assets/scan.js?v=<?= (int)@filemtime(__DIR__ . '/assets/scan.js') ?>"></script>
<?php layout_footer();
