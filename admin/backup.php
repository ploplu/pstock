<?php
require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/backup.php';
require_admin();

// Backup & restore: create, download, delete and restore backups (database + photos) in data/backups.

function backup_size(int $bytes): string
{
    return $bytes >= 1048576 ? number_format($bytes / 1048576, 1) . ' MB' : max(1, (int)round($bytes / 1024)) . ' KB';
}

if (isset($_GET['download'])) {
    $path = backup_path((string)$_GET['download']);
    if (!$path) {
        not_found('Backup not found.');
    }
    header('Content-Type: application/zip');
    header('Content-Length: ' . filesize($path));
    header('Content-Disposition: attachment; filename="' . basename($path) . '"');
    readfile($path);
    exit;
}

if (is_post()) {
    $action = $_POST['action'] ?? '';
    $name = (string)($_POST['name'] ?? '');

    if ($action === 'create') {
        try {
            $file = backup_create();
            audit('backup', 'backup', null, $file);
            flash("Backup “{$file}” created.");
        } catch (Throwable $e) {
            flash('The backup failed: ' . $e->getMessage(), 'error');
        }
        redirect(url('admin/backup'));
    }

    // One step of the progress bar (JavaScript); answers with JSON
    if ($action === 'thumbs_batch') {
        header('Content-Type: application/json');
        if (!function_exists('imagecreatetruecolor')) {
            http_response_code(500);
            exit(json_encode(['error' => 'Thumbnails need the PHP extension GD (extension=gd in php.ini).']));
        }
        session_write_close(); // don't block other pages of this user while the batch runs
        exit(json_encode(image_thumbs_rebuild_batch((int)($_POST['offset'] ?? 0))));
    }

    // Without JavaScript: everything in one request
    if ($action === 'thumbs') {
        if (!function_exists('imagecreatetruecolor')) {
            flash('Thumbnails need the PHP extension GD (extension=gd in php.ini).', 'error');
        } else {
            [$made, $failed] = image_thumbs_rebuild();
            flash("$made thumbnail(s) made." . ($failed ? " $failed photo(s) could not be read; they are shown without a thumbnail." : ''), $failed ? 'warning' : 'success');
        }
        redirect(url('admin/backup') . '#thumbs');
    }

    if ($action === 'delete' && ($path = backup_path($name))) {
        unlink($path);
        audit('delete', 'backup', null, basename($path));
        flash('Backup “' . basename($path) . '” deleted.');
        redirect(url('admin/backup'));
    }

    if ($action === 'upload') {
        $upload = $_FILES['file'] ?? null;
        $err = $upload['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($err === UPLOAD_ERR_NO_FILE) {
            flash('Choose a backup file first.', 'error');
        } elseif ($err !== UPLOAD_ERR_OK) {
            flash('The upload failed. Larger than ' . ini_get('upload_max_filesize') . '? Copy the file into data/backups/ on the server instead.', 'error');
        } elseif (!preg_match('/\.zip$/i', (string)$upload['name'])) {
            flash('A backup is a .zip file.', 'error');
        } else {
            $base = trim(preg_replace('/[^A-Za-z0-9_-]+/', '-', pathinfo((string)$upload['name'], PATHINFO_FILENAME)), '-');
            $file = 'uploaded-' . date('Ymd-His') . '-' . mb_substr($base !== '' ? $base : 'backup', 0, 60) . '.zip';
            if (move_uploaded_file($upload['tmp_name'], backup_dir() . '/' . $file)) {
                redirect(url('admin/backup', ['check' => $file]));
            }
            flash('Could not save the uploaded file.', 'error');
        }
        redirect(url('admin/backup'));
    }

    if ($action === 'restore' && ($path = backup_path($name))) {
        try {
            $safety = backup_restore($path);
        } catch (Throwable $e) {
            flash('Restore failed: ' . $e->getMessage(), 'error');
            redirect(url('admin/backup', ['check' => basename($path)]));
        }
        logout_user();
        flash('Backup “' . basename($path) . "” restored. The previous state was saved as “{$safety}”. Please log in again.");
        redirect(url('login'));
    }

    flash('Backup not found.', 'error');
    redirect(url('admin/backup'));
}

