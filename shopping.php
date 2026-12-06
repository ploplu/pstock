<?php
require __DIR__ . '/lib/bootstrap.php';

if (!shopping_enabled()) {
    not_found('The shopping list is switched off' . (is_admin() ? ' (Admin → Dashboard → Features).' : '.'));
}

// Shopping lists: one per collection, shared by everyone with access (editors change it, viewers only see it).
// Entries are free text with an optional amount and unit, or linked to an item ("Add to shopping list" on the item page):
// ticking a linked entry off as bought restocks the item (amount added to its quantity, item active again).

/** Collections whose lists are shown: the active one, or all the user can see. */
function shopping_collections(): array
{
    $active = active_collection_id();
    return array_values(array_filter(collections_all(), fn($c) => $active !== null ? (int)$c['id'] === $active : can_view_collection((int)$c['id'])));
}

/** An entry the current user may change, or null. */
function shopping_entry(int $id): ?array
{
    $e = q('SELECT * FROM shopping_items WHERE id = ?', [$id])->fetch();
    return $e && can_edit_collection((int)$e['collection_id']) ? $e : null;
}

/** Parse an amount ("2", "0,5"); '' = none. Returns [value|null, ok]. */
function shopping_amount(string $raw): array
{
    $raw = str_replace(',', '.', trim($raw));
    if ($raw === '') {
        return [null, true];
    }
    return is_numeric($raw) && (float)$raw > 0 ? [round((float)$raw, 3), true] : [null, false];
}

/** Add (or, with $sign -1, take back) the amount of a bought entry to its linked item. Returns a message or ''. */
function shopping_restock(array $entry, int $sign): string
{
    if (!$entry['item_id'] || !($item = q('SELECT * FROM items WHERE id = ?', [(int)$entry['item_id']])->fetch())) {
        return '';
    }
    $amount = $entry['amount'] !== null ? (float)$entry['amount'] : 1.0;
    $before = item_snapshot((int)$item['id']);
    $min = item_kind($item) === 'food' ? 0 : 1;
    $qty = round(max($min, (float)$item['quantity'] + $sign * $amount), 3);
    // bought: active again; taken back to nothing (food): used up again
    $active = $sign > 0 ? 1 : ($min === 0 && $qty <= 0 ? 0 : (int)$item['active']);
    $unitNote = '';
    $eu = mb_strtolower(trim((string)$entry['unit']));
    $iu = mb_strtolower(trim((string)$item['unit']));
    if ($eu !== '' && $iu !== '' && $eu !== $iu) {
        $unitNote = " The list said {$entry['unit']}, the item counts in {$item['unit']}: check the quantity.";
    }
    q("UPDATE items SET quantity = ?, active = ?, updated_at = datetime('now', 'localtime') WHERE id = ?", [$qty, $active, $item['id']]);
    $diff = audit_diff($before, item_snapshot((int)$item['id']));
    if ($diff) {
        audit('update', 'item', (int)$item['id'], $item['name'], $diff + ['Shopping list' => ['', $sign > 0 ? 'bought' : 'purchase taken back']], item_collection_id($item));
    }
    return '“' . $item['name'] . '” ' . ($sign > 0 ? 'restocked' : 'set back') . ' to ' . fmt_quantity_unit($qty, $item['unit']) . '.' . $unitNote;
}

