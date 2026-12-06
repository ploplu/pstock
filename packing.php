<?php
require __DIR__ . '/lib/bootstrap.php';
require_once __DIR__ . '/lib/packing.php';

// Packing lists (lib/packing.php): /packing = all lists, /packing/<id> = one list to tick off and print.

$id = (int)($_GET['id'] ?? 0);
$list = $id ? packing_list($id) : null;
if ($id && !$list) {
    not_found(t('This packing list does not exist.'));
}
$canEdit = can_edit_anything();
$back = fn() => redirect($id ? url('packing', ['id' => $id]) : url('packing'));

if (is_post() && $canEdit) {
    $action = $_POST['action'] ?? '';
    $ajax = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch';
    if ($action === 'create') {
        $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 120);
        if ($name === '') {
            flash(t('Give the list a name.'), 'error');
            redirect(url('packing'));
        }
        q('INSERT INTO packing_lists (name, created_by) VALUES (?, ?)', [$name, current_user()['id'] ?? null]);
        $new = (int)db()->lastInsertId();
        audit('create', 'packing_list', $new, $name);
        // "Add to packing list" from an item page with a new list
        if ($itemId = (int)($_POST['item_id'] ?? 0)) {
            packing_add($new, $itemId);
        }
        redirect(url('packing', ['id' => $new]));
    }
    if (!$list) {
        $back();
    }
    if ($action === 'toggle') {
        $itemId = (int)($_POST['item_id'] ?? 0);
        $packed = !empty($_POST['packed']) ? 1 : 0;
        q('UPDATE packing_list_items SET packed = ? WHERE list_id = ? AND item_id = ?', [$packed, $id, $itemId]);
        if ($ajax) {
            header('Content-Type: application/json');
            echo json_encode(['ok' => true, 'packed' => $packed,
                'count' => (int)q('SELECT COUNT(*) FROM packing_list_items WHERE list_id = ? AND packed = 1', [$id])->fetchColumn()]);
            exit;
        }
        $back();
    }
    if ($action === 'add') {
        $ref = trim((string)($_POST['item'] ?? ''));
        // "Name [CODE]" from the suggestions, an item ID, or an exact item name
        $code = preg_match('/\[([A-Za-z0-9_-]{1,32})\]\s*$/', $ref, $m) ? $m[1] : $ref;
        $it = item_by_code($code);
        if (!$it) {
            $byName = array_values(array_filter(q('SELECT * FROM items WHERE name = ? COLLATE NOCASE AND retired_on IS NULL', [$ref])->fetchAll(),
                fn($i) => can_view_collection(item_collection_id($i))));
            $it = count($byName) === 1 ? $byName[0] : null;
        }
        if (!$it || !can_view_collection(item_collection_id($it))) {
            flash(t('No item “{name}” found. Choose one from the suggestions, or type its ID.', ['name' => $ref]), 'error');
        } elseif (packing_add($id, (int)$it['id'])) {
            flash(t('“{name}” added.', ['name' => $it['name']]));
        } else {
            flash(t('“{name}” is already on the list.', ['name' => $it['name']]), 'warning');
        }
        redirect(url('packing', ['id' => $id]) . '#add');
    }
    if ($action === 'remove') {
        q('DELETE FROM packing_list_items WHERE list_id = ? AND item_id = ?', [$id, (int)($_POST['item_id'] ?? 0)]);
        $back();
    }
    if ($action === 'unpack') {
        q('UPDATE packing_list_items SET packed = 0 WHERE list_id = ?', [$id]);
        flash(t('Everything is unticked: ready for the next time.'));
        $back();
    }
    if ($action === 'rename') {
        $name = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 120);
        if ($name !== '') {
            q('UPDATE packing_lists SET name = ?, note = ? WHERE id = ?', [$name, trim((string)($_POST['note'] ?? '')) ?: null, $id]);
            audit('update', 'packing_list', $id, $name, array_filter(['Name' => $name !== $list['name'] ? [$list['name'], $name] : null]));
        }
        $back();
    }
    if ($action === 'share_on' || $action === 'share_off') {
        $token = $action === 'share_on' ? bin2hex(random_bytes(16)) : null;
        q('UPDATE packing_lists SET share_token = ? WHERE id = ?', [$token, $id]);
        audit('update', 'packing_list', $id, $list['name'], ['Share link' => [$list['share_token'] ? 'on' : 'off', $token ? ($list['share_token'] ? 'new link' : 'on') : 'off']]);
        flash($token ? t('Share link created. Anyone with the link can see this list (names and quantities only).') : t('Sharing stopped: the link no longer works.'));
        $back();
    }
    if ($action === 'delete') {
        q('DELETE FROM packing_lists WHERE id = ?', [$id]);
        audit('delete', 'packing_list', $id, $list['name']);
        flash(t('Packing list “{name}” deleted.', ['name' => $list['name']]));
        redirect(url('packing'));
    }
}

