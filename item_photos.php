<?php
require __DIR__ . '/lib/bootstrap.php';

// The photos of an item: labels, default photo, remove, add (upload or from the picture library).
// New items get their first photos in the item form (item_edit.php).

$id = (int)($_GET['id'] ?? 0);
$item = q('SELECT * FROM items WHERE id = ?', [$id])->fetch();
if (!$item) {
    not_found('This item does not exist.');
}
if (!can_edit_collection(item_collection_id($item))) {
    forbidden('You cannot edit items of this collection.');
}
$images = item_images($id);
$errors = [];

if (is_post()) {
    $removeImages = array_map('intval', (array)($_POST['remove_images'] ?? []));
    $imageLabels = array_map(fn($v) => mb_substr(trim((string)$v), 0, 100), (array)($_POST['image_label'] ?? []));
    $newLabels = array_map(fn($v) => mb_substr(trim((string)$v), 0, 100), (array)($_POST['new_label'] ?? []));
    $defaultChoice = (string)($_POST['default_image'] ?? ''); // "<photo id>", "new:<n>" or "lib:<library id>"
    $uploads = [];
    foreach (uploaded_files('images') as $n => $upload) {
        [$ext, $err] = image_check($upload);
        if ($err) {
            $errors[] = $err;
        } elseif ($ext) {
            $uploads[] = [$upload, $ext, $n];
        }
    }
    if (count($uploads) > 20) {
        $errors[] = 'Please upload at most 20 images at once.';
    }
    if ($errors && $uploads) {
        $errors[] = 'Please select the new images again.';
    }

    if (!$errors) {
        $auditBefore = item_snapshot($id);
        $pdo = db();
        $pdo->beginTransaction();
        $newFiles = [];
        $deleteFiles = [];
        try {
            $order = 0;
            $defaultId = null;
            foreach ($images as $img) {
                if (in_array((int)$img['id'], $removeImages, true)) {
                    q('DELETE FROM item_images WHERE id = ? AND item_id = ?', [$img['id'], $id]);
                    $deleteFiles[] = $img['file'];
                    continue;
                }
                $label = array_key_exists($img['id'], $imageLabels) ? $imageLabels[$img['id']] : (string)$img['label'];
                q('UPDATE item_images SET label = ? WHERE id = ?', [$label !== '' ? $label : null, $img['id']]);
                $order = max($order, (int)$img['sort_order']);
                if ($defaultChoice === (string)$img['id']) {
                    $defaultId = (int)$img['id'];
                }
            }
            foreach (library_picks() as $pick) { // the item gets its own copy of a library picture
                if ($copy = image_copy($pick['file'])) {
                    $newFiles[] = $copy;
                    q('INSERT INTO item_images (item_id, file, sort_order) VALUES (?, ?, ?)', [$id, $copy, ++$order]);
                    if ($defaultChoice === 'lib:' . $pick['id']) {
                        $defaultId = (int)$pdo->lastInsertId();
                    }
                }
            }
            foreach ($uploads as [$upload, $ext, $n]) {
                $newFiles[] = $file = image_save($upload, $ext);
                $label = $newLabels[$n] ?? '';
                q('INSERT INTO item_images (item_id, file, sort_order, label) VALUES (?, ?, ?, ?)', [$id, $file, ++$order, $label !== '' ? $label : null]);
                if ($defaultChoice === 'new:' . $n) {
                    $defaultId = (int)$pdo->lastInsertId();
                }
            }
            if ($defaultId) {
                q('UPDATE item_images SET is_default = (id = ?) WHERE item_id = ?', [$defaultId, $id]);
            }
            item_images_fix_default($id); // exactly one default (e.g. when the default photo was removed)
            q("UPDATE items SET updated_at = datetime('now', 'localtime') WHERE id = ?", [$id]);
            audit_item_update($id, $auditBefore);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            array_map('image_delete_file', $newFiles);
            throw $e;
        }
        array_map('image_delete_file', $deleteFiles);
        flash(t('Photos saved.'));
        redirect(url('item', ['id' => $id]));
    }
}

layout_header(t('Photos') . ' · ' . $item['name'], 'items');
?>
<div class="page-head">
    <div>
        <p class="crumbs"><a href="<?= h(url('items')) ?>">Items</a> › <a href="<?= h(url('item', ['id' => $id])) ?>"><?= h($item['name']) ?></a></p>
        <h1>Photos</h1>
    </div>
</div>

<?php foreach ($errors as $e): ?><div class="alert alert-error"><?= h($e) ?></div><?php endforeach; ?>

<form method="post" class="card form" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <?php if ($images): ?>
        <div class="image-edit-grid">
            <?php $chosenDefault = (string)($_POST['default_image'] ?? ''); ?>
            <?php foreach ($images as $img): ?>
                <div class="image-edit">
                    <a href="<?= image_url($img) ?>" target="_blank"><?= image_tag($img, 'item-thumb item-thumb-lg') ?></a>
                    <input type="text" class="image-label" name="image_label[<?= (int)$img['id'] ?>]" maxlength="100" placeholder="Label (optional)"
                           value="<?= h((string)($_POST['image_label'][$img['id']] ?? $img['label'] ?? '')) ?>">
                    <label class="check"><input type="radio" name="default_image" value="<?= (int)$img['id'] ?>"
                            <?= ($chosenDefault !== '' ? $chosenDefault === (string)$img['id'] : (bool)$img['is_default']) ? ' checked' : '' ?>> Default photo</label>
                    <label class="check"><input type="checkbox" name="remove_images[]" value="<?= (int)$img['id'] ?>"<?= in_array((int)$img['id'], array_map('intval', (array)($_POST['remove_images'] ?? [])), true) ? ' checked' : '' ?>> Remove</label>
                </div>
            <?php endforeach; ?>
        </div>
    <?php else: ?>
        <p class="muted">This item has no photos yet.</p>
    <?php endif; ?>

    <?= library_picker($item['category_id'] !== null ? (int)$item['category_id'] : null) ?>
    <label class="file-drop">
        <input type="file" name="images[]" id="images" accept="image/*" multiple>
        <span>📷 Add photos <span class="muted small">(JPG, PNG, GIF, WebP; large photos are shrunk before upload)</span></span>
    </label>
    <div class="image-edit-grid" id="image-preview"></div>
    <?php if (is_admin()): ?>
        <p class="muted small">Manage the pictures in the <a href="<?= h(url('admin/library')) ?>">Picture library</a>.
            Photos for many items at once: <a href="<?= h(url('admin/photo_import')) ?>">Photo import</a>.</p>
    <?php endif; ?>

    <div class="form-actions">
        <button class="btn btn-primary" type="submit">Save</button>
        <a class="btn btn-ghost" href="<?= h(url('item', ['id' => $id])) ?>">Cancel</a>
    </div>
</form>
<script src="<?= ROOT ?>assets/images.js?v=<?= (int)@filemtime(APP_DIR . '/assets/images.js') ?>"></script>
<?php layout_footer();
