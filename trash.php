<?php
require __DIR__ . '/lib/bootstrap.php';

// Recycle bin (lib/trash.php): deleted items, restorable for TRASH_DAYS days. Editors see the items of the collections
// they can edit; administrators see all and can empty the bin.

if (!can_edit_anything()) {
    forbidden('You have read-only access.');
}

if (is_post()) {
    $action = $_POST['action'] ?? '';
    if ($action === 'empty' && is_admin()) {
        $n = trash_purge(q('SELECT * FROM trash_items')->fetchAll());
        audit('delete', 'trash', null, 'Recycle bin', ['Recycle bin' => ["$n item(s)", 'emptied']]);
        flash("The recycle bin is empty: $n item(s) deleted for good.");
        redirect(url('trash'));
    }
    $row = trash_get((int)($_POST['id'] ?? 0));
    if (!$row) {
        flash('This item is no longer in the recycle bin.', 'error');
        redirect(url('trash'));
    }
    if ($action === 'restore') {
        [$newId, $notes] = trash_restore($row);
        if ($newId === null) {
            flash(implode(' ', $notes), 'error');
            redirect(url('trash'));
        }
        flash('“' . $row['name'] . '” restored.');
        foreach ($notes as $n) {
            flash($n, 'warning');
        }
        redirect(url('item', ['id' => $newId]));
    }
    if ($action === 'purge') {
        trash_purge([$row]);
        audit('delete', 'trash', (int)$row['item_id'], $row['name'], ['Recycle bin' => ['', 'deleted for good']], $row['collection_id'] !== null ? (int)$row['collection_id'] : null);
        flash('“' . $row['name'] . '” deleted for good.');
        redirect(url('trash'));
    }
}

$rows = trash_list();
$collections = array_column(collections_all(), 'name', 'id');
$locations = locations_all();

layout_header('Recycle bin', 'trash');
?>
<div class="page-head">
    <div>
        <h1>Recycle bin <span class="count"><?= count($rows) ?></span></h1>
        <p class="muted small">Deleted items are kept here for <?= TRASH_DAYS ?> days, with their photos, custom fields, tags,
            maintenance tasks and loans. Restoring puts an item back as it was.</p>
    </div>
    <?php if (is_admin() && $rows): ?>
        <div class="actions">
            <form method="post" data-confirm="Delete all <?= count($rows) ?> item(s) in the recycle bin for good? This cannot be undone.">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="empty">
                <button class="btn btn-danger" type="submit">Empty the recycle bin</button>
            </form>
        </div>
    <?php endif; ?>
</div>

<?php if (!$rows): ?>
    <div class="card empty"><p>The recycle bin is empty.</p></div>
<?php else: ?>
    <div class="card table-wrap">
        <table class="table">
            <thead><tr><th>Item</th><th>Location</th><th>Collection</th><th>Deleted</th><th>Kept</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($rows as $r): $snap = json_decode((string)$r['data'], true) ?: []; $photos = count($snap['images'] ?? []); ?>
                <tr>
                    <td><strong><?= h($r['name']) ?></strong> <span class="muted small"><?= h((string)$r['code']) ?></span>
                        <?php if ($photos): ?><div class="muted small"><?= $photos ?> photo(s)</div><?php endif; ?></td>
                    <td class="small"><?= $r['location_id'] !== null && isset($locations[(int)$r['location_id']]) ? h(location_path_text((int)$r['location_id'])) : '<span class="muted">—</span>' ?></td>
                    <td class="small"><?= h($collections[(int)$r['collection_id']] ?? '—') ?></td>
                    <td class="small nowrap"><?= h(substr((string)$r['deleted_at'], 0, 16)) ?><?php if ($r['deleted_by_name']): ?><div class="muted"><?= h($r['deleted_by_name']) ?></div><?php endif; ?></td>
                    <td class="small nowrap"><?= ($d = trash_days_left($r)) === 0 ? 'until tonight' : "$d more day(s)" ?></td>
                    <td class="nowrap">
                        <form method="post" class="inline">
                            <?= csrf_field() ?>
                            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                            <button class="btn btn-sm btn-primary" type="submit" name="action" value="restore">Restore</button>
                        </form>
                        <form method="post" class="inline" data-confirm="Delete “<?= h($r['name']) ?>” for good? This cannot be undone.">
                            <?= csrf_field() ?>
                            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                            <button class="btn btn-sm btn-ghost" type="submit" name="action" value="purge" title="Delete for good">✕</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
<?php layout_footer();
