<?php
require __DIR__ . '/../lib/bootstrap.php';
require_admin();

$errors = [];
$form = ['id' => 0, 'name' => '', 'description' => '', 'shopping' => 1] + array_fill_keys(array_keys(CATEGORY_FEATURES), 1);

if (is_post()) {
    $action = $_POST['action'] ?? '';
    $id = (int)($_POST['id'] ?? 0);

    // Default maintenance tasks of the category (lib/maintenance.php): new items of the category get them
    if (in_array($action, ['task_add', 'task_delete', 'task_apply'], true)) {
        $cat = q('SELECT * FROM item_categories WHERE id = ?', [$id])->fetch();
        if (!$cat) {
            redirect(url('admin/categories'));
        }
        $back = url('admin/categories', ['edit' => $id]) . '#default-tasks';
        if ($action === 'task_add') {
            [$t, $taskErrors] = maint_input($_POST + ['task_due' => '']);
            if ($taskErrors) {
                foreach ($taskErrors as $e) {
                    flash($e, 'error');
                }
            } else {
                q('INSERT INTO category_tasks (category_id, name, every, unit, warn_days) VALUES (?, ?, ?, ?, ?)', [$id, $t['name'], $t['every'], $t['unit'], $t['warn_days']]);
                audit('update', 'item_category', $id, $cat['name'], ['Default task' => ['', $t['name'] . ' (' . maint_interval_text($t) . ')']]);
                flash('Default task “' . $t['name'] . '” added. New items of this category get it automatically.');
            }
        } elseif ($action === 'task_delete') {
            $t = q('SELECT * FROM category_tasks WHERE id = ? AND category_id = ?', [(int)($_POST['task_id'] ?? 0), $id])->fetch();
            if ($t) {
                q('DELETE FROM category_tasks WHERE id = ?', [(int)$t['id']]);
                audit('update', 'item_category', $id, $cat['name'], ['Default task' => [$t['name'] . ' (' . maint_interval_text($t) . ')', '']]);
                flash('Default task “' . $t['name'] . '” removed (items keep the tasks they already have).');
            }
        } else {
            // add the default tasks to the category's existing items that don't have them yet
            $items = 0;
            foreach (q('SELECT id FROM items WHERE category_id = ?', [$id])->fetchAll(PDO::FETCH_COLUMN) as $itemId) {
                if (category_tasks_apply((int)$itemId, $id)) {
                    $items++;
                }
            }
            flash($items ? "Default tasks added to $items existing item(s)." : 'All items of this category already have the default tasks.');
        }
        redirect($back);
    }

    // Preset for books (lib/ean.php book_category_ensure()): the category "Book" with its custom fields
    if ($action === 'book_preset') {
        require_once __DIR__ . '/../lib/ean.php';
        [$catId, $added] = book_category_ensure();
        flash($added ? t('Category “Book” is ready with the fields {list}. Scan a book’s barcode to add it.', ['list' => implode(', ', $added)])
            : t('Category “Book” already has all the book fields.'));
        redirect(url('admin/fields', [], ['category' => $catId]));
    }

    if ($action === 'delete') {
        $name = q('SELECT name FROM item_categories WHERE id = ?', [$id])->fetchColumn();
        if ($name !== false) {
            audit_record_delete('item_category', $id, $name);
            q('DELETE FROM item_categories WHERE id = ?', [$id]);
            flash("Item category “{$name}” deleted.");
        }
        redirect(url('admin/categories'));
    }

    if ($action === 'save') {
        $form = ['id' => $id, 'name' => post_str('name'), 'description' => post_str('description'), 'shopping' => isset($_POST['shopping']) ? 1 : 0];
        foreach (array_keys(CATEGORY_FEATURES) as $k) {
            $form[$k] = isset($_POST[$k]) ? 1 : 0;
        }
        if ($form['name'] === '') {
            $errors[] = 'Name is required.';
        }
        if (!$errors) {
            try {
                $feat = array_keys(CATEGORY_FEATURES); // column names from the constant, not from the request
                $data = [$form['name'], $form['description'] !== '' ? $form['description'] : null, $form['shopping'], ...array_map(fn($k) => $form[$k], $feat)];
                $auditBefore = $id ? audit_snapshot('item_category', $id) : [];
                if ($id) {
                    q('UPDATE item_categories SET name = ?, description = ?, shopping = ?, ' . implode(', ', array_map(fn($k) => "$k = ?", $feat)) . ' WHERE id = ?', [...$data, $id]);
                } else {
                    q('INSERT INTO item_categories (name, description, shopping, ' . implode(', ', $feat) . ') VALUES (?, ?, ?' . str_repeat(', ?', count($feat)) . ')', $data);
                }
                audit_record('item_category', $id ?: (int)db()->lastInsertId(), $form['name'], $auditBefore);
                flash("Item category “{$form['name']}” saved.");
                redirect(url('admin/categories'));
            } catch (PDOException $e) {
                if ($e->getCode() !== '23000') {
                    throw $e;
                }
                $errors[] = 'An item category with this name already exists.';
            }
        }
    }
} elseif ($editId = (int)($_GET['edit'] ?? 0)) {
    $form = q('SELECT * FROM item_categories WHERE id = ?', [$editId])->fetch() ?: $form;
}