if (is_post()) {
    $action = $_POST['action'] ?? '';
    $back = match (true) {
        post_str('back') === 'item' && (int)($_POST['item_id'] ?? 0) > 0 => url('item', ['id' => (int)$_POST['item_id']]),
        post_str('back') === 'dashboard' => ROOT . '#shopping',
        default => url('shopping'),
    };

    // Free entry
    if ($action === 'add') {
        $cid = (int)post_str('collection_id');
        $name = mb_substr(post_str('name'), 0, 200);
        [$amount, $ok] = shopping_amount(post_str('amount'));
        if (!can_edit_collection($cid) || !q('SELECT 1 FROM collections WHERE id = ?', [$cid])->fetchColumn()) {
            flash('You cannot change this shopping list.', 'error');
        } elseif ($name === '') {
            flash('Enter what to buy.', 'error');
        } elseif (!$ok) {
            flash('The amount must be a number above 0, e.g. 2 or 0.5.', 'error');
        } else {
            q('INSERT INTO shopping_items (collection_id, name, amount, unit, created_by) VALUES (?, ?, ?, ?, ?)',
                [$cid, $name, $amount, mb_substr(post_str('unit'), 0, 20) ?: 'pcs', current_user()['id']]);
            flash("“{$name}” added to the shopping list.");
        }
        redirect($back);
    }

    // An item (item page): an open entry of the same item gets the amount added
    if ($action === 'add_item') {
        $item = q('SELECT * FROM items WHERE id = ?', [(int)($_POST['item_id'] ?? 0)])->fetch();
        [$amount, $ok] = shopping_amount(post_str('amount'));
        if (!$item || $item['collection_id'] === null || !can_edit_collection((int)$item['collection_id'])) {
            flash('You cannot add this item to a shopping list.', 'error');
        } elseif (!item_can_shop($item)) {
            flash('Items of this category cannot be put on the shopping list (Admin → Item categories).', 'error');
        } elseif (!$ok) {
            flash('The amount must be a number above 0, e.g. 2 or 0.5.', 'error');
        } else {
            $unit = mb_substr(post_str('unit'), 0, 20) ?: (trim((string)$item['unit']) ?: 'pcs');
            $open = q('SELECT * FROM shopping_items WHERE item_id = ? AND done = 0', [$item['id']])->fetch();
            if ($open) {
                $sum = $open['amount'] !== null || $amount !== null ? ($open['amount'] ?? 1) + ($amount ?? 1) : null;
                q('UPDATE shopping_items SET amount = ?, unit = COALESCE(?, unit) WHERE id = ?', [$sum, $unit, $open['id']]);
                flash('Already on the shopping list: now ' . fmt_quantity_unit($sum ?? 1, $unit ?? $open['unit']) . '.');
            } else {
                q('INSERT INTO shopping_items (collection_id, name, amount, unit, item_id, created_by) VALUES (?, ?, ?, ?, ?, ?)',
                    [$item['collection_id'], $item['name'], $amount, $unit, $item['id'], current_user()['id']]);
                flash('“' . $item['name'] . '” added to the shopping list.');
            }
        }
        redirect($back);
    }

    // Bought / not bought (a linked item is restocked, or set back)
    if ($action === 'toggle' && ($e = shopping_entry((int)($_POST['id'] ?? 0)))) {
        $done = $e['done'] ? 0 : 1;
        q("UPDATE shopping_items SET done = ?, done_at = CASE WHEN ? = 1 THEN datetime('now', 'localtime') END, done_by = ? WHERE id = ?",
            [$done, $done, $done ? current_user()['id'] : null, $e['id']]);
        $msg = shopping_restock($e, $done ? 1 : -1);
        if ($msg !== '') {
            flash($msg);
        }
        redirect($back);
    }

    if ($action === 'delete' && ($e = shopping_entry((int)($_POST['id'] ?? 0)))) {
        q('DELETE FROM shopping_items WHERE id = ?', [$e['id']]);
        redirect($back);
    }

    if ($action === 'clear_done') {
        $cid = (int)post_str('collection_id');
        if (can_edit_collection($cid)) {
            $n = q('DELETE FROM shopping_items WHERE collection_id = ? AND done = 1', [$cid])->rowCount();
            flash("$n bought entr" . ($n === 1 ? 'y' : 'ies') . ' removed.');
        }
        redirect($back);
    }
    redirect($back);
}