if (!$list):
    $lists = packing_lists();
    layout_header('Packing lists', 'packing');
    ?>
    <div class="page-head"><div><h1>Packing lists</h1>
        <p class="muted">Lists of things to take along: tick them off while packing, untick them all when everything is back.</p></div></div>
    <div class="card">
        <?php if (!$lists): ?>
            <p class="muted">No packing lists yet.</p>
        <?php else: ?>
            <ul class="item-list packing-index">
                <?php foreach ($lists as $l): ?>
                    <li>
                        <div class="item-list-main"><a class="strong" href="<?= h(url('packing', ['id' => (int)$l['id']])) ?>"><?= h($l['name']) ?></a>
                            <?php if ($l['note']): ?><div class="muted small"><?= h($l['note']) ?></div><?php endif; ?></div>
                        <span class="muted small nowrap"><?= (int)$l['packed'] ?> / <?= (int)$l['total'] ?> <span>packed</span></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <?php if ($canEdit): ?>
            <form method="post" class="inline-form mt">
                <?= csrf_field() ?><input type="hidden" name="action" value="create">
                <?php if ($forItem = q('SELECT id, name FROM items WHERE id = ?', [(int)($_GET['new_for'] ?? 0)])->fetch()): ?>
                    <input type="hidden" name="item_id" value="<?= (int)$forItem['id'] ?>"><span class="small">“<?= h($forItem['name']) ?>” → </span>
                <?php endif; ?>
                <input type="text" name="name" maxlength="120" required<?= $forItem ? ' autofocus' : '' ?> placeholder="New list, e.g. Camping trip" aria-label="Name of the new list">
                <button class="btn btn-primary" type="submit">Create list</button>
            </form>
        <?php endif; ?>
    </div>
    <?php
    layout_footer();
    exit;
endif;

$items = packing_items($id);
$packed = count(array_filter($items, fn($i) => $i['packed']));
layout_header($list['name'], 'packing', [t('Packing lists')]);
?>
<div class="page-head">
    <div>
        <p class="crumbs no-print"><a href="<?= h(url('packing')) ?>">Packing lists</a></p>
        <h1><?= h($list['name']) ?> <span class="count"><span id="packed-count"><?= $packed ?></span> / <?= count($items) ?></span></h1>
        <?php if ($list['note']): ?><p class="muted"><?= nl2br(h($list['note'])) ?></p><?php endif; ?>
    </div>
    <div class="actions no-print">
        <button class="btn" type="button" onclick="window.print()">🖨 Print</button>
        <?php if ($canEdit && $packed): ?>
            <form method="post" class="inline" data-confirm="Untick all items of this list?">
                <?= csrf_field() ?><input type="hidden" name="action" value="unpack"><button class="btn" type="submit">↺ Untick all</button>
            </form>
        <?php endif; ?>
    </div>
</div>