// Step 2 of a restore: check the chosen backup and ask for confirmation
$checkName = (string)($_GET['check'] ?? '');
$checkPath = $checkName !== '' ? backup_path($checkName) : null;
$check = $checkPath ? backup_inspect($checkPath) : null;

$backups = backup_list();

layout_header('Backup & restore', 'admin-backup');
?>
<div class="page-head"><h1>Backup &amp; restore</h1></div>

<?php if ($checkName !== '' && !$checkPath): ?>
    <div class="alert alert-error">Backup “<?= h($checkName) ?>” not found.</div>
<?php elseif ($check): $m = $check['manifest'] ?? []; $info = $check['info']; ?>
    <div class="card">
        <h2>Restore “<?= h(basename($checkPath)) ?>”?</h2>
        <?php foreach ($check['errors'] as $e): ?><div class="alert alert-error"><?= h($e) ?></div><?php endforeach; ?>
        <?php if ($info): ?>
            <table class="table">
                <tbody>
                <?php if (!empty($m['created_at'])): ?><tr><th>Created</th><td><?= h(date('Y-m-d H:i', strtotime($m['created_at']) ?: 0)) ?></td></tr><?php endif; ?>
                <?php if (!empty($m['site_name'])): ?><tr><th>Site</th><td><?= h($m['site_name']) ?></td></tr><?php endif; ?>
                <tr><th>Items</th><td><?= (int)$info['items'] ?></td></tr>
                <tr><th>Photos</th><td><?= (int)$info['photos'] ?></td></tr>
                <tr><th>Users</th><td><?= (int)$info['users'] ?> (<?= (int)$info['admins'] ?> administrator<?= $info['admins'] === 1 ? '' : 's' ?>)</td></tr>
                <tr><th>Database version</th><td><?= (int)$info['schema_version'] ?><?= $info['schema_version'] < backup_schema_version() ? ' <span class="muted small">(older, is upgraded automatically)</span>' : '' ?></td></tr>
                </tbody>
            </table>
        <?php endif; ?>
        <?php if (!$check['errors']): ?>
            <div class="alert alert-warning">Restoring <strong>replaces all current data and photos</strong> with the contents of this backup.
                A backup of the current state is made first. Everybody is logged out.</div>
            <form method="post" class="form-actions" data-confirm="Replace ALL current data and photos with this backup?">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="restore">
                <input type="hidden" name="name" value="<?= h(basename($checkPath)) ?>">
                <button class="btn btn-danger" type="submit">Restore this backup</button>
                <a class="btn btn-ghost" href="<?= ROOT ?>admin/backup">Cancel</a>
            </form>
        <?php else: ?>
            <p><a class="btn" href="<?= ROOT ?>admin/backup">Back</a></p>
        <?php endif; ?>
    </div>
<?php endif; ?>

<div class="card">
    <h2>Create a backup</h2>
    <p class="muted small">A backup contains the whole database (items, locations, users, settings, audit log) and all photos.
        It is stored on the server in <code>data/backups/</code>; download it to keep a copy somewhere else.</p>
    <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="create">
        <button class="btn btn-primary" type="submit">Create backup now</button>
    </form>
</div>