$lists = shopping_collections();
$entries = [];
if ($lists) {
    $ids = implode(',', array_map(fn($c) => (int)$c['id'], $lists));
    foreach (q("SELECT s.*, i.code AS item_code, i.quantity AS item_quantity, i.unit AS item_unit, i.active AS item_active,
                       COALESCE(NULLIF(trim(u.display_name), ''), u.username) AS created_name
                FROM shopping_items s LEFT JOIN items i ON i.id = s.item_id LEFT JOIN users u ON u.id = s.created_by
                WHERE s.collection_id IN ($ids)
                ORDER BY s.done, CASE WHEN s.done = 1 THEN s.done_at END DESC, s.name COLLATE NOCASE")->fetchAll() as $e) {
        $entries[(int)$e['collection_id']][] = $e;
    }
}
$unitList = '<datalist id="unit-list">' . implode('', array_map(fn($u) => '<option value="' . h($u) . '">', FOOD_UNITS)) . '</datalist>';

layout_header('Shopping list', 'shopping');
?>
<div class="page-head">
    <div>
        <h1>Shopping list</h1>
        <p class="muted"><?= active_collection_id() !== null ? 'Collection <strong>' . h($lists[0]['name'] ?? '') . '</strong>' : 'One list per collection' ?>.
            Add items from their page (<em>Add to shopping list</em>): ticking them off as bought adds the amount to the item.</p>
    </div>
</div>

<?php if (!$lists): ?>
    <div class="card"><p class="muted">No collection to show. Shopping lists belong to collections.</p></div>
<?php endif; ?>

<?= $unitList ?>
<?php foreach ($lists as $c):
    $cid = (int)$c['id'];
    $canEdit = can_edit_collection($cid);
    $open = array_values(array_filter($entries[$cid] ?? [], fn($e) => !$e['done']));
    $bought = array_values(array_filter($entries[$cid] ?? [], fn($e) => $e['done']));
    if (!$canEdit && !$open && !$bought && count($lists) > 1) {
        continue; // nothing to see in a view-only list
    } ?>
    <div class="card shopping" id="list-<?= $cid ?>">
        <div class="card-head"><h2><?= h($c['name']) ?> <span class="count"><?= count($open) ?></span></h2>
            <?php if (!$canEdit): ?><span class="muted small">view only</span><?php endif; ?></div>

        <?php if ($canEdit): ?>
            <form method="post" class="shop-add">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="add">
                <input type="hidden" name="collection_id" value="<?= $cid ?>">
                <input type="text" name="name" placeholder="Add something, e.g. Coffee" maxlength="200" required aria-label="What to buy">
                <input type="text" inputmode="decimal" name="amount" placeholder="Amount" class="input-num" aria-label="Amount">
                <input type="text" name="unit" list="unit-list" value="pcs" placeholder="Unit" maxlength="20" class="input-unit" aria-label="Unit">
                <button class="btn btn-primary" type="submit">Add</button>
            </form>
        <?php endif; ?>

        <?php if (!$open): ?>
            <p class="muted">Nothing to buy.</p>
        <?php else: ?>
            <ul class="shop-list">
                <?php foreach ($open as $e): ?>
                    <?= shopping_row($e, $canEdit) ?>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <?php if ($bought): ?>
            <details class="shop-bought">
                <summary class="muted">Bought (<?= count($bought) ?>)</summary>
                <ul class="shop-list">
                    <?php foreach ($bought as $e): ?>
                        <?= shopping_row($e, $canEdit) ?>
                    <?php endforeach; ?>
                </ul>
                <?php if ($canEdit): ?>
                    <form method="post" class="inline" data-confirm="Remove the <?= count($bought) ?> bought entries from the list?">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="clear_done">
                        <input type="hidden" name="collection_id" value="<?= $cid ?>">
                        <button class="btn btn-sm" type="submit">Clear bought</button>
                    </form>
                <?php endif; ?>
            </details>
        <?php endif; ?>
    </div>
<?php endforeach; ?>
<?php
/** One entry: tick box (bought), name (linked item), amount, who added it, remove. */
function shopping_row(array $e, bool $canEdit): string
{
    $amount = trim(fmt_quantity_unit($e['amount'] ?? '', $e['unit']));
    $form = fn(string $action, string $label, string $class, string $title) => '<form method="post" class="inline">' . csrf_field()
        . '<input type="hidden" name="action" value="' . $action . '"><input type="hidden" name="id" value="' . (int)$e['id'] . '">'
        . '<button class="' . $class . '" type="submit" title="' . h($title) . '" aria-label="' . h($title) . '">' . $label . '</button></form>';
    $name = $e['item_id'] ? '<a href="' . h(url('item', ['id' => (int)$e['item_id']])) . '">' . h($e['name']) . '</a>' : h($e['name']);
    $info = [];
    if ($e['item_id'] && !$e['done']) {
        $info[] = 'in stock: ' . ($e['item_active'] ? fmt_quantity_unit($e['item_quantity'], $e['item_unit']) : 'used up');
    }
    if ($e['created_name']) {
        $info[] = 'added by ' . $e['created_name'];
    }
    if ($e['done'] && $e['done_at']) {
        $info[] = 'bought ' . substr((string)$e['done_at'], 0, 16);
    }
    return '<li class="shop-row' . ($e['done'] ? ' done' : '') . '">'
        . ($canEdit ? $form('toggle', $e['done'] ? '☑' : '☐', 'shop-tick', $e['done'] ? 'Not bought' : 'Bought' . ($e['item_id'] ? ' (adds the amount to the item)' : ''))
                    : '<span class="shop-tick">' . ($e['done'] ? '☑' : '☐') . '</span>')
        . '<span class="shop-name">' . $name . ($amount !== '' ? ' <span class="shop-amount">' . h($amount) . '</span>' : '')
        . ($info ? '<span class="muted small"> · ' . h(implode(' · ', $info)) . '</span>' : '') . '</span>'
        . ($canEdit ? $form('delete', '×', 'btn btn-sm btn-ghost', 'Remove') : '')
        . '</li>';
}
layout_footer();
