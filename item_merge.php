<?php
require __DIR__ . '/lib/bootstrap.php';

// Merge two items that are the same thing (/item_merge/<id>?with=<other id or code>): the item of the page stays,
// with the values chosen from either; the other one's photos, journal, maintenance tasks, loans, reservations, tags,
// sub-items, favourites and packing-list places move over, then it goes to the recycle bin.

$id = (int)($_GET['id'] ?? 0);
$a = q('SELECT * FROM items WHERE id = ?', [$id])->fetch();
if (!$a) {
    not_found('This item does not exist.');
}
if (!can_edit_collection(item_collection_id($a))) {
    forbidden('You cannot edit items of this collection.');
}

// the other item: "Name [CODE]" from the suggestions, an ID, or an internal id
$ref = trim((string)($_GET['with'] ?? $_POST['with'] ?? ''));
$b = null;
if ($ref !== '') {
    $code = preg_match('/\[([A-Za-z0-9_-]{1,32})\]\s*$/', $ref, $m) ? $m[1] : $ref;
    $b = item_by_code($code) ?: (ctype_digit($ref) ? (q('SELECT * FROM items WHERE id = ?', [(int)$ref])->fetch() ?: null) : null);
    $error = null;
    if (!$b) {
        $error = t('No item “{name}” found. Choose one from the suggestions, or type its ID.', ['name' => $ref]);
    } elseif ((int)$b['id'] === $id) {
        $error = t('Choose another item than this one.');
    } elseif (!can_edit_collection(item_collection_id($b))) {
        $error = t('You cannot edit items of this collection');
    } elseif (in_array($id, item_descendant_ids((int)$b['id']), true) || in_array((int)$b['id'], item_descendant_ids($id), true)) {
        $error = t('One item is part of the other; move it out first.');
    }
    if ($error) {
        flash($error, 'error');
        redirect(url('item_merge', ['id' => $id]));
    }
}

// the values to choose from: key => [label, value of A, value of B, display A, display B]
$std = ['name' => 'Name', 'code' => 'ID', 'brand' => 'Brand', 'model' => 'Model', 'type' => 'Type', 'category_id' => 'Category',
        'collection_id' => 'Collection', 'location_id' => 'Location', 'quantity' => 'Quantity', 'unit' => 'Unit', 'buy_date' => 'Purchase date',
        'purchase_from' => 'Purchased from', 'purchase_price' => 'Purchase price', 'best_before' => 'Best before', 'insert_date' => 'Insert date',
        'owner_id' => 'In charge', 'comment' => 'Comment', 'active' => 'Status'];
$show = function (string $k, $v): string {
    if ($v === null || $v === '') {
        return '—';
    }
    return match ($k) {
        'category_id'   => (string)(array_column(item_categories_all(), 'name', 'id')[(int)$v] ?? '?'),
        'collection_id' => (string)(array_column(collections_all(), 'name', 'id')[(int)$v] ?? '?'),
        'location_id'   => location_path_text((int)$v),
        'owner_id'      => (string)(people_all()[(int)$v]['name'] ?? '?'),
        'purchase_price'=> format_money((string)$v),
        'quantity'      => fmt_quantity($v),
        'active'        => $v ? t('Active') : t('Inactive'),
        default         => (string)$v,
    };
};
$rows = [];
$fieldRows = [];
if ($b) {
    foreach ($std as $k => $label) {
        if ((string)$a[$k] !== (string)$b[$k]) {
            $rows[$k] = [$label, $a[$k], $b[$k]];
        }
    }
    $va = q('SELECT field_id, value FROM item_field_values WHERE item_id = ?', [$id])->fetchAll(PDO::FETCH_KEY_PAIR);
    $vb = q('SELECT field_id, value FROM item_field_values WHERE item_id = ?', [(int)$b['id']])->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach (custom_fields_all() as $f) {
        $x = (string)($va[$f['id']] ?? '');
        $y = (string)($vb[$f['id']] ?? '');
        if ($x !== $y) {
            $fieldRows[(int)$f['id']] = [$f['name'], $x, $y];
            $fieldDefs[(int)$f['id']] = $f;
        }
    }
}

