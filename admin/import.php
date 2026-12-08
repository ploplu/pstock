<?php
require __DIR__ . '/../lib/bootstrap.php';
require_admin();
require_once __DIR__ . '/../lib/import.php';

// CSV import of locations and items (lib/import.php): upload → preview (a dry run) → import.

$dir = data_dir() . '/import';
$pending = $_SESSION['import'] ?? null; // ['file', 'name', 'kind', 'opt']
if ($pending && !is_file((string)$pending['file'])) {
    $pending = null;
    unset($_SESSION['import']);
}

// Templates: the column names to start from
if (in_array($_GET['template'] ?? '', ['locations', 'items'], true)) {
    $kind = $_GET['template'];
    $head = $kind === 'locations' ? ['Path', 'Type', 'Description']
        : array_merge(['ID', 'Name', 'Brand', 'Model', 'Category', 'Type', 'Location', 'Part of', 'Collection', 'Quantity', 'Unit', 'Tags',
                       'Purchase date', 'Purchased from', 'Purchase price', 'Best before', 'Status', 'Comment'],
                      // custom fields by name, except those named like a standard column (the standard column wins in the import)
                      array_values(array_unique(array_filter(array_column(custom_fields_all(), 'name'), fn($n) => str_starts_with((string)import_item_column($n), 'f')))));
    $example = $kind === 'locations' ? ['House › Cellar › Workshop', 'Room', 'Tools and the 3D printer'] : [];
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="polstock-' . $kind . '-template.csv"');
    $out = fopen('php://output', 'wb');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $head, ';', '"', '');
    if ($example) {
        fputcsv($out, $example, ';', '"', '');
    }
    fclose($out);
    exit;
}

