<?php
require __DIR__ . '/../lib/bootstrap.php';
require_admin();

$errors = [];
$form = ['id' => 0, 'name' => '', 'description' => '', 'kind' => 'items', 'default_category_id' => null];
$categories = item_categories_all();
$categoryNames = array_column($categories, 'name', 'id');

if (is_post()) {
    $action = $_POST['action'] ?? '';
    $id = (int)($_POST['id'] ?? 0);

    if ($action === 'delete') {
        $name = q('SELECT name FROM collections WHERE id = ?', [$id])->fetchColumn();
        if ($name !== false) {
            audit_record_delete('collection', $id, $name);
            q('DELETE FROM collections WHERE id = ?', [$id]);
            flash("Collection “{$name}” deleted.");
        }
        redirect(url('admin/collections'));
    }

    if ($action === 'assign_orphans') {
        $target = q('SELECT name FROM collections WHERE id = ?', [$id])->fetchColumn();
        if ($target !== false) {
            $n = q('UPDATE items SET collection_id = ? WHERE collection_id IS NULL', [$id])->rowCount();
            audit('move', 'collection', $id, $target, ['Items without a collection moved here' => ['', (string)$n]]);
            flash("$n item(s) moved into “{$target}”.");
        }
        redirect(url('admin/collections'));
    }

    if ($action === 'save') {
        $form = ['id' => $id, 'name' => post_str('name'), 'description' => post_str('description'), 'kind' => post_str('kind'),
                 'default_category_id' => (int)post_str('default_category_id') ?: null];
        if (!isset(COLLECTION_KINDS[$form['kind']])) {
            $errors[] = 'Invalid kind.';
        }
        if ($form['default_category_id'] !== null && !isset($categoryNames[$form['default_category_id']])) {
            $errors[] = 'Invalid default category.';
        }
        if ($form['name'] === '') {
            $errors[] = 'Name is required.';
        }
        if (!$errors) {
            try {
                // a Books collection without a default category gets the category "Book" with its fields (created when missing)
                $bookNote = '';
                if ($form['kind'] === 'books' && $form['default_category_id'] === null) {
                    require_once __DIR__ . '/../lib/ean.php';
                    [$form['default_category_id'], $addedFields] = book_category_ensure();
                    $bookNote = ' ' . t('Its default category is “Book”{fields}.', ['fields' => $addedFields ? ' (' . t('new, with the fields {list}', ['list' => implode(', ', $addedFields)]) . ')' : '']);
                }
                $data = [$form['name'], $form['description'] !== '' ? $form['description'] : null, $form['kind'], $form['default_category_id']];
                $auditBefore = $id ? audit_snapshot('collection', $id) : [];
                if ($id) {
                    q('UPDATE collections SET name = ?, description = ?, kind = ?, default_category_id = ? WHERE id = ?', [...$data, $id]);
                } else {
                    q('INSERT INTO collections (name, description, kind, default_category_id) VALUES (?, ?, ?, ?)', $data);
                }
                audit_record('collection', $id ?: (int)db()->lastInsertId(), $form['name'], $auditBefore);
                flash("Collection “{$form['name']}” saved.");
                if ($bookNote !== '') {
                    flash(trim($bookNote));
                }
                redirect(url('admin/collections'));
            } catch (PDOException $e) {
                if ($e->getCode() !== '23000') {
                    throw $e;
                }
                $errors[] = 'A collection with this name already exists.';
            }
        }
    }
} elseif ($editId = (int)($_GET['edit'] ?? 0)) {
    $form = q('SELECT * FROM collections WHERE id = ?', [$editId])->fetch() ?: $form;
}