<div class="card table-wrap">
    <h2>Backups <span class="count"><?= count($backups) ?></span></h2>
    <?php if (!$backups): ?>
        <p class="muted">No backups yet.</p>
    <?php else: ?>
        <table class="table">
            <thead><tr><th>File</th><th>Date</th><th>Size</th><th>Items</th><th>Photos</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($backups as $b): $m = $b['manifest']; ?>
                <tr>
                    <td><?= h($b['name']) ?><?php if (!$m): ?> <span class="badge">not a PolStock backup</span><?php elseif (($m['reason'] ?? '') === 'before-restore'): ?> <span class="badge">before restore</span><?php endif; ?></td>
                    <td class="nowrap"><?= h(date('Y-m-d H:i', $m && !empty($m['created_at']) ? (strtotime($m['created_at']) ?: $b['time']) : $b['time'])) ?></td>
                    <td class="nowrap"><?= backup_size($b['size']) ?></td>
                    <td><?= $m ? (int)($m['items'] ?? 0) : '' ?></td>
                    <td><?= $m ? (int)($m['photos'] ?? 0) : '' ?></td>
                    <td class="row-actions">
                        <a class="btn btn-sm" href="<?= h(url('admin/backup', ['download' => $b['name']])) ?>">Download</a>
                        <?php if ($m): ?><a class="btn btn-sm" href="<?= h(url('admin/backup', ['check' => $b['name']])) ?>">Restore…</a><?php endif; ?>
                        <form method="post" class="inline" data-confirm="Delete backup “<?= h($b['name']) ?>”?">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="name" value="<?= h($b['name']) ?>">
                            <button class="btn btn-sm btn-danger" type="submit">Delete</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<div class="card">
    <h2>Restore from a file</h2>
    <form method="post" enctype="multipart/form-data" class="form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="upload">
        <label class="file-drop">
            <input type="file" name="file" accept=".zip,application/zip" required>
            <span>PolStock backup .zip <span class="muted small">(max. <?= h(ini_get('upload_max_filesize')) ?>)</span></span>
        </label>
        <p class="muted small hint-under">Larger backups: copy the file into the folder <code>data/backups/</code> on the server; it then appears in the list above.
            The backup is checked before anything is restored.</p>
        <div class="form-actions"><button class="btn" type="submit">Upload and check</button></div>
    </form>
</div>

<div class="card" id="thumbs">
    <h2>Thumbnails</h2>
    <?php $thumbCount = count(glob(image_dir() . '/thumbs/*.jpg') ?: []); $photoCount = count(array_filter(glob(image_dir() . '/*') ?: [], 'is_file')); ?>
    <p class="muted small">Small copies of the photos (<?= THUMB_MAX_SIDE ?> px) used in lists and PDF exports; <?= $thumbCount ?> for <?= $photoCount ?> photo(s).
        Missing ones are made automatically when needed; re-generating makes all of them now (after a restore, or if thumbnails look wrong).
        This can take a minute with many photos.</p>
    <?php if (!function_exists('imagecreatetruecolor')): ?>
        <div class="alert alert-warning">The PHP extension GD is not enabled, so no thumbnails can be made.</div>
    <?php else: ?>
        <form method="post" id="thumbs-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="thumbs">
            <button class="btn" type="submit">Re-generate all thumbnails</button>
        </form>
        <div id="thumbs-progress" hidden>
            <progress max="1" value="0" class="progress-bar"></progress>
            <p class="muted small" aria-live="polite"></p>
        </div>
        <script>
            // Re-generate in steps of ~2 seconds with a progress bar (without JavaScript the form does it in one request)
            (function () {
                const form = document.getElementById('thumbs-form'), box = document.getElementById('thumbs-progress');
                const bar = box.querySelector('progress'), status = box.querySelector('p');
                form.addEventListener('submit', async e => {
                    e.preventDefault();
                    form.querySelector('button').disabled = true;
                    box.hidden = false;
                    let offset = 0, made = 0, failed = 0, total = 0;
                    try {
                        do {
                            const data = new FormData();
                            data.append('_csrf', form.elements._csrf.value);
                            data.append('action', 'thumbs_batch');
                            data.append('offset', offset);
                            const res = await fetch(<?= json_encode(url('admin/backup'), JSON_HEX_TAG) ?>, { method: 'POST', body: data, credentials: 'same-origin' });
                            const r = await res.json().catch(() => ({ error: 'The server answered with an error (' + res.status + ').' }));
                            if (r.error) throw new Error(r.error);
                            ({ total } = r);
                            offset = r.next;
                            made += r.made;
                            failed += r.failed;
                            bar.max = Math.max(total, 1);
                            bar.value = offset;
                            status.textContent = offset + ' of ' + total + ' photo(s)' + (failed ? ', ' + failed + ' could not be read' : '') + '…';
                        } while (offset < total);
                        status.textContent = 'Done: ' + made + ' thumbnail(s) made' + (failed ? ', ' + failed + ' photo(s) could not be read (shown without a thumbnail)' : '') + '.';
                    } catch (err) {
                        status.textContent = 'Stopped: ' + err.message + ' Missing thumbnails are still made when needed.';
                    }
                    form.querySelector('button').disabled = false;
                });
            })();
        </script>
    <?php endif; ?>
</div>
<?php layout_footer();
