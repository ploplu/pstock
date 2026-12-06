<?php
require __DIR__ . '/../lib/bootstrap.php';
require_admin();

// Predefined item types: suggestions for the free-text type field. Renaming a type also renames it on the items;
// deleting it only removes the suggestion (items keep their text).

/** Give every item whose type matches one of $names (case-insensitive) exactly the type $name; returns the count. */
function item_types_apply(array $names, string $name): int
{
    $where = implode(' OR ', array_fill(0, count($names), 'type = ? COLLATE NOCASE'));
    $ids = q("SELECT id FROM items WHERE ($where) AND type IS NOT ?", [...$names, $name])->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $itemId) {
        $before = item_snapshot((int)$itemId);
        q("UPDATE items SET type = ?, updated_at = datetime('now', 'localtime') WHERE id = ?", [$name, $itemId]);
        audit_item_update((int)$itemId, $before);
    }
    return count($ids);
}

$errors = [];
$form = ['id' => 0, 'name' => ''];

if (is_post()) {
    $action = $_POST['action'] ?? '';
    $id = (int)($_POST['id'] ?? 0);

    if ($action === 'delete') {
        $name = q('SELECT name FROM item_types WHERE id = ?', [$id])->fetchColumn();
        if ($name !== false) {
            audit_record_delete('item_type', $id, $name);
            q('DELETE FROM item_types WHERE id = ?', [$id]);
            flash("Item type “{$name}” deleted. Items keep it as free text.");
        }
        redirect(url('admin/types'));
    }

    if ($action === 'save' || $action === 'add') {
        $form = ['id' => $action === 'save' ? $id : 0, 'name' => post_str('name')];
        $old = $form['id'] ? q('SELECT name FROM item_types WHERE id = ?', [$form['id']])->fetchColumn() : false;
        if ($form['name'] === '') {
            $errors[] = 'Name is required.';
        } elseif (q('SELECT 1 FROM item_types WHERE name = ? COLLATE NOCASE AND id != ?', [$form['name'], $form['id']])->fetchColumn()) {
            $errors[] = 'An item type with this name already exists.';
        }
        if (!$errors) {
            $pdo = db();
            $pdo->beginTransaction();
            $auditBefore = $form['id'] ? audit_snapshot('item_type', $form['id']) : [];
            if ($form['id']) {
                q('UPDATE item_types SET name = ? WHERE id = ?', [$form['name'], $form['id']]);
            } else {
                q('INSERT INTO item_types (name) VALUES (?)', [$form['name']]);
            }
            audit_record('item_type', $form['id'] ?: (int)$pdo->lastInsertId(), $form['name'], $auditBefore);
            // items with the old name (renamed) or the same name in another spelling get exactly this type
            $changed = item_types_apply($old !== false ? [$old, $form['name']] : [$form['name']], $form['name']);
            $pdo->commit();
            flash("Item type “{$form['name']}” saved." . ($changed ? " $changed item(s) updated." : ''));
            redirect(url('admin/types'));
        }
    }
} elseif ($editId = (int)($_GET['edit'] ?? 0)) {
    $form = q('SELECT * FROM item_types WHERE id = ?', [$editId])->fetch() ?: $form;
}

$types = q('SELECT t.*, (SELECT COUNT(*) FROM items i WHERE i.type = t.name COLLATE NOCASE) AS item_count
            FROM item_types t ORDER BY t.name COLLATE NOCASE')->fetchAll();
// free-text types on items that are not in the list
$other = q("SELECT MIN(i.type) AS name, COUNT(*) AS item_count FROM items i
            WHERE TRIM(COALESCE(i.type, '')) <> '' AND NOT EXISTS (SELECT 1 FROM item_types t WHERE t.name = i.type COLLATE NOCASE)
            GROUP BY i.type COLLATE NOCASE ORDER BY i.type COLLATE NOCASE")->fetchAll();

layout_header('Item types', 'admin-types');
?>
<div class="page-head"><h1>Item types</h1></div>

<div class="grid-side">
    <div>
        <div class="card table-wrap">
            <h2>Predefined types</h2>
            <?php if (!$types): ?>
                <p class="muted">No predefined types yet. The type of an item is free text; predefined types are offered as suggestions when typing it (e.g. “Laptop”, “Drill”).</p>
            <?php else: ?>
                <table class="table">
                    <thead><tr><th>Name</th><th>Items</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($types as $t): ?>
                        <tr>
                            <td><strong><?= h($t['name']) ?></strong></td>
                            <td><a href="<?= h(item_type_url($t['name'])) ?>"><?= (int)$t['item_count'] ?></a></td>
                            <td class="row-actions">
                                <a class="btn btn-sm" href="<?= h(url('admin/types', ['edit' => (int)$t['id']])) ?>">Edit</a>
                                <form method="post" class="inline"
                                      data-confirm="Delete type “<?= h($t['name']) ?>” from the list? <?= (int)$t['item_count'] ?> item(s) keep it as free text.">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                                    <button class="btn btn-sm btn-danger" type="submit">Delete</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

        <?php if ($other): ?>
            <div class="card table-wrap">
                <h2>Other types in use</h2>
                <p class="muted small">Types written freely on items. Add one to the list to suggest it everywhere.</p>
                <table class="table">
                    <thead><tr><th>Name</th><th>Items</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($other as $o): ?>
                        <tr>
                            <td><?= h($o['name']) ?></td>
                            <td><a href="<?= h(item_type_url($o['name'])) ?>"><?= (int)$o['item_count'] ?></a></td>
                            <td class="row-actions">
                                <form method="post" class="inline">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="add">
                                    <input type="hidden" name="name" value="<?= h($o['name']) ?>">
                                    <button class="btn btn-sm" type="submit">Add to list</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <div class="card">
        <h2><?= $form['id'] ? 'Edit item type' : 'New item type' ?></h2>
        <?php foreach ($errors as $e): ?><div class="alert alert-error"><?= h($e) ?></div><?php endforeach; ?>
        <form method="post" class="form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" value="<?= (int)$form['id'] ?>">
            <label>Name * <input type="text" name="name" value="<?= h($form['name']) ?>" required></label>
            <?php if ($form['id']): ?><p class="muted small hint-under">Renaming also changes the type of the items that use it.</p><?php endif; ?>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit">Save</button>
                <?php if ($form['id']): ?><a class="btn btn-ghost" href="<?= ROOT ?>admin/types">Cancel</a><?php endif; ?>
            </div>
        </form>
    </div>
</div>
<?php layout_footer();