$categories = q('SELECT t.*,
                   (SELECT COUNT(*) FROM items i WHERE i.category_id = t.id) AS item_count,
                   (SELECT COUNT(*) FROM custom_fields f WHERE f.item_category_id = t.id) AS field_count
            FROM item_categories t ORDER BY t.name COLLATE NOCASE')->fetchAll();

layout_header('Item categories', 'admin-categories');
?>
<div class="page-head">
    <h1>Item categories</h1>
    <?php if (!array_filter($categories, fn($c) => mb_strtolower($c['name']) === 'book')): ?>
        <div class="actions">
            <form method="post" class="inline" title="<?= h(t('Creates the category “Book” with the fields ISBN, Author, Publisher, Year, Pages, Language, Series, Volume, Format, Read status, Rating and Summary')) ?>">
                <?= csrf_field() ?><input type="hidden" name="action" value="book_preset">
                <button class="btn" type="submit">📚 + Book category</button>
            </form>
        </div>
    <?php endif; ?>
</div>

<div class="grid-side">
    <div class="card table-wrap">
        <?php if (!$categories): ?>
            <p class="muted">No item categories yet. Categories let you group items and attach category-specific custom fields (e.g. “Electronics” with a “Serial number” field).</p>
        <?php else: ?>
            <table class="table">
                <thead><tr><th>Name</th><th>Items</th><th>Fields</th><th>Shopping list</th><th>Features</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($categories as $t): ?>
                    <tr>
                        <td><strong><?= h($t['name']) ?></strong>
                            <?php if ($t['description']): ?><div class="muted small"><?= h($t['description']) ?></div><?php endif; ?></td>
                        <td><a href="<?= h(url('items', [], ['category' => (int)$t['id']])) ?>"><?= (int)$t['item_count'] ?></a></td>
                        <td><a href="<?= h(url('admin/fields', [], ['category' => (int)$t['id']])) ?>"><?= (int)$t['field_count'] ?></a></td>
                        <td><?= $t['shopping'] ? '<span title="Items of this category can be put on the shopping list">✓</span>' : '<span class="muted">—</span>' ?></td>
                        <td class="small"><?php $off = array_filter(CATEGORY_FEATURES, fn($k) => isset($t[$k]) && !$t[$k], ARRAY_FILTER_USE_KEY); ?>
                            <?= $off ? '<span class="muted">' . h(t('Off')) . ':</span> ' . implode(', ', array_map(fn($f) => h(t($f[0])), $off)) : '<span class="muted">' . h(t('All')) . '</span>' ?></td>
                        <td class="row-actions">
                            <a class="btn btn-sm" href="<?= h(url('admin/categories', ['edit' => (int)$t['id']])) ?>">Edit</a>
                            <form method="post" class="inline"
                                  data-confirm="Delete category “<?= h($t['name']) ?>”? Its <?= (int)$t['field_count'] ?> custom field(s) and their values will be deleted; <?= (int)$t['item_count'] ?> item(s) will lose their category.">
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

    <div class="card">
        <h2><?= $form['id'] ? 'Edit item category' : 'New item category' ?></h2>
        <?php foreach ($errors as $e): ?><div class="alert alert-error"><?= h($e) ?></div><?php endforeach; ?>
        <form method="post" class="form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" value="<?= (int)$form['id'] ?>">
            <label>Name * <input type="text" name="name" value="<?= h($form['name']) ?>" required></label>
            <label>Description <textarea name="description" rows="3"><?= h($form['description']) ?></textarea></label>
            <label class="check"><input type="checkbox" name="shopping" value="1"<?= $form['shopping'] ? ' checked' : '' ?>> Items can be put on the shopping list</label>
            <p class="muted small hint-under">Shows “Add to shopping list” on the items of this category. Free entries on the list are always possible.
                <?php if (!shopping_enabled()): ?><br><strong>The shopping list is switched off</strong> (<a href="<?= ROOT ?>admin/#features">Admin → Features</a>).<?php endif; ?></p>
            <fieldset class="cat-features">
                <legend>On the item page</legend>
                <?php foreach (CATEGORY_FEATURES as $k => [$label, $hint]): ?>
                    <label class="check" title="<?= h($hint) ?>"><input type="checkbox" name="<?= $k ?>" value="1"<?= !isset($form[$k]) || $form[$k] ? ' checked' : '' ?>> <?= h($label) ?></label>
                <?php endforeach; ?>
                <p class="muted small hint-under">Unticked features are hidden on the items of this category. What an item already has (sub-items, tasks, a loan) stays visible.</p>
            </fieldset>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit">Save</button>
                <?php if ($form['id']): ?><a class="btn btn-ghost" href="<?= ROOT ?>admin/categories">Cancel</a><?php endif; ?>
            </div>
        </form>

        <?php if ($form['id']): $defTasks = category_tasks((int)$form['id']); ?>
            <h2 class="mt" id="default-tasks">Default maintenance tasks</h2>
            <p class="muted small">New items of this category — and items moved into it — get these tasks, first due one interval later.
                Default <em>values</em> of the category's fields are set in <a href="<?= h(url('admin/fields', [], ['category' => (int)$form['id']])) ?>">Custom fields</a>.</p>
            <?php if ($defTasks): ?>
                <ul class="def-tasks">
                    <?php foreach ($defTasks as $t): ?>
                        <li><strong><?= h($t['name']) ?></strong> <span class="muted small"><?= h(maint_interval_text($t)) ?> · warn <?= (int)$t['warn_days'] ?> days before</span>
                            <form method="post" class="inline">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="task_delete"><input type="hidden" name="id" value="<?= (int)$form['id'] ?>">
                                <input type="hidden" name="task_id" value="<?= (int)$t['id'] ?>">
                                <button class="btn btn-sm btn-ghost" type="submit" title="Remove">✕</button>
                            </form></li>
                    <?php endforeach; ?>
                </ul>
                <form method="post" data-confirm="Add the default tasks to the existing items of “<?= h($form['name']) ?>” that don't have them yet?">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="task_apply"><input type="hidden" name="id" value="<?= (int)$form['id'] ?>">
                    <button class="btn btn-sm" type="submit">Add them to the existing items</button>
                </form>
            <?php endif; ?>
            <form method="post" class="form mt-sm">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="task_add"><input type="hidden" name="id" value="<?= (int)$form['id'] ?>">
                <label>Task <input type="text" name="task_name" maxlength="120" required placeholder="e.g. Test the alarm"></label>
                <div class="maint-row">
                    <label>Every <input type="number" name="task_every" min="1" max="1000" value="12" class="input-num" required></label>
                    <label>&nbsp;<select name="task_unit"><?php foreach (MAINT_UNITS as $k => $l): ?><option value="<?= $k ?>"<?= $k === 'month' ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></label>
                    <label>Warn <input type="number" name="task_warn" min="0" max="365" value="7" class="input-num"> days before</label>
                </div>
                <div class="form-actions"><button class="btn btn-sm" type="submit">Add default task</button></div>
            </form>
        <?php endif; ?>
    </div>
</div>
<?php layout_footer();