if (is_post() && $b && ($_POST['action'] ?? '') === 'merge') {
    $bid = (int)$b['id'];
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $beforeA = item_snapshot($id);
        $set = [];
        foreach ($rows as $k => [$label, $x, $y]) {
            $choice = (string)($_POST['pick'][$k] ?? 'a');
            if ($k === 'quantity' && $choice === 'sum') {
                $set['quantity'] = (float)$x + (float)$y;
            } elseif ($k === 'comment' && $choice === 'both') {
                $set['comment'] = trim((string)$x . "\n\n" . (string)$y);
            } elseif ($choice === 'b') {
                $set[$k] = $y;
            }
        }
        if (isset($set['code'])) {
            q('UPDATE items SET code = ? WHERE id = ?', [item_code_generate(), $bid]); // free the ID for this item
        }
        if (isset($set['parent_id']) || (int)$a['parent_id'] === $bid) {
            $set['parent_id'] = $b['parent_id']; // this item was part of the other one
        }
        if ($set) {
            q('UPDATE items SET ' . implode(', ', array_map(fn($c) => "$c = ?", array_keys($set))) . ", updated_at = datetime('now', 'localtime') WHERE id = ?",
                [...array_values($set), $id]);
        }
        foreach ($fieldRows as $fid => [$label, $x, $y]) {
            $choice = (string)($_POST['pick']['f' . $fid] ?? ($x === '' ? 'b' : 'a'));
            if ($choice === 'b') {
                q($y === '' ? 'DELETE FROM item_field_values WHERE item_id = ? AND field_id = ?' : 'INSERT INTO item_field_values (item_id, field_id, value) VALUES (?, ?, ?)
                   ON CONFLICT(item_id, field_id) DO UPDATE SET value = excluded.value', $y === '' ? [$id, $fid] : [$id, $fid, $y]);
            }
        }
        // what moves over from the other item
        $order = (int)q('SELECT COALESCE(MAX(sort_order), 0) FROM item_images WHERE item_id = ?', [$id])->fetchColumn();
        q('UPDATE item_images SET item_id = ?, sort_order = sort_order + ?, is_default = 0 WHERE item_id = ?', [$id, $order, $bid]);
        item_images_fix_default($id);
        foreach (['item_journal', 'maintenance_tasks', 'item_loans', 'reservations', 'food_usage'] as $table) {
            q("UPDATE $table SET item_id = ? WHERE item_id = ?", [$id, $bid]);
        }
        q('UPDATE shopping_items SET item_id = ? WHERE item_id = ?', [$id, $bid]);
        foreach (['item_tags' => 'tag_id', 'favourite_items' => 'user_id', 'packing_list_items' => 'list_id'] as $table => $col) {
            q("INSERT OR IGNORE INTO $table ($col, item_id" . ($table === 'packing_list_items' ? ', packed, sort_order' : '') . ")
               SELECT $col, ?" . ($table === 'packing_list_items' ? ', packed, sort_order' : '') . " FROM $table WHERE item_id = ?", [$id, $bid]);
            q("DELETE FROM $table WHERE item_id = ?", [$bid]);
        }
        q('UPDATE items SET parent_id = ? WHERE parent_id = ?', [$id, $bid]); // its sub-items
        item_sync_locations($id);
        item_fix_collection_links(); // sub-items follow a changed collection
        audit('update', 'item', $id, (string)($set['name'] ?? $a['name']), audit_diff($beforeA, item_snapshot($id))
            + ['Merged' => ['', $b['name'] . ' (' . $b['code'] . ')']], item_collection_of($id));
        trash_items([$bid], 'merged into ' . ($set['name'] ?? $a['name']));
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    flash(t('“{name}” was merged into this item; it is in the recycle bin now.', ['name' => $b['name']]));
    redirect(url('item', ['id' => $id]));
}

$count = fn(string $sql, int $iid) => (int)q($sql, [$iid])->fetchColumn();
layout_header(t('Merge items') . ': ' . $a['name'], 'items', [$a['name']]);
?>
<div class="page-head">
    <div>
        <p class="crumbs"><a href="<?= h(url('item', ['id' => $id])) ?>">← <?= h($a['name']) ?></a></p>
        <h1>Merge items</h1>
        <p class="muted">Two items that are the same thing become one: this item stays, the other one moves to the recycle bin.</p>
    </div>
</div>

<div class="card">
    <form method="get" class="inline-form" action="<?= h(url('item_merge', ['id' => $id])) ?>">
        <label>Merge with <input type="text" name="with" list="merge-items" required autocomplete="off" value="<?= h($b ? $b['name'] . ' [' . $b['code'] . ']' : '') ?>" placeholder="Item name or ID"></label>
        <datalist id="merge-items">
            <?php foreach (q('SELECT name, code FROM items i WHERE ' . collection_scope_sql('i', true) . ' AND id <> ? ORDER BY name COLLATE NOCASE LIMIT 3000', [$id])->fetchAll() as $o): ?>
                <option value="<?= h($o['name'] . ' [' . $o['code'] . ']') ?>">
            <?php endforeach; ?>
        </datalist>
        <button class="btn" type="submit">Compare</button>
    </form>
</div>

<?php if ($b): $bid = (int)$b['id']; ?>
    <form method="post" class="card table-wrap">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="merge"><input type="hidden" name="with" value="<?= $bid ?>">
        <h2>Which values to keep</h2>
        <?php if (!$rows && !$fieldRows): ?><p class="muted">All values are the same.</p><?php else: ?>
        <table class="table merge-table">
            <thead><tr><th></th>
                <th><a href="<?= h(url('item', ['id' => $id])) ?>"><?= h($a['name']) ?></a> <span class="muted small">(<span>stays</span>)</span></th>
                <th><a href="<?= h(url('item', ['id' => $bid])) ?>"><?= h($b['name']) ?></a> <span class="muted small">(<span>to the recycle bin</span>)</span></th></tr></thead>
            <tbody>
            <?php foreach ($rows as $k => [$label, $x, $y]): $def = ($x === null || $x === '') ? 'b' : 'a'; ?>
                <tr><th scope="row"><?= h($label) ?></th>
                    <td><label class="check"><input type="radio" name="pick[<?= $k ?>]" value="a"<?= $def === 'a' ? ' checked' : '' ?>> <?= h($show($k, $x)) ?></label></td>
                    <td><label class="check"><input type="radio" name="pick[<?= $k ?>]" value="b"<?= $def === 'b' ? ' checked' : '' ?>> <?= h($show($k, $y)) ?></label>
                        <?php if ($k === 'quantity' && is_numeric($x) && is_numeric($y)): ?><label class="check"><input type="radio" name="pick[quantity]" value="sum"> <span>Sum</span>: <?= h(fmt_quantity((float)$x + (float)$y)) ?></label><?php endif; ?>
                        <?php if ($k === 'comment' && (string)$x !== '' && (string)$y !== ''): ?><label class="check"><input type="radio" name="pick[comment]" value="both"> Both</label><?php endif; ?></td></tr>
            <?php endforeach; ?>
            <?php foreach ($fieldRows as $fid => [$label, $x, $y]): $def = $x === '' ? 'b' : 'a'; ?>
                <tr><th scope="row"><?= h($label) ?></th>
                    <td><label class="check"><input type="radio" name="pick[f<?= $fid ?>]" value="a"<?= $def === 'a' ? ' checked' : '' ?>> <?= h($x !== '' ? field_text($fieldDefs[$fid], $x) : '—') ?></label></td>
                    <td><label class="check"><input type="radio" name="pick[f<?= $fid ?>]" value="b"<?= $def === 'b' ? ' checked' : '' ?>> <?= h($y !== '' ? field_text($fieldDefs[$fid], $y) : '—') ?></label></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
        <h2 class="mt">Moves over from “<?= h($b['name']) ?>”</h2>
        <ul class="small">
            <li><span>Photos</span>: <?= $count('SELECT COUNT(*) FROM item_images WHERE item_id = ?', $bid) ?></li>
            <li><span>Journal entries</span>: <?= $count('SELECT COUNT(*) FROM item_journal WHERE item_id = ?', $bid) ?></li>
            <li><span>Maintenance tasks</span>: <?= $count('SELECT COUNT(*) FROM maintenance_tasks WHERE item_id = ?', $bid) ?></li>
            <li><span>Loans and reservations</span>: <?= $count('SELECT COUNT(*) FROM item_loans WHERE item_id = ?', $bid) + $count('SELECT COUNT(*) FROM reservations WHERE item_id = ?', $bid) ?></li>
            <li><span>Sub-items</span>: <?= $count('SELECT COUNT(*) FROM items WHERE parent_id = ?', $bid) ?></li>
            <li><span>Tags, favourites, packing lists and shopping-list entries are joined.</span></li>
        </ul>
        <div class="form-actions">
            <button class="btn btn-primary" type="submit" onclick="return confirm(this.dataset.q)" data-q="<?= h(t('Merge “{name}” into this item? It goes to the recycle bin afterwards.', ['name' => $b['name']])) ?>">Merge</button>
            <a class="btn btn-ghost" href="<?= h(url('item', ['id' => $id])) ?>">Cancel</a>
        </div>
    </form>
<?php endif; ?>
<?php layout_footer();