<div class="card table-wrap packing">
    <?php if (!$items): ?>
        <p class="muted">The list is empty. Add items below, or with “Add to packing list” on an item page.</p>
    <?php else: ?>
        <table class="table packing-table">
            <thead><tr><th class="packing-check"><span class="sr-only">Packed</span></th><th>Item</th><th>Location</th><th>Qty</th><th class="no-print"></th></tr></thead>
            <tbody>
            <?php foreach ($items as $it): ?>
                <tr class="<?= $it['packed'] ? 'is-packed' : '' ?>">
                    <td class="packing-check">
                        <form method="post" class="inline packing-toggle">
                            <?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="item_id" value="<?= (int)$it['id'] ?>">
                            <input type="hidden" name="packed" value="">
                            <input type="checkbox" name="packed" value="1"<?= $it['packed'] ? ' checked' : '' ?><?= $canEdit ? '' : ' disabled' ?> aria-label="Packed">
                            <noscript><button class="btn btn-sm" type="submit">Save</button></noscript>
                        </form>
                    </td>
                    <td><a href="<?= h(url('item', ['id' => (int)$it['id']])) ?>"><?= h($it['name']) ?></a> <span class="muted small"><?= h($it['code']) ?></span><?= missing_badge($it) ?><?= item_retired($it) ? retire_badge($it) : '' ?></td>
                    <td class="muted small"><?= h(location_path_text($it['location_id'] !== null ? (int)$it['location_id'] : null)) ?></td>
                    <td class="nowrap"><?= h(fmt_quantity_unit($it['quantity'], $it['unit'])) ?></td>
                    <td class="no-print"><?php if ($canEdit): ?>
                        <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="remove"><input type="hidden" name="item_id" value="<?= (int)$it['id'] ?>">
                            <button class="btn-link" type="submit" title="Remove from the list" aria-label="Remove from the list">✕</button></form>
                    <?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<?php if ($canEdit): ?>
    <div class="grid-2 no-print">
        <div class="card" id="add">
            <h2>Add an item</h2>
            <form method="post" class="inline-form">
                <?= csrf_field() ?><input type="hidden" name="action" value="add">
                <input type="text" name="item" list="packing-items" required autocomplete="off" placeholder="Item name or ID" aria-label="Item name or ID">
                <datalist id="packing-items">
                    <?php foreach (q('SELECT name, code FROM items i WHERE ' . collection_scope_sql() . ' ORDER BY name COLLATE NOCASE LIMIT 3000')->fetchAll() as $o): ?>
                        <option value="<?= h($o['name'] . ' [' . $o['code'] . ']') ?>">
                    <?php endforeach; ?>
                </datalist>
                <button class="btn btn-primary" type="submit">Add</button>
            </form>
        </div>
        <div class="card">
            <h2>List</h2>
            <form method="post" class="form">
                <?= csrf_field() ?><input type="hidden" name="action" value="rename">
                <label>Name <input type="text" name="name" maxlength="120" required value="<?= h($list['name']) ?>"></label>
                <label>Note <input type="text" name="note" maxlength="500" value="<?= h((string)$list['note']) ?>"></label>
                <div class="form-actions"><button class="btn" type="submit">Save</button></div>
            </form>
            <h3 class="small mt">Share</h3>
            <?php if ($list['share_token']): $shareUrl = public_base_url() . 'share?t=' . $list['share_token']; ?>
                <p class="small"><a href="<?= h($shareUrl) ?>" target="_blank" rel="noopener"><?= h($shareUrl) ?></a> <?= copy_button($shareUrl) ?></p>
                <form method="post" class="inline" data-confirm="Stop sharing? The link stops working.">
                    <?= csrf_field() ?><input type="hidden" name="action" value="share_off"><button class="btn btn-sm btn-ghost" type="submit">Stop sharing</button>
                </form>
            <?php else: ?>
                <p class="muted small">A read-only link for people without an account: the item names and quantities, no locations.</p>
                <form method="post" class="inline">
                    <?= csrf_field() ?><input type="hidden" name="action" value="share_on"><button class="btn btn-sm" type="submit">🔗 Create share link</button>
                </form>
            <?php endif; ?>
            <hr class="mt">
            <form method="post" class="inline" data-confirm="Delete the packing list “<?= h($list['name']) ?>”? The items stay as they are.">
                <?= csrf_field() ?><input type="hidden" name="action" value="delete"><button class="btn btn-sm btn-ghost" type="submit">Delete list</button>
            </form>
        </div>
    </div>
    <script>
    // tick / untick without reloading the page
    document.querySelectorAll('.packing-toggle input[type=checkbox]').forEach(function (box) {
        box.addEventListener('change', function () {
            const form = box.form, data = new FormData(form);
            box.closest('tr').classList.toggle('is-packed', box.checked);
            fetch(form.action || location.href, { method: 'POST', body: data, headers: { 'X-Requested-With': 'fetch' }, credentials: 'same-origin' })
                .then(r => r.json()).then(j => { document.getElementById('packed-count').textContent = j.count; })
                .catch(() => form.submit());
        });
    });
    </script>
<?php endif; ?>
<?php layout_footer();
