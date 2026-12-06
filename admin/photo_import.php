<?php
require __DIR__ . '/../lib/bootstrap.php';
require_admin();
require_once __DIR__ . '/../lib/photo_import.php';

// Batch upload of item photos from a zip file (lib/photo_import.php): upload → preview (a dry run) → import.

$dir = data_dir() . '/import';
$pending = $_SESSION['photo_import'] ?? null; // ['file', 'name', 'opt']
if ($pending && !is_file((string)$pending['file'])) {
    $pending = null;
    unset($_SESSION['photo_import']);
}

$result = null;
$error = null;
if (is_post()) {
    $action = $_POST['action'] ?? '';
    if ($action === 'cancel') {
        if ($pending) {
            @unlink($pending['file']);
        }
        unset($_SESSION['photo_import']);
        redirect(url('admin/photo_import'));
    }
    if ($action === 'preview') {
        $up = $_FILES['file'] ?? null;
        if (!$up || ($up['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            $error = t('Choose a zip file.');
        } elseif ($up['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($up['tmp_name'])) {
            $error = t('The upload failed (larger than {size}?).', ['size' => ini_get('upload_max_filesize')]);
        } else {
            if (!is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
            if ($pending) {
                @unlink($pending['file']);
            }
            $file = $dir . '/' . bin2hex(random_bytes(12)) . '.zip';
            move_uploaded_file($up['tmp_name'], $file);
            $pending = $_SESSION['photo_import'] = ['file' => $file, 'name' => mb_substr(basename((string)$up['name']), 0, 120), 'opt' => [
                'replace' => isset($_POST['replace']), 'labels' => isset($_POST['labels'])]];
        }
    }
    if ($pending && in_array($action, ['preview', 'import'], true)) {
        try {
            $result = photo_import_run($pending['file'], $pending['opt'], $action === 'import');
        } catch (RuntimeException $e) {
            $error = $e->getMessage();
            @unlink($pending['file']);
            unset($_SESSION['photo_import']);
            $pending = null;
        }
        if ($result && $result['committed']) {
            @unlink($pending['file']);
            unset($_SESSION['photo_import']);
            audit('import', 'setting', null, 'Photo import', ['File' => ['', $pending['name']],
                'Result' => ['', $result['add'] . ' photo(s) for ' . $result['items'] . ' item(s)' . ($pending['opt']['replace'] ? ', replacing their photos' : '')]]);
            flash(t('Photo import done: {n} photo(s) added to {k} item(s).', ['n' => $result['add'], 'k' => $result['items']]));
            redirect(url('admin/photo_import'));
        }
    }
}

$statusLabels = ['add' => 'Add', 'duplicate' => 'Already there', 'error' => 'Problem', 'ignored' => 'Ignored'];

layout_header('Photo import', 'admin-photo-import');
?>
<div class="page-head">
    <div>
        <h1>Photo import</h1>
        <p class="muted">Add photos to many items at once from a zip file. Each photo is named after the ID of its item.</p>
    </div>
</div>

<?php if ($error): ?><div class="alert alert-error"><?= h($error) ?></div><?php endif; ?>

<?php if ($result): ?>
    <div class="card">
        <h2>Preview of “<?= h($pending['name']) ?>”</h2>
        <p><strong><?= (int)$result['add'] ?></strong> photo(s) for <strong><?= (int)$result['items'] ?></strong> item(s)<?= $pending['opt']['replace'] ? ' — ' . h(t('their current photos are removed')) : '' ?>.</p>
        <?php if ($result['problems']): ?>
            <div class="alert alert-warning"><?= (int)$result['problems'] ?> file(s) have problems and are skipped. The other photos can be imported anyway.</div>
        <?php endif; ?>
        <?php if ($result['rows']): ?>
            <table class="table">
                <thead><tr><th>File</th><th>Item</th><th>Status</th></tr></thead>
                <tbody>
                <?php foreach ($result['rows'] as [$file, $item, $suffix, $status, $msg]): ?>
                    <tr>
                        <td><code><?= h($file) ?></code></td>
                        <td><?php if ($item): ?><a href="<?= h(url('item', ['id' => (int)$item['id']])) ?>" target="_blank"><?= h($item['name']) ?></a>
                                <span class="muted small"><?= h($item['code']) ?></span><?php if ($suffix !== '' && $pending['opt']['labels']): ?> · <span class="small">“<?= h(str_replace('_', ' ', $suffix)) ?>”</span><?php endif; ?>
                            <?php else: ?><span class="muted">—</span><?php endif; ?></td>
                        <td class="<?= in_array($status, ['add', 'error'], true) ? '' : 'muted' ?>"<?= $status === 'error' ? ' style="color: var(--danger)"' : '' ?>>
                            <?= $status === 'add' ? '✓ ' : '' ?><?= h(t($statusLabels[$status])) ?><?= $msg !== '' ? ': ' . h($msg) : '' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php else: ?>
            <p class="muted">The zip file holds no files.</p>
        <?php endif; ?>
        <div class="form-actions">
            <?php if ($result['add']): ?>
                <form method="post" class="inline">
                    <?= csrf_field() ?><input type="hidden" name="action" value="import">
                    <button class="btn btn-primary" type="submit">Import <?= (int)$result['add'] ?> photo(s)</button>
                </form>
            <?php else: ?><span class="muted">Nothing to import.</span><?php endif; ?>
            <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="cancel"><button class="btn btn-ghost" type="submit">Cancel</button></form>
        </div>
    </div>
<?php endif; ?>

<div class="card">
    <h2>Upload a zip file</h2>
    <form method="post" enctype="multipart/form-data" class="form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="preview">
        <label>File <input type="file" name="file" accept=".zip,application/zip" required></label>
        <p class="muted small hint-under">At most <?= h(ini_get('upload_max_filesize')) ?> per zip file; split larger sets into several zip files.</p>
        <label class="check"><input type="checkbox" name="labels" value="1"<?= !empty($pending['opt']['labels']) ? ' checked' : '' ?>> Use the part after the ID as photo label</label>
        <p class="muted small hint-under"><code>AB12CD_back.jpg</code> gets the label “back”.</p>
        <label class="check"><input type="checkbox" name="replace" value="1"<?= !empty($pending['opt']['replace']) ? ' checked' : '' ?>> Replace the items' current photos</label>
        <p class="muted small hint-under">Only for the items that have photos in the zip file. Unticked, the photos are added to the existing ones.</p>
        <div class="form-actions"><button class="btn btn-primary" type="submit">Upload and check</button></div>
        <p class="muted small">Nothing is changed yet: you see what would be imported first.</p>
    </form>
</div>

<div class="card">
    <h2>File names</h2>
    <ul class="small">
        <li><code>&lt;ID&gt;.jpg</code>: the photo of the item with this ID, e.g. <code>AB12CD.jpg</code>.</li>
        <li><code>&lt;ID&gt;_&lt;anything&gt;.jpg</code>: more photos of the same item, e.g. <code>AB12CD_2.jpg</code>, <code>AB12CD_back.png</code>.</li>
        <li>JPG, PNG, GIF and WebP, at most 10 MB each. Folders inside the zip file don't matter; other files are ignored.</li>
        <li>An item without photos gets <code>&lt;ID&gt;.jpg</code> (or else the first by name) as default photo; an item that has photos keeps its default.</li>
        <li>Photos the item already has (the same file) are skipped, so the same zip file can be imported again safely.</li>
    </ul>
</div>
<?php layout_footer();