$collections = q('SELECT c.*, (SELECT COUNT(*) FROM items i WHERE i.collection_id = c.id) AS item_count
                  FROM collections c ORDER BY c.name COLLATE NOCASE')->fetchAll();

$orphans = (int)q('SELECT COUNT(*) FROM items WHERE collection_id IS NULL')->fetchColumn();

layout_header('Collections', 'admin-collections');
?>
<div class="page-head"><h1>Collections</h1></div>

<?php if ($orphans && $collections): ?>
    <div class="alert alert-warning">
        <form method="post" class="inline-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="assign_orphans">
            <span><strong><?= $orphans ?></strong> item(s) don't belong to any collection and are only visible under “All collections”. Move them to</span>
            <select name="id">
                <?php foreach ($collections as $c): ?><option value="<?= (int)$c['id'] ?>"><?= h($c['name']) ?></option><?php endforeach; ?>
            </select>
            <button class="btn btn-sm" type="submit">Move</button>
        </form>
    </div>
<?php endif; ?>

<div class="grid-side">
    <div class="card table-wrap">
        <?php if (!$collections): ?>
            <p class="muted">No collections yet. Collections are separate inventories (e.g. “Home”, “Office”, “Camping”) that share the same locations. Pick the active collection in the header: lists, labels and exports then show only its items, and new items are added to it.</p>
        <?php else: ?>
            <table class="table">
                <thead><tr><th>Name</th><th>Kind</th><th>Items</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($collections as $c): ?>
                    <tr>
                        <td><a class="strong" href="<?= h(url('items', [], ['use_collection' => (int)$c['id']])) ?>" title="Make active and show its items"><?= h($c['name']) ?></a>
                            <?php if ($c['description']): ?><div class="muted small"><?= h($c['description']) ?></div><?php endif; ?></td>
                        <td><?= h(COLLECTION_KINDS[$c['kind']] ?? $c['kind']) ?>
                            <?php if ($c['default_category_id'] && isset($categoryNames[$c['default_category_id']])): ?><div class="muted small" title="Default category of new items"><?= h($categoryNames[$c['default_category_id']]) ?></div><?php endif; ?></td>
                        <td><?= (int)$c['item_count'] ?></td>
                        <td class="row-actions">
                            <a class="btn btn-sm" href="<?= h(url('admin/collections', ['edit' => (int)$c['id']])) ?>">Edit</a>
                            <form method="post" class="inline" data-confirm="Delete collection “<?= h($c['name']) ?>”? Its items are kept but will no longer belong to any collection.">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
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
        <h2><?= $form['id'] ? 'Edit collection' : 'New collection' ?></h2>
        <?php foreach ($errors as $e): ?><div class="alert alert-error"><?= h($e) ?></div><?php endforeach; ?>
        <form method="post" class="form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" value="<?= (int)$form['id'] ?>">
            <label>Name * <input type="text" name="name" value="<?= h($form['name']) ?>" required></label>
            <label>Kind
                <select name="kind">
                    <?php foreach (COLLECTION_KINDS as $k => $label): ?>
                        <option value="<?= $k ?>"<?= $form['kind'] === $k ? ' selected' : '' ?>><?= h($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <p class="muted small hint-under">Food collections have best-before dates (with date alerts), quantities with a unit and
                “use” / “used up” buttons, and their own field layout in <a href="<?= h(url('admin/item_fields', ['kind' => 'food'])) ?>">Item fields</a>.
                The kind can be changed any time; stored values are kept.</p>
            <p class="muted small hint-under">Books collections have their own <a href="<?= h(url('admin/item_fields', ['kind' => 'books'])) ?>">field layout</a> (no brand, model or type)
                and, without a default category, get the category “Book” with ISBN, Author, Publisher, Year … (<a href="<?= ROOT ?>help/books">Books</a>).</p>
            <label>Default category
                <select name="default_category_id">
                    <option value="">— none —</option>
                    <?php foreach ($categories as $t): ?>
                        <option value="<?= (int)$t['id'] ?>"<?= (int)$form['default_category_id'] === (int)$t['id'] ? ' selected' : '' ?>><?= h($t['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <p class="muted small hint-under">Preselected for new items in this collection (they can still choose another one).</p>
            <label>Description <textarea name="description" rows="3"><?= h($form['description']) ?></textarea></label>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit">Save</button>
                <?php if ($form['id']): ?><a class="btn btn-ghost" href="<?= ROOT ?>admin/collections">Cancel</a><?php endif; ?>
            </div>
        </form>
    </div>
</div>
<?php layout_footer();
