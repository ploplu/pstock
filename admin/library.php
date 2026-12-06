<?php
require __DIR__ . '/../lib/bootstrap.php';
require_admin();

// Picture library: default images (e.g. a generic photo of a drill) that can be added to items in the item form.
// An item gets its own copy, so changing or deleting a library image never touches items.

$categories = item_categories_all();
$categoryIds = array_map(fn($c) => (int)$c['id'], $categories);
$errors = [];

if (is_post()) {
    $action = $_POST['action'] ?? '';
    $categoryId = (int)($_POST['category_id'] ?? 0) ?: null;
    if ($categoryId !== null && !in_array($categoryId, $categoryIds, true)) {
        $categoryId = null;
    }

    if ($action === 'upload') {
        $added = [];
        $files = uploaded_files('images');
        if (count($files) > 50) {
            $errors[] = t('Please upload at most 50 images at once.');
        } else {
            foreach ($files as $upload) {
                [$ext, $err] = image_check($upload);
                if ($err) {
                    $errors[] = $upload['name'] . ': ' . $err;
                } elseif ($ext) {
                    // the file name (without extension, _ and - as spaces) is the image's name
                    $name = trim(preg_replace('/[\s_-]+/u', ' ', pathinfo((string)$upload['name'], PATHINFO_FILENAME)));
                    $name = mb_substr($name !== '' ? mb_strtoupper(mb_substr($name, 0, 1)) . mb_substr($name, 1) : t('Picture'), 0, 100);
                    $file = image_save($upload, $ext);
                    q('INSERT INTO library_images (file, name, category_id) VALUES (?, ?, ?)', [$file, $name, $categoryId]);
                    $added[] = $name;
                }
            }
            if (!$added && !$errors) {
                $errors[] = t('Choose one or more images.');
            }
        }
        if ($added) {
            audit('create', 'library_image', null, implode(', ', $added), ['Pictures' => ['', (string)count($added)]]);
            flash(t('{n} picture(s) added to the library.', ['n' => count($added)]));
            if (!$errors) {
                redirect(url('admin/library'));
            }
        }
    }

    $row = in_array($action, ['save', 'delete'], true) ? q('SELECT * FROM library_images WHERE id = ?', [(int)($_POST['id'] ?? 0)])->fetch() : null;
    if ($row && $action === 'save') {
        $name = mb_substr(post_str('name'), 0, 100);
        if ($name === '') {
            $errors[] = t('Name is required.');
        } else {
            q('UPDATE library_images SET name = ?, category_id = ? WHERE id = ?', [$name, $categoryId, $row['id']]);
            $catName = fn($id) => $id ? (string)q('SELECT name FROM item_categories WHERE id = ?', [$id])->fetchColumn() : '';
            $changes = array_filter([
                'Name'     => [$row['name'], $name],
                'Category' => [$catName($row['category_id']), $catName($categoryId)],
            ], fn($c) => $c[0] !== $c[1]);
            if ($changes) {
                audit('update', 'library_image', (int)$row['id'], $name, $changes);
            }
            flash(t('Picture “{name}” saved.', ['name' => $name]));
            redirect(url('admin/library'));
        }
    }
    if ($row && $action === 'delete') {
        q('DELETE FROM library_images WHERE id = ?', [$row['id']]);
        image_delete_file($row['file']); // items have their own copies
        audit('delete', 'library_image', (int)$row['id'], $row['name']);
        flash(t('Picture “{name}” deleted.', ['name' => $row['name']]));
        redirect(url('admin/library'));
    }
}

$images = library_images();
$catOptions = function (?int $selected) use ($categories): string {
    $out = '<option value="">' . h(t('All categories')) . '</option>';
    foreach ($categories as $c) {
        $out .= '<option value="' . (int)$c['id'] . '"' . ((int)$selected === (int)$c['id'] ? ' selected' : '') . '>' . h($c['name']) . '</option>';
    }
    return $out;
};

layout_header('Picture library', 'admin-library');
?>
<div class="page-head">
    <div>
        <h1>Picture library</h1>
        <p class="muted">Default pictures for items, e.g. a generic photo of a drill or a product. In the item form they can be added to an item's photos;
            the item gets its own copy.</p>
    </div>
</div>

<?php foreach ($errors as $e): ?><div class="alert alert-error"><?= h($e) ?></div><?php endforeach; ?>

<div class="card">
    <h2>Add pictures</h2>
    <form method="post" enctype="multipart/form-data" class="form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="upload">
        <label class="file-drop">
            <input type="file" name="images[]" accept="image/*" multiple required>
            <span>🖼️ Choose pictures <span class="muted small">(JPG, PNG, GIF, WebP; the file name becomes the picture's name)</span></span>
        </label>
        <label>Offered for <select name="category_id"><?= $catOptions(null) ?></select></label>
        <p class="muted small hint-under">In the item form, pictures of the item's category are offered first; pictures for all categories are offered for every item.</p>
        <div class="form-actions"><button class="btn btn-primary" type="submit">Upload</button></div>
    </form>
</div>

<div class="card">
    <h2>Pictures <span class="count"><?= count($images) ?></span></h2>
    <?php if (!$images): ?>
        <p class="muted">No pictures yet.</p>
    <?php else: ?>
        <div class="library-grid">
            <?php foreach ($images as $img): ?>
                <div class="library-card">
                    <a href="<?= library_image_url($img) ?>" target="_blank"><img class="item-thumb item-thumb-lg" src="<?= library_image_url($img, true) ?>" alt="<?= h($img['name']) ?>" loading="lazy"></a>
                    <form method="post" class="form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="save">
                        <input type="hidden" name="id" value="<?= (int)$img['id'] ?>">
                        <input type="text" name="name" value="<?= h($img['name']) ?>" maxlength="100" required aria-label="Name">
                        <select name="category_id" aria-label="Offered for"><?= $catOptions($img['category_id'] !== null ? (int)$img['category_id'] : null) ?></select>
                        <button class="btn btn-sm" type="submit">Save</button>
                    </form>
                    <form method="post" class="inline" data-confirm="Delete the picture “<?= h($img['name']) ?>”? Items keep their copies.">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="id" value="<?= (int)$img['id'] ?>">
                        <button class="btn btn-sm btn-danger" type="submit">Delete</button>
                    </form>                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>
<?php layout_footer();