$result = null;
$error = null;
if (is_post()) {
    $action = $_POST['action'] ?? '';
    if ($action === 'cancel') {
        if ($pending) {
            @unlink($pending['file']);
        }
        unset($_SESSION['import']);
        redirect(url('admin/import'));
    }
    if ($action === 'preview') {
        $kind = ($_POST['kind'] ?? '') === 'locations' ? 'locations' : 'items';
        $up = $_FILES['file'] ?? null;
        $collection = (int)($_POST['collection_id'] ?? 0) ?: null;
        if (!$up || ($up['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($up['tmp_name'])) {
            $error = t('Choose a CSV file.');
        } elseif ($up['size'] > 10 * 1024 * 1024) {
            $error = t('The file is too large (at most 10 MB).');
        } elseif ($kind === 'items' && $collection !== null && !isset(array_column(collections_all(), null, 'id')[$collection])) {
            $error = t('Invalid collection');
        } else {
            if (!is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
            if ($pending) {
                @unlink($pending['file']);
            }
            $file = $dir . '/' . bin2hex(random_bytes(12)) . '.csv';
            move_uploaded_file($up['tmp_name'], $file);
            $pending = $_SESSION['import'] = ['file' => $file, 'name' => mb_substr(basename((string)$up['name']), 0, 120), 'kind' => $kind, 'opt' => [
                'collection_id' => $collection, 'update' => isset($_POST['update']), 'create_locations' => isset($_POST['create_locations'])]];
        }
    }
    if ($pending && in_array($action, ['preview', 'import'], true)) {
        try {
            $result = import_run($pending['kind'], $pending['file'], $pending['opt'], $action === 'import');
        } catch (RuntimeException $e) {
            $error = $e->getMessage();
        }
        if ($result && $result['committed']) {
            @unlink($pending['file']);
            unset($_SESSION['import']);
            audit('import', 'setting', null, 'CSV import', ['File' => ['', $pending['name']], 'Result' => ['', $result['created'] . ' created, ' . $result['updated'] . ' updated']]);
            flash(t('Import done: {n} created, {k} updated.', ['n' => $result['created'], 'k' => $result['updated']])
                . (!empty($result['locations']) ? ' ' . t('{n} location(s) created on the way.', ['n' => $result['locations']]) : ''));
            redirect($pending['kind'] === 'locations' ? url('locations', [], ['all' => '1']) : url('items', [], ['sort' => 'insert_date', 'dir' => 'desc']));
        }
    }
}

layout_header('Import', 'admin-import');
?>
<div class="page-head">
    <div>
        <h1>Import</h1>
        <p class="muted">Add or update locations and items from a CSV file (Excel: <em>Save as → CSV UTF-8</em>).</p>
        <p class="muted small">Photos for many items at once: <a href="<?= h(url('admin/photo_import')) ?>">Photo import</a> (zip file).</p>
        <p class="muted small">IP and MAC addresses of hosts: <a href="<?= h(url('admin/network_import')) ?>">Network import</a>.</p>
    </div>
</div>

<?php if ($error): ?><div class="alert alert-error"><?= h($error) ?></div><?php endif; ?>

<?php if ($result): $ok = !$result['errors']; ?>
    <div class="card">
        <h2>Preview of “<?= h($pending['name']) ?>”</h2>
        <p><?= (int)$result['rows'] ?> row(s): <strong><?= (int)$result['created'] ?></strong> new, <strong><?= (int)$result['updated'] ?></strong> changed<?= !empty($result['skipped']) ? ', ' . (int)$result['skipped'] . ' unchanged or skipped' : '' ?><?= !empty($result['locations']) ? ', ' . (int)$result['locations'] . ' location(s) to create' : '' ?>.</p>
        <p class="muted small"><span>Columns used</span>: <?= h(implode(', ', $result['columns'])) ?><?php if (!empty($result['ignored'])): ?><br><span>Ignored columns</span>: <?= h(implode(', ', $result['ignored'])) ?><?php endif; ?></p>
        <?php foreach ($result['warnings'] ?? [] as $msg => $n): ?><div class="alert alert-warning small"><?= h($msg) ?> (<?= (int)$n ?>×)</div><?php endforeach; ?>
        <?php if (!$ok): ?>
            <div class="alert alert-error"><?= count($result['errors']) ?> row(s) have problems. Nothing is imported until they are fixed: correct the file and upload it again.</div>
            <table class="table">
                <thead><tr><th>Row</th><th>Problem</th></tr></thead>
                <tbody>
                <?php foreach (array_slice($result['errors'], 0, 100, true) as $line => $msg): ?>
                    <tr><td class="nowrap"><?= (int)$line ?></td><td><?= h($msg) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
        <div class="form-actions">
            <?php if ($ok && ($result['created'] || $result['updated'])): ?>
                <form method="post" class="inline">
                    <?= csrf_field() ?><input type="hidden" name="action" value="import">
                    <button class="btn btn-primary" type="submit">Import now</button>
                </form>
            <?php elseif ($ok): ?><span class="muted">Nothing to import.</span><?php endif; ?>
            <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="cancel"><button class="btn btn-ghost" type="submit">Cancel</button></form>
        </div>
    </div>
<?php endif; ?>

<div class="card">
    <h2>Upload a CSV file</h2>
    <form method="post" enctype="multipart/form-data" class="form import-form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="preview">
        <fieldset>
            <legend>What</legend>
            <label class="check"><input type="radio" name="kind" value="items" checked> Items</label>
            <label class="check"><input type="radio" name="kind" value="locations"<?= ($pending['kind'] ?? '') === 'locations' ? ' checked' : '' ?>> Locations</label>
        </fieldset>
        <label>File <input type="file" name="file" accept=".csv,text/csv,text/plain" required></label>
        <div data-kind="items">
            <label>New items go into
                <select name="collection_id">
                    <option value="">— no collection —</option>
                    <?php foreach (collections_all() as $c): ?>
                        <option value="<?= (int)$c['id'] ?>"<?= (int)($pending['opt']['collection_id'] ?? active_collection_id() ?? 0) === (int)$c['id'] ? ' selected' : '' ?>><?= h($c['name']) ?></option>
                    <?php endforeach; ?>
                </select></label>
            <p class="muted small hint-under">Unless the file has a “Collection” column.</p>
            <label class="check"><input type="checkbox" name="update" value="1" checked> Update items whose ID is already used</label>
            <p class="muted small hint-under">Only the columns in the file are changed; empty cells keep the item's value. Unticked, these rows are skipped.</p>
            <label class="check"><input type="checkbox" name="create_locations" value="1" checked> Create locations that don't exist yet</label>
        </div>
        <div class="form-actions"><button class="btn btn-primary" type="submit">Upload and check</button></div>
        <p class="muted small">Nothing is changed yet: you see what would be imported first.</p>
    </form>
</div>

<div class="grid-2">
    <div class="card">
        <h2>Items</h2>
        <p class="muted small">The same columns as the CSV export (Items → Export → CSV), so an export can be edited and imported again.
            The first row holds the column names, in English, German or French; custom fields by their name. Columns that are not
            known are ignored, like <em>Photos</em>.</p>
        <ul class="small">
            <li><strong>Name</strong> is required for new items, and a <strong>Location</strong> as a path: <code>House › Cellar › Workshop</code>.</li>
            <li><strong>ID</strong>: an existing ID updates that item, an empty one makes a new ID.</li>
            <li><strong>Category</strong> and <strong>Collection</strong> by name; they must exist. <strong>Part of</strong>: the ID (or unique name) of the parent item.</li>
            <li>Dates as <code>YYYY-MM-DD</code>; <strong>Tags</strong> separated by commas (added to the existing ones); <strong>Status</strong> 1 / 0.</li>
        </ul>
        <a class="btn btn-sm" href="<?= h(url('admin/import', [], ['template' => 'items'])) ?>">Download the items template</a>
    </div>
    <div class="card">
        <h2>Locations</h2>
        <p class="muted small">One location per row. Missing levels of a path are created; existing ones are used.</p>
        <ul class="small">
            <li><strong>Path</strong>: <code>House › Cellar › Workshop</code> (or with <code>&gt;</code> or <code>/</code> between the levels).</li>
            <li><strong>Type</strong> (optional): a location type, e.g. Room or Shelf. Without it, new levels get the type that usually follows their parent's.</li>
            <li><strong>Description</strong> (optional).</li>
        </ul>
        <a class="btn btn-sm" href="<?= h(url('admin/import', [], ['template' => 'locations'])) ?>">Download the locations template</a>
    </div>
</div>
<script>
// item options only for items
(function () {
    const box = document.querySelector('[data-kind="items"]');
    const sync = () => { box.hidden = document.querySelector('input[name="kind"]:checked').value !== 'items'; };
    document.querySelectorAll('input[name="kind"]').forEach(r => r.addEventListener('change', sync));
    sync();
})();
</script>
<?php layout_footer();
