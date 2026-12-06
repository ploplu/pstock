<?php
require __DIR__ . '/lib/bootstrap.php';

// /item/5 = by id; /item/ZYD9NP (what the QR labels link to) or ?c= = by item code
$code = (string)($_GET['c'] ?? (preg_match('/^\d+$/', (string)($_GET['id'] ?? '')) ? '' : ($_GET['id'] ?? '')));
$id = $code !== '' ? (int)q('SELECT id FROM items WHERE code = ? COLLATE NOCASE', [$code])->fetchColumn() : (int)($_GET['id'] ?? 0);
// a label or link from when the item's ID was its product barcode (now in the EAN field): the item with this barcode
// (/item/<barcode> is all digits, so it is first tried as an internal id)
$oldCode = $code !== '' ? $code : (string)($_GET['id'] ?? '');
if (!q('SELECT 1 FROM items WHERE id = ?', [$id])->fetchColumn() && $oldCode !== '') {
    require_once __DIR__ . '/lib/ean.php';
    if (($ean = ean_normalize($oldCode)) !== null && ($found = ean_items($ean))) {
        redirect(count($found) === 1 ? url('item', ['id' => (int)$found[0]['id']]) : url('ean', ['id' => $ean]));
    }
}
$item = q('SELECT i.*, t.name AS category_name, c.name AS collection_name FROM items i
            LEFT JOIN item_categories t ON t.id = i.category_id
            LEFT JOIN collections c ON c.id = i.collection_id
            WHERE i.id = ?', [$id])->fetch();
if (!$item) {
    not_found('This item does not exist.');
}
if (!can_view_collection(item_collection_id($item))) {
    forbidden('This item belongs to a collection you have no access to.');
}
$canEdit = can_edit_collection(item_collection_id($item));
$kind = item_kind($item);
// features offered by the item's category (Admin → Item categories); what the item already has stays usable
$canSub = item_feature($item, 'feat_subitems');
$canMaint = item_feature($item, 'feat_maintenance');
$canLend = item_feature($item, 'feat_lending');
$canRetire = item_feature($item, 'feat_retire');
$canJournal = item_feature($item, 'feat_journal');
$canGuest = item_feature($item, 'feat_guest');

// Food: use part of the quantity, or all of it ("used up": quantity 0, item inactive)
if (is_post() && $canEdit && $kind === 'food' && in_array($_POST['action'] ?? '', ['use', 'used_up'], true)) {
    $before = item_snapshot($id);
    $left = (float)$item['quantity'];
    if ($_POST['action'] === 'use') {
        $amount = str_replace(',', '.', post_str('amount'));
        if (!is_numeric($amount) || (float)$amount <= 0) {
            flash('Enter the amount you used, e.g. 1 or 0.5.', 'error');
            redirect(url('item', ['id' => $id]));
        }
        $left = round(max(0, $left - (float)$amount), 3);
    } else {
        $left = 0;
    }
    q("UPDATE items SET quantity = ?, active = ?, updated_at = datetime('now', 'localtime') WHERE id = ?", [$left, $left > 0 ? 1 : 0, $id]);
    // for the food statistics (food_stats.php): what was used, and whether it was past its best-before date
    q('INSERT INTO food_usage (item_id, name, category_id, amount, unit, used_up, best_before, used_on, user_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$id, $item['name'], $item['category_id'], round((float)$item['quantity'] - $left, 3), trim((string)$item['unit']) ?: null, $left > 0 ? 0 : 1,
         trim((string)$item['best_before']) ?: null, date('Y-m-d'), current_user()['id'] ?? null]);
    audit_item_update($id, $before);
    flash($left > 0 ? 'Used — ' . fmt_quantity_unit($left, $item['unit']) . ' left.' : '“' . $item['name'] . '” is used up and now inactive.');
    redirect(url('item', ['id' => $id]));
}

// Item without own photos that has a product barcode (EAN field or ID): the product photo from the cached lookup (lib/ean.php)
require_once __DIR__ . '/lib/ean.php';
$itemEan = item_ean($item);
$product = $itemEan !== null ? ean_lookup($itemEan, true) : null;
$productPhoto = $product ? ean_photo_url($product) : '';

// "Save as item photo": store the product photo with the item (cached by the barcode page, else downloaded now)
if (is_post() && $canEdit && ($_POST['action'] ?? '') === 'save_product_photo') {
    $before = item_snapshot($id);
    if ($productPhoto !== '' && !item_images($id) && ($dl = ean_photo_for_item($itemEan, $productPhoto))) {
        $file = image_save_file($dl[0], $dl[1]);
        q('INSERT INTO item_images (item_id, file, sort_order, is_default) VALUES (?, ?, 1, 1)', [$id, $file]);
        q("UPDATE items SET updated_at = datetime('now', 'localtime') WHERE id = ?", [$id]);
        audit_item_update($id, $before);
        flash('The product photo is now the item\'s photo.');
    } else {
        flash('The product photo could not be downloaded; you can add a photo by hand.', 'warning');
    }
    redirect(url('item', ['id' => $id]));
}

// Maintenance tasks and lending (lib/maintenance.php); every change is written to the item's history
$taskErrors = $loanErrors = [];
if (is_post() && $canEdit && str_starts_with((string)($_POST['action'] ?? ''), 'task_')) {
    $log = fn(array $changes) => audit('update', 'item', $id, $item['name'], $changes, item_collection_id($item));
    $action = $_POST['action'];
    $task = null;
    if ($action !== 'task_add') {
        $task = q('SELECT * FROM maintenance_tasks WHERE id = ? AND item_id = ?', [(int)($_POST['task_id'] ?? 0), $id])->fetch() ?: null;
        if (!$task) {
            flash('This maintenance task no longer exists.', 'error');
            redirect(url('item', ['id' => $id]) . '#maintenance');
        }
    }
    if ($action === 'task_add' && !$canMaint) {
        flash(t('Maintenance tasks are switched off for this item category.'), 'error');
        redirect(url('item', ['id' => $id]));
    }
    if ($action === 'task_add' || $action === 'task_edit') {
        [$t, $taskErrors] = maint_input($_POST);
        if (!$taskErrors) {
            $desc = $t['name'] . ' (' . maint_interval_text($t) . ', next due ' . $t['next_due'] . ')';
            if ($action === 'task_add') {
                q('INSERT INTO maintenance_tasks (item_id, name, every, unit, next_due, warn_days) VALUES (?, ?, ?, ?, ?, ?)',
                    [$id, $t['name'], $t['every'], $t['unit'], $t['next_due'], $t['warn_days']]);
                $log(['Maintenance' => ['', 'added: ' . $desc]]);
                flash('Maintenance task “' . $t['name'] . '” added.');
            } else {
                q('UPDATE maintenance_tasks SET name = ?, every = ?, unit = ?, next_due = ?, warn_days = ? WHERE id = ?',
                    [$t['name'], $t['every'], $t['unit'], $t['next_due'], $t['warn_days'], (int)$task['id']]);
                $log(['Maintenance' => [$task['name'] . ' (' . maint_interval_text($task) . ', next due ' . $task['next_due'] . ')', $desc]]);
                flash('Maintenance task “' . $t['name'] . '” saved.');
            }
            redirect(url('item', ['id' => $id]) . '#maintenance');
        }
    } elseif ($action === 'task_done') {
        $date = trim((string)($_POST['done_on'] ?? '')) ?: date('Y-m-d');
        if (!valid_date($date) || $date > date('Y-m-d')) {
            flash('The date it was done must be a valid date, not in the future.', 'error');
        } else {
            $cost = trim((string)($_POST['cost'] ?? '')) !== '' ? money_parse((string)$_POST['cost']) : null;
            $supplier = trim((string)($_POST['supplier'] ?? ''));
            $next = maint_done($task, $date, trim((string)($_POST['note'] ?? '')), $cost !== null ? (float)$cost : null, $supplier);
            $log(['Maintenance: ' . $task['name'] => ['due ' . $task['next_due'], 'done ' . $date . ', next due ' . $next
                . ($cost !== null ? ', cost ' . format_money($cost) : '') . ($supplier !== '' ? ' (' . $supplier . ')' : '')]]);
            flash('“' . $task['name'] . '” done. Next time: ' . $next . '.');
        }
        redirect(($_POST['back'] ?? '') === 'dashboard' ? ROOT . '#date-alerts' : url('item', ['id' => $id]) . '#maintenance');
    } elseif ($action === 'task_delete') {
        q('DELETE FROM maintenance_tasks WHERE id = ?', [(int)$task['id']]);
        $log(['Maintenance' => ['removed: ' . $task['name'] . ' (' . maint_interval_text($task) . ')', '']]);
        flash('Maintenance task “' . $task['name'] . '” removed.');
        redirect(url('item', ['id' => $id]) . '#maintenance');
    }
}
// Reservations (lib/maintenance.php): book the item for a date range; ranges must not overlap
$resErrors = [];
if (is_post() && $canEdit && in_array($_POST['action'] ?? '', ['res_add', 'res_delete'], true)) {
    $log = fn(array $changes) => audit('update', 'item', $id, $item['name'], $changes, item_collection_id($item));
    if ($_POST['action'] === 'res_delete') {
        $r = q('SELECT * FROM reservations WHERE id = ? AND item_id = ?', [(int)($_POST['res_id'] ?? 0), $id])->fetch();
        if ($r) {
            q('DELETE FROM reservations WHERE id = ?', [(int)$r['id']]);
            $log(['Reservation' => ['removed: ' . $r['who'] . ' ' . reservation_range($r), '']]);
            flash(t('Reservation removed.'));
        }
        redirect(url('item', ['id' => $id]) . '#lending');
    }
    $who = mb_substr(trim((string)($_POST['who'] ?? '')), 0, 120);
    $from = trim((string)($_POST['from_date'] ?? ''));
    $to = trim((string)($_POST['to_date'] ?? '')) ?: $from;
    if (!$canLend) {
        $resErrors[] = t('Lending is switched off for this item category.');
    }
    if ($who === '') {
        $resErrors[] = t('For whom is it reserved?');
    }
    if (!valid_date($from) || !valid_date($to) || $to < $from) {
        $resErrors[] = t('Enter a valid date range (the end not before the start).');
    } elseif ($to < date('Y-m-d')) {
        $resErrors[] = t('The reservation is already over.');
    } elseif ($o = reservation_overlap($id, $from, $to)) {
        $resErrors[] = t('Already reserved for {name}: {date}.', ['name' => $o['who'], 'date' => reservation_range($o)]);
    }
    if (!$resErrors) {
        q('INSERT INTO reservations (item_id, who, from_date, to_date, note, created_by) VALUES (?, ?, ?, ?, ?, ?)',
            [$id, $who, $from, $to, mb_substr(trim((string)($_POST['note'] ?? '')), 0, 500) ?: null, current_user()['id'] ?? null]);
        $log(['Reservation' => ['', $who . ' ' . ($from === $to ? $from : $from . ' → ' . $to)]]);
        flash(t('Reserved for {name}.', ['name' => $who]));
        redirect(url('item', ['id' => $id]) . '#lending');
    }
}

if (is_post() && $canEdit && str_starts_with((string)($_POST['action'] ?? ''), 'loan_')) {
    $log = fn(array $changes) => audit('update', 'item', $id, $item['name'], $changes, item_collection_id($item));
    $open = loan_open($id);
    if ($_POST['action'] === 'loan_lend' && !$canLend) {
        flash(t('Lending is switched off for this item category.'), 'error');
        redirect(url('item', ['id' => $id]));
    }
    if ($_POST['action'] === 'loan_lend') {
        $borrower = mb_substr(trim((string)($_POST['borrower'] ?? '')), 0, 120);
        $lent = trim((string)($_POST['lent_on'] ?? '')) ?: date('Y-m-d');
        $due = trim((string)($_POST['due_on'] ?? ''));
        if ($open) {
            $loanErrors[] = 'The item is already lent to ' . $open['borrower'] . '.';
        }
        if ($borrower === '') {
            $loanErrors[] = 'Who borrows it?';
        }
        if (!valid_date($lent)) {
            $loanErrors[] = 'The lending date is not a valid date.';
        }
        if ($due !== '' && (!valid_date($due) || $due < $lent)) {
            $loanErrors[] = 'The return date must be a valid date, not before the lending date.';
        }
        if (!$loanErrors) {
            q('INSERT INTO item_loans (item_id, borrower, lent_on, due_on, note, created_by) VALUES (?, ?, ?, ?, ?, ?)',
                [$id, $borrower, $lent, $due !== '' ? $due : null, trim((string)($_POST['note'] ?? '')) ?: null, current_user()['id'] ?? null]);
            $log(['Lent to' => ['', $borrower . ' since ' . $lent . ($due !== '' ? ', return by ' . $due : '')]]);
            flash('“' . $item['name'] . '” is lent to ' . $borrower . '.');
            redirect(url('item', ['id' => $id]) . '#lending');
        }
    } elseif ($_POST['action'] === 'loan_return' && $open) {
        $date = trim((string)($_POST['returned_on'] ?? '')) ?: date('Y-m-d');
        if (!valid_date($date) || $date < $open['lent_on']) {
            flash('The return date must be a valid date, not before it was lent.', 'error');
        } else {
            q('UPDATE item_loans SET returned_on = ? WHERE id = ?', [$date, (int)$open['id']]);
            $log(['Lent to' => [$open['borrower'] . ' since ' . $open['lent_on'], 'returned ' . $date]]);
            flash('“' . $item['name'] . '” is back from ' . $open['borrower'] . '.');
        }
        redirect(($_POST['back'] ?? '') === 'dashboard' ? ROOT . '#loans' : url('item', ['id' => $id]) . '#lending');
    }
}

// Favourite (any user who can see the item)
if (is_post() && ($_POST['action'] ?? '') === 'fav_toggle') {
    flash(fav_toggle('item', $id) ? t('Added to your favourites: it is shown on the dashboard.') : t('Removed from your favourites.'));
    redirect(url('item', ['id' => $id]));
}

// Add to a packing list (packing.php); "new" asks for the name of a new list there
if (is_post() && $canEdit && ($_POST['action'] ?? '') === 'packing_add') {
    require_once __DIR__ . '/lib/packing.php';
    if (($_POST['list_id'] ?? '') === 'new') {
        redirect(url('packing') . '?new_for=' . $id);
    }
    if ($pl = packing_list((int)($_POST['list_id'] ?? 0))) {
        packing_add((int)$pl['id'], $id);
        flash(t('Added to the packing list “{name}”.', ['name' => $pl['name']]));
    }
    redirect(url('item', ['id' => $id]));
}

// Missing: "Can't find it" marks the item, "Found it" (or moving / scanning it into a location) clears the mark
if (is_post() && $canEdit && in_array($_POST['action'] ?? '', ['missing_on', 'missing_off'], true)) {
    $before = item_snapshot($id);
    $on = $_POST['action'] === 'missing_on';
    q('UPDATE items SET missing_since = ?, missing_by = ? WHERE id = ?', [$on ? date('Y-m-d H:i:s') : null, $on ? (current_user()['id'] ?? null) : null, $id]);
    audit_item_update($id, $before);
    flash($on ? t('Marked as missing. Moving or scanning it into a location marks it as found.') : t('Found again.'));
    redirect(($_POST['back'] ?? '') === 'dashboard' ? ROOT . '#missing' : url('item', ['id' => $id]));
}

// Guest page (guest.php): a public read-only page by a secret link; create / renew / remove it, edit the guest text
if (is_post() && $canEdit && in_array($_POST['action'] ?? '', ['guest_on', 'guest_new', 'guest_off', 'guest_text'], true)) {
    $action = $_POST['action'];
    if ($action === 'guest_text') {
        $text = mb_substr(trim((string)($_POST['guest_text'] ?? '')), 0, 20000);
        q("UPDATE items SET guest_text = ?, updated_at = datetime('now', 'localtime') WHERE id = ?", [$text !== '' ? $text : null, $id]);
        audit('update', 'item', $id, $item['name'], ['Guest text' => [journal_short((string)$item['guest_text']), journal_short($text)]], item_collection_id($item));
        flash(t('Guest text saved.'));
    } else {
        if ($action !== 'guest_off' && !$canGuest) {
            flash(t('Guest pages are switched off for this item category.'), 'error');
            redirect(url('item', ['id' => $id]) . '#guest');
        }
        $token = $action === 'guest_off' ? null : bin2hex(random_bytes(16));
        q('UPDATE items SET guest_token = ? WHERE id = ?', [$token, $id]);
        audit('update', 'item', $id, $item['name'], ['Guest page' => [$item['guest_token'] ? 'on' : 'off', $token ? ($item['guest_token'] ? 'new link' : 'on') : 'off']], item_collection_id($item));
        flash($token ? t('Guest page is on. Anyone with the link or its QR code can see it.') : t('Guest page turned off.'));
    }
    redirect(url('item', ['id' => $id]) . '#guest');
}

// Journal (lib/journal.php), person in charge (lib/people.php), retire / bring back; all written to the item's history
$journalErrors = $retireErrors = [];
if (is_post() && $canEdit && in_array($_POST['action'] ?? '', ['journal_add', 'journal_delete', 'charge_set', 'retire', 'unretire'], true)) {
    $action = $_POST['action'];
    if ($action === 'journal_add' && !$canJournal) {
        flash(t('The journal is switched off for this item category.'), 'error');
        redirect(url('item', ['id' => $id]));
    }
    if ($action === 'journal_add') {
        $text = trim((string)($_POST['text'] ?? ''));
        $date = trim((string)($_POST['entry_date'] ?? '')) ?: date('Y-m-d');
        if ($text === '') {
            $journalErrors[] = t('Write what happened.');
        } elseif (mb_strlen($text) > 5000) {
            $journalErrors[] = t('The entry is too long (at most 5000 characters).');
        }
        if (!valid_date($date)) {
            $journalErrors[] = t('The date is not a valid date.');
        }
        if (!$journalErrors) {
            q('INSERT INTO item_journal (item_id, entry_date, text, user_id) VALUES (?, ?, ?, ?)', [$id, $date, $text, current_user()['id'] ?? null]);
            audit('update', 'item', $id, $item['name'], ['Journal' => ['', $date . ': ' . journal_short($text)]], item_collection_id($item));
            flash(t('Journal entry added.'));
            redirect(url('item', ['id' => $id]) . '#journal');
        }
    } elseif ($action === 'journal_delete') {
        $entry = q('SELECT * FROM item_journal WHERE id = ? AND item_id = ?', [(int)($_POST['entry_id'] ?? 0), $id])->fetch();
        if ($entry) {
            q('DELETE FROM item_journal WHERE id = ?', [(int)$entry['id']]);
            audit('update', 'item', $id, $item['name'], ['Journal' => ['removed: ' . $entry['entry_date'] . ': ' . journal_short($entry['text']), '']], item_collection_id($item));
            flash(t('Journal entry removed.'));
        }
        redirect(url('item', ['id' => $id]) . '#journal');
    } elseif ($action === 'charge_set') {
        $uid = (int)($_POST['owner_id'] ?? 0);
        if ($uid && !isset(people_all()[$uid])) {
            $uid = 0;
        }
        $before = item_snapshot($id);
        q("UPDATE items SET owner_id = ?, updated_at = datetime('now', 'localtime') WHERE id = ?", [$uid ?: null, $id]);
        audit_item_update($id, $before);
        flash($uid ? t('{name} is now in charge of this item.', ['name' => people_all()[$uid]['name']]) : t('The item has no own person in charge now.'));
        redirect(url('item', ['id' => $id]));
    } elseif ($action === 'retire' && !item_retired($item) && $canRetire) {
        $how = (string)($_POST['retired_how'] ?? '');
        $date = trim((string)($_POST['retired_on'] ?? '')) ?: date('Y-m-d');
        $price = trim(str_replace(',', '.', (string)($_POST['retired_price'] ?? '')));
        if (!isset(RETIRE_HOW[$how])) {
            $retireErrors[] = t('Choose what happened to it.');
        }
        if (!valid_date($date) || $date > date('Y-m-d')) {
            $retireErrors[] = t('The date must be a valid date, not in the future.');
        }
        if ($price !== '' && (!is_numeric($price) || (float)$price < 0)) {
            $retireErrors[] = t('The price must be a number.');
        }
        if (!$retireErrors) {
            $before = item_snapshot($id);
            q("UPDATE items SET retired_on = ?, retired_how = ?, retired_note = ?, retired_price = ?, active = 0, updated_at = datetime('now', 'localtime') WHERE id = ?",
                [$date, $how, mb_substr(trim((string)($_POST['retired_note'] ?? '')), 0, 1000) ?: null, $price !== '' ? round((float)$price, 2) : null, $id]);
            audit_item_update($id, $before);
            flash(t('“{name}” is retired. It no longer shows in the lists; find it with the status filter “Retired”.', ['name' => $item['name']]));
            redirect(url('item', ['id' => $id]));
        }
    } elseif ($action === 'unretire' && item_retired($item)) {
        $before = item_snapshot($id);
        q("UPDATE items SET retired_on = NULL, retired_how = NULL, retired_note = NULL, retired_price = NULL, active = 1, updated_at = datetime('now', 'localtime') WHERE id = ?", [$id]);
        audit_item_update($id, $before);
        flash(t('“{name}” is back in use.', ['name' => $item['name']]));
        redirect(url('item', ['id' => $id]));
    }
}

$categoryId = $item['category_id'] !== null ? (int)$item['category_id'] : null;
$fields = custom_fields_for_item($categoryId, item_collection_id($item));
$values = q('SELECT field_id, value FROM item_field_values WHERE item_id = ?', [$id])->fetchAll(PDO::FETCH_KEY_PAIR);
$tags = item_tags($id);
$images = item_images($id);
$ancestors = item_ancestors($item['parent_id'] !== null ? (int)$item['parent_id'] : null); // items this one is part of, from the top
$children = q('SELECT * FROM items WHERE parent_id = ? ORDER BY name COLLATE NOCASE', [$id])->fetchAll();

layout_header($item['name'], 'items', array_column($ancestors, 'name'));
?>
<div class="page-head">
    <div>
        <p class="crumbs"><a href="<?= ROOT ?>items">Items</a><?php foreach ($ancestors as $a): ?> › <a href="<?= h(url('item', ['id' => (int)$a['id']])) ?>"><?= h($a['name']) ?></a><?php endforeach; ?></p>
        <h1><?= h($item['name']) ?><?php if (item_retired($item)): ?><?= retire_badge($item) ?><?php elseif (!$item['active']): ?> <span class="badge badge-inactive">Inactive</span><?php endif; ?><?= missing_badge($item) ?></h1>
    </div>
    <div class="actions">
        <?= fav_button('item', $id) ?>
        <?php if ($canEdit && !item_retired($item) && $item['missing_since']): // a missing item: "Found it" stays in sight ?>
            <form method="post" class="inline">
                <?= csrf_field() ?><input type="hidden" name="action" value="missing_off"><button class="btn btn-primary" type="submit">✓ Found it</button>
            </form>
        <?php endif; ?>
        <?php if ($canEdit): ?><a class="btn" href="<?= h(url('item_photos', ['id' => $id])) ?>">📷 <?= $images ? 'Edit photos' : 'Add photos' ?></a><?php endif; ?>
        <details class="dropdown">
            <summary class="btn">Advanced ▾</summary>
            <div class="dropdown-pop">
                <?php if ($canEdit && !item_retired($item) && !$item['missing_since']): ?>
                    <form method="post">
                        <?= csrf_field() ?><input type="hidden" name="action" value="missing_on">
                        <button type="submit" title="Mark as missing: it is not where it should be"><span class="menu-icon" aria-hidden="true">❓</span> Can't find it</button>
                    </form>
                <?php endif; ?>
                <a href="<?= h(url('labels', ['kind' => 'items', 'id' => $id])) ?>"><span class="menu-icon" aria-hidden="true">🏷️</span> QR label</a>
                <?php if ($canEdit): ?><a href="<?= h(url('item_merge', ['id' => $id])) ?>" title="Combine this item with a duplicate of it"><span class="menu-icon" aria-hidden="true">🔗</span> Merge…</a><?php endif; ?>
                <a href="<?= h(url('item_sheet', ['id' => $id])) ?>" title="One page with photos, all fields, journal and maintenance: print or save as PDF"><span class="menu-icon" aria-hidden="true">🖨</span> Item sheet</a>
            </div>
        </details>
        <?php if ($canEdit): ?>
            <?php if (new_item_collection()[0]): ?><a class="btn" href="<?= h(url('item_edit', ['clone' => $id])) ?>">Duplicate</a><?php endif; ?>
            <a class="btn btn-primary" href="<?= h(url('item_edit', ['id' => $id])) ?>" data-shortcut="e">Edit</a>
        <?php endif; ?>
    </div>
</div>

<div class="grid-2">
    <div class="card">
        <h2>Details</h2>
        <?php
        $dash = '<span class="muted">—</span>';
        $val = fn($v) => $v !== null && $v !== '' ? h((string)$v) : $dash;
        // one table row per standard field, in the order chosen in Admin → Item fields; a line title becomes a heading row
        $rows = [
            'name'           => ['Name', h($item['name'])],
            'code'           => ['ID', '<code class="code">' . h($item['code']) . '</code>'],
            'active'         => ['Status', $item['active'] ? 'Active' : '<span class="badge badge-inactive">Inactive</span>'],
            'brand'          => ['Brand', $val($item['brand'])],
            'model'          => ['Model', $val($item['model'])],
            'category'       => ['Category', $item['category_name'] ? '<a class="tag" href="' . h(url('items', [], ['category' => $categoryId])) . '">' . h($item['category_name']) . '</a>' : $dash],
            'type'           => ['Type', $item['type'] !== null && $item['type'] !== '' ? '<a href="' . h(item_type_url($item['type'])) . '">' . h($item['type']) . '</a>' : $dash],
            'location'       => ['Location', location_path($item['location_id'] !== null ? (int)$item['location_id'] : null)],
            'parent'         => ['Part of', $ancestors ? implode(' › ', array_map(fn($a) => '<a href="' . url('item', ['id' => (int)$a['id']]) . '">' . h($a['name']) . '</a>', $ancestors)) : $dash],
            'quantity'       => ['Quantity', $item['quantity'] !== null ? h(fmt_quantity_unit($item['quantity'], $item['unit'])) : $dash],
            'best_before'    => ['Best before', fmt_date($item['best_before']) . ($item['active'] ? date_validity_badge(best_before_field(), $item['best_before']) : '')],
            'insert_date'    => ['Insert date', fmt_date($item['insert_date'])],
            'buy_date'       => ['Purchase date', fmt_date($item['buy_date'])],
            'purchase_from'  => ['Purchased from', $val($item['purchase_from'])],
            'purchase_price' => ['Purchase price', $item['purchase_price'] !== null ? '<span class="nowrap">' . h(format_money((string)$item['purchase_price'])) . '</span>' : $dash],
            'collection'     => ['Collection', $item['collection_name'] ? '<a class="tag tag-col" href="' . h(url('items', [], ['use_collection' => (int)$item['collection_id']])) . '" title="Switch to this collection">' . h($item['collection_name']) . '</a>' : $dash],
            'tags'           => ['Tags', $tags ? tag_chips($tags) : $dash],
            'comment'        => ['Comment', $item['comment'] !== null && $item['comment'] !== '' ? nl2br(h($item['comment'])) : $dash],
        ];
        echo '<table class="table props-table"><tbody>';
        foreach (item_field_lines($kind) as $line) {
            $keys = array_values(array_filter($line['keys'], fn($k) => isset($rows[$k]) && $k !== 'name')); // the name is the page title
            if (!$keys) {
                continue;
            }
            if ($line['title'] !== '') {
                echo '<tr class="props-group"><th colspan="2">' . h($line['title']) . '</th></tr>';
            }
            foreach ($keys as $k) {
                echo '<tr><th scope="row">' . h($rows[$k][0]) . '</th><td>' . $rows[$k][1] . '</td></tr>';
            }
        }
        // person in charge: the item's own, else inherited from its location (lib/people.php)
        $charge = item_charge($item);
        echo '<tr><th scope="row">In charge</th><td>' . ($charge['user_id'] !== null
                ? h(people_all()[$charge['user_id']]['name']) . (is_int($charge['from'])
                    ? ' <span class="muted small">' . h(t('from location')) . ' <a href="' . h(url('locations', ['id' => $charge['from']])) . '">' . h(locations_all()[$charge['from']]['name'] ?? '?') . '</a></span>' : '')
                : $dash);
        if ($canEdit) {
            echo '<details class="charge-edit"><summary class="small">' . h(t('Change')) . '</summary><form method="post" class="inline-form">' . csrf_field()
                . '<input type="hidden" name="action" value="charge_set">'
                . charge_select('owner_id', $item['owner_id'] !== null ? (int)$item['owner_id'] : null, item_collection_id($item), t('Same as the location'))
                . '<button class="btn btn-sm" type="submit">' . h(t('Save')) . '</button></form>'
                . '<p class="muted small">' . h(t('Gets the date alerts and maintenance reminders of this item by mail.')) . '</p></details>';
        }
        echo '</td></tr>';
        if (item_retired($item)) {
            echo '<tr><th scope="row">Retired</th><td>' . h(retire_text($item))
                . ($item['retired_note'] !== null && $item['retired_note'] !== '' ? '<div class="muted small">' . nl2br(h($item['retired_note'])) . '</div>' : '') . '</td></tr>';
        }
        if ($item['updated_at']) {
            echo '<tr><th scope="row">Last updated</th><td class="muted">' . h($item['updated_at']) . '</td></tr>';
        }
        echo '</tbody></table>';
        ?>
        <?php $onList = $item['collection_id'] !== null && shopping_enabled() ? q('SELECT amount, unit FROM shopping_items WHERE item_id = ? AND done = 0', [$id])->fetch() : false;
        if ($canEdit && $item['collection_id'] !== null && (item_can_shop($item) || $onList)): // per category, Admin → Item categories ?>
            <div class="consume">
                <?php if (item_can_shop($item)): ?>
                <form method="post" action="<?= ROOT ?>shopping" class="inline-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="add_item">
                    <input type="hidden" name="item_id" value="<?= $id ?>">
                    <input type="hidden" name="back" value="item">
                    <label>Buy <input type="text" inputmode="decimal" name="amount" value="1" class="input-num" aria-label="Amount to buy"></label>
                    <input type="text" name="unit" list="shop-unit-list" value="<?= h(trim((string)$item['unit']) ?: 'pcs') ?>" placeholder="unit" maxlength="20" class="input-unit" aria-label="Unit">
                    <datalist id="shop-unit-list"><?php foreach (FOOD_UNITS as $u): ?><option value="<?= h($u) ?>"><?php endforeach; ?></datalist>
                    <button class="btn btn-sm" type="submit">Add to shopping list</button>
                </form>
                <?php endif; ?>
                <?php if ($onList): ?><span class="muted small">On the <a href="<?= ROOT ?>shopping">shopping list</a><?= $onList['amount'] !== null ? ': ' . h(fmt_quantity_unit($onList['amount'], $onList['unit'])) : '' ?></span><?php endif; ?>
            </div>
        <?php endif; ?>
        <?php if ($canEdit && !item_retired($item)): require_once __DIR__ . '/lib/packing.php';
            $onLists = q('SELECT p.id, p.name FROM packing_list_items x JOIN packing_lists p ON p.id = x.list_id WHERE x.item_id = ? ORDER BY p.name COLLATE NOCASE', [$id])->fetchAll();
            $otherLists = array_filter(packing_lists(), fn($l) => !in_array((int)$l['id'], array_map('intval', array_column($onLists, 'id')), true)); ?>
            <div class="consume">
                <form method="post" class="inline-form">
                    <?= csrf_field() ?><input type="hidden" name="action" value="packing_add">
                    <select name="list_id" aria-label="Packing list">
                        <?php foreach ($otherLists as $l): ?><option value="<?= (int)$l['id'] ?>"><?= h($l['name']) ?></option><?php endforeach; ?>
                        <option value="new">+ New list…</option>
                    </select>
                    <button class="btn btn-sm" type="submit">Add to packing list</button>
                </form>
                <?php if ($onLists): ?><span class="muted small">On <?= implode(', ', array_map(fn($l) => '<a href="' . h(url('packing', ['id' => (int)$l['id']])) . '">' . h($l['name']) . '</a>', $onLists)) ?></span><?php endif; ?>
            </div>
        <?php endif; ?>
        <?php if ($kind === 'food' && $canEdit && $item['active']): ?>
            <div class="consume">
                <form method="post" class="inline-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="use">
                    <label>Use <input type="number" name="amount" min="0" step="any" value="1" class="input-num" required aria-label="Amount used"></label>
                    <?php if (trim((string)$item['unit']) !== ''): ?><span class="muted"><?= h($item['unit']) ?></span><?php endif; ?>
                    <button class="btn btn-sm" type="submit">Use</button>
                </form>
                <form method="post" class="inline" data-confirm="Mark “<?= h($item['name']) ?>” as used up? It becomes inactive with quantity 0.">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="used_up">
                    <button class="btn btn-sm" type="submit">Used up</button>
                </form>
            </div>
        <?php endif; ?>
    </div>

    <div class="grid-col"><?php // right column: the photos (own card, when there are any) above the custom fields ?>
    <?php if ($images): ?>
        <div class="card">
            <h2>Photos <span class="count"><?= count($images) ?></span></h2>
            <?= photo_gallery($images, true) ?>
        </div>
    <?php endif; ?>
    <div class="card">
        <h2>Custom fields</h2>
        <?php if (!$fields): ?>
            <p class="muted">No custom fields for this item category.</p>
        <?php else: ?>
            <?php $dups = item_address_duplicates($id); ?>
            <dl class="props">
                <?php foreach ($fields as $f): ?>
                    <dt<?= ($f['comment'] ?? '') !== '' ? ' title="' . h($f['comment']) . '"' : '' ?>><?= h($f['name']) ?></dt>
                    <dd><?= field_display($f, $values[$f['id']] ?? null) ?><?= $item['active'] ? date_validity_badge($f, $values[$f['id']] ?? null) : '' ?>
                        <?php if (!empty($dups[$f['id']])): ?>
                            <span class="tag tag-sm tag-warn" title="The same address is saved on other items">⚠ also on
                                <?= implode(', ', array_map(fn($o) => '<a href="' . h(url('item', ['id' => (int)$o['id']])) . '">' . h($o['name']) . '</a>', $dups[$f['id']])) ?></span>
                        <?php endif; ?></dd>
                <?php endforeach; ?>
            </dl>
        <?php endif; ?>
    </div>
    </div>
</div>

<?php if ($children || ($canEdit && $canSub)): $subInfo = item_family_info($children); $subThumbs = item_first_images(array_column($children, 'id')); ?>
    <div class="card table-wrap" id="sub-items">
        <div class="card-head"><h2>Sub-items<?php if ($children): ?> <span class="count"><?= count($children) ?></span><?php endif; ?></h2>
            <?php if ($canEdit && $canSub): ?><a class="btn btn-sm" href="<?= h(url('item_edit', ['parent' => $id])) ?>">+ Add sub-item</a><?php endif; ?></div>
        <?php if (!$children): ?>
            <p class="muted">No sub-items. Sub-items are parts or contents of this item (e.g. the VMs of a server); they always share its location.</p>
        <?php else: ?>
            <table class="table">
                <thead><tr><th>Name</th><th>Type</th><th>Quantity</th></tr></thead>
                <tbody>
                <?php foreach ($children as $c): ?>
                    <tr>
                        <td class="name-cell">
                            <a class="thumb-link" href="<?= h(url('item', ['id' => (int)$c['id']])) ?>"><?= isset($subThumbs[$c['id']]) ? image_tag($subThumbs[$c['id']]) : '<span class="item-thumb item-thumb-empty"></span>' ?></a>
                            <div><a class="strong" href="<?= h(url('item', ['id' => (int)$c['id']])) ?>"><?= h($c['name']) ?></a> <code class="code code-sm"><?= h($c['code']) ?></code>
                                <?= item_family_hint(['parent_id' => null] + $c, $subInfo) ?></div></td>
                        <td><?= h((string)$c['type']) ?></td>
                        <td><?= h(fmt_quantity($c['quantity'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php
$tasks = maint_tasks($id);
$loans = loans_of_item($id);
$openLoan = $loans && $loans[0]['returned_on'] === null ? $loans[0] : null;
$taskForm = function (?array $t, string $action): string {
    // after a failed save the form shows what was typed (only the form that was sent)
    $posted = ($_POST['action'] ?? '') === $action && (int)($_POST['task_id'] ?? 0) === (int)($t['id'] ?? 0);
    $v = fn(string $k, $def = '') => h((string)($posted ? ($_POST[$k] ?? $def) : $def));
    $unit = $posted ? (string)($_POST['task_unit'] ?? 'month') : (string)($t['unit'] ?? 'month');
    $opts = '';
    foreach (MAINT_UNITS as $k => $label) {
        $opts .= '<option value="' . $k . '"' . ($unit === $k ? ' selected' : '') . '>' . h($label) . '</option>';
    }
    return '<form method="post" class="form maint-form">' . csrf_field()
        . '<input type="hidden" name="action" value="' . $action . '">' . ($t ? '<input type="hidden" name="task_id" value="' . (int)$t['id'] . '">' : '')
        . '<label>Task <input type="text" name="task_name" maxlength="120" required placeholder="e.g. Change the battery" value="' . $v('task_name', $t['name'] ?? '') . '"></label>'
        . '<div class="maint-row"><label>Every <input type="number" name="task_every" min="1" max="1000" required class="input-num" value="' . $v('task_every', $t['every'] ?? '12') . '"></label>'
        . '<label>&nbsp;<select name="task_unit">' . $opts . '</select></label></div>'
        . '<div class="maint-row"><label>Next due <input type="date" name="task_due" value="' . $v('task_due', $t['next_due'] ?? '') . '"></label>'
        . '<label>Warn <input type="number" name="task_warn" min="0" max="365" class="input-num" value="' . $v('task_warn', $t['warn_days'] ?? '7') . '"> days before</label></div>'
        . ($t ? '' : '<p class="muted small hint-under">Leave “Next due” empty for one interval from today.</p>')
        . '<div class="form-actions"><button class="btn btn-sm btn-primary" type="submit">' . ($t ? 'Save' : 'Add task') . '</button></div></form>';
};
?>
<?php $journal = journal_entries($id); ?>
<div class="grid-2 item-cards">
    <?php if ($canMaint || $tasks): ?>
    <div class="card" id="maintenance">
        <h2>Maintenance<?php if ($tasks): ?> <span class="count"><?= count($tasks) ?></span><?php endif; ?></h2>
        <?php $mc = maint_costs($id); if ($mc['count']): ?><p class="small">Maintenance costs so far: <strong><?= h(format_money((string)$mc['total'])) ?></strong> <span class="muted">(<?= $mc['count'] ?> entries)</span></p><?php endif; ?>
        <datalist id="maint-suppliers"><?php foreach (q('SELECT DISTINCT supplier FROM maintenance_log WHERE supplier IS NOT NULL ORDER BY supplier COLLATE NOCASE LIMIT 100')->fetchAll(PDO::FETCH_COLUMN) as $sup): ?><option value="<?= h($sup) ?>"><?php endforeach; ?></datalist>
        <?php foreach ($taskErrors as $e): ?><div class="alert alert-error"><?= h($e) ?></div><?php endforeach; ?>
        <?php if (!$tasks): ?>
            <p class="muted small">Recurring tasks such as changing the battery or cleaning a filter. Due tasks appear on the dashboard and in the date-alert mails.</p>
        <?php endif; ?>
        <?php foreach ($tasks as $t): $hist = maint_log((int)$t['id'], 5); ?>
            <div class="maint-task">
                <div class="maint-head">
                    <strong><?= h($t['name']) ?></strong> <span class="muted small"><?= h(maint_interval_text($t)) ?></span>
                </div>
                <div class="small">Next due <strong class="nowrap"><?= h($t['next_due']) ?></strong><?= maint_badge($t) ?>
                    <?php if ($t['last_done']): ?><span class="muted"> · last done <?= h($t['last_done']) ?></span><?php endif; ?></div>
                <?php if ($canEdit): ?>
                    <form method="post" class="inline-form maint-done">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="task_done">
                        <input type="hidden" name="task_id" value="<?= (int)$t['id'] ?>">
                        <input type="date" name="done_on" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" aria-label="Done on">
                        <input type="text" name="note" maxlength="500" placeholder="Note (optional)" aria-label="Note">
                        <input type="text" name="cost" inputmode="decimal" class="input-num" placeholder="Cost" aria-label="Cost (optional)" title="Cost (optional)">
                        <input type="text" name="supplier" maxlength="120" list="maint-suppliers" placeholder="Done by / supplier" aria-label="Done by / supplier (optional)">
                        <button class="btn btn-sm btn-primary" type="submit">✓ Done</button>
                    </form>
                <?php endif; ?>
                <?php if ($hist || $canEdit): ?>
                    <details class="maint-more"<?= ($_POST['action'] ?? '') === 'task_edit' && (int)($_POST['task_id'] ?? 0) === (int)$t['id'] ? ' open' : '' ?>>
                        <summary class="small">History<?= $canEdit ? ' &amp; edit' : '' ?></summary>
                        <?php if ($hist): ?>
                            <ul class="maint-log small">
                                <?php foreach ($hist as $l): ?>
                                    <li><?= h($l['done_on']) ?><?= $l['user_name'] ? ' · ' . h($l['user_name']) : '' ?><?= $l['note'] ? ' — ' . h($l['note']) : '' ?>
                                        <?= $l['cost'] !== null ? ' · <strong class="nowrap">' . h(format_money((string)$l['cost'])) . '</strong>' : '' ?><?= $l['supplier'] ? ' <span class="muted">(' . h($l['supplier']) . ')</span>' : '' ?></li>
                                <?php endforeach; ?>
                            </ul>
                        <?php else: ?><p class="muted small">Not done yet.</p><?php endif; ?>
                        <?php if ($canEdit): ?>
                            <?= $taskForm($t, 'task_edit') ?>
                            <form method="post" class="inline" data-confirm="Remove the task “<?= h($t['name']) ?>” and its history?">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="task_delete">
                                <input type="hidden" name="task_id" value="<?= (int)$t['id'] ?>">
                                <button class="btn btn-sm btn-ghost" type="submit">Remove task</button>
                            </form>
                        <?php endif; ?>
                    </details>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
        <?php if ($canEdit && $canMaint): ?>
            <details class="maint-add"<?= ($_POST['action'] ?? '') === 'task_add' ? ' open' : '' ?>>
                <summary class="btn btn-sm">+ Add maintenance task</summary>
                <?= $taskForm(null, 'task_add') ?>
            </details>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if ($canLend || $loans): ?>
    <div class="card" id="lending">
        <h2>Lending</h2>
        <?php foreach ($loanErrors as $e): ?><div class="alert alert-error"><?= h($e) ?></div><?php endforeach; ?>
        <?php if ($openLoan): ?>
            <p>Lent to <strong><?= h($openLoan['borrower']) ?></strong> since <?= h($openLoan['lent_on']) ?>
                <?php if ($openLoan['due_on']): ?><br><span class="small">Return by <strong><?= h($openLoan['due_on']) ?></strong><?= loan_badge($openLoan) ?></span><?php endif; ?></p>
            <?php if ($openLoan['note']): ?><p class="muted small"><?= nl2br(h($openLoan['note'])) ?></p><?php endif; ?>
            <?php if ($canEdit): ?>
                <form method="post" class="inline-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="loan_return">
                    <label class="small">Back on <input type="date" name="returned_on" value="<?= date('Y-m-d') ?>" min="<?= h($openLoan['lent_on']) ?>"></label>
                    <button class="btn btn-sm btn-primary" type="submit">✓ Returned</button>
                </form>
            <?php endif; ?>
        <?php else: ?>
            <p class="muted small">Not lent out.</p>
            <?php if ($canEdit && $canLend): $pv = fn(string $k, string $def = '') => h(($_POST['action'] ?? '') === 'loan_lend' ? (string)($_POST[$k] ?? $def) : $def); ?>
                <details class="maint-add"<?= $loanErrors ? ' open' : '' ?>>
                    <summary class="btn btn-sm">Lend…</summary>
                    <form method="post" class="form maint-form">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="loan_lend">
                        <label>Lent to <input type="text" name="borrower" list="borrower-list" maxlength="120" required autocomplete="off" value="<?= $pv('borrower') ?>"></label>
                        <datalist id="borrower-list"><?php foreach (loan_borrower_suggestions() as $b): ?><option value="<?= h($b) ?>"><?php endforeach; ?></datalist>
                        <div class="maint-row">
                            <label>Since <input type="date" name="lent_on" value="<?= $pv('lent_on', date('Y-m-d')) ?>"></label>
                            <label>Return by <input type="date" name="due_on" value="<?= $pv('due_on') ?>"></label>
                        </div>
                        <label>Note <input type="text" name="note" maxlength="500" value="<?= $pv('note') ?>" placeholder="optional"></label>
                        <div class="form-actions"><button class="btn btn-sm btn-primary" type="submit">Lend</button></div>
                    </form>
                </details>
            <?php endif; ?>
        <?php endif; ?>
        <?php $reservations = reservations_of_item($id); if ($reservations || ($canEdit && $canLend)): ?>
            <h3 class="small mt">Reservations</h3>
            <?php foreach ($resErrors as $e): ?><div class="alert alert-error"><?= h($e) ?></div><?php endforeach; ?>
            <?php if ($reservations): ?>
                <ul class="maint-log small">
                    <?php foreach ($reservations as $r): $now = $r['from_date'] <= date('Y-m-d'); ?>
                        <li><strong class="nowrap"><?= h(reservation_range($r)) ?></strong> · <?= h($r['who']) ?><?= $now ? ' <span class="badge badge-date-soon">' . h(t('now')) . '</span>' : '' ?><?= $r['note'] ? ' — ' . h($r['note']) : '' ?>
                            <?php if ($canEdit): ?>
                                <form method="post" class="inline" data-confirm="Remove this reservation?">
                                    <?= csrf_field() ?><input type="hidden" name="action" value="res_delete"><input type="hidden" name="res_id" value="<?= (int)$r['id'] ?>">
                                    <button class="btn-link" type="submit" title="Remove this reservation" aria-label="Remove this reservation">✕</button>
                                </form>
                            <?php endif; ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php else: ?><p class="muted small">No reservations.</p><?php endif; ?>
            <?php if ($canEdit && $canLend): $rv = fn(string $k, string $def = '') => h(($_POST['action'] ?? '') === 'res_add' ? (string)($_POST[$k] ?? $def) : $def); ?>
                <details class="maint-add"<?= $resErrors ? ' open' : '' ?>>
                    <summary class="btn btn-sm">Reserve…</summary>
                    <form method="post" class="form maint-form">
                        <?= csrf_field() ?><input type="hidden" name="action" value="res_add">
                        <label>For <input type="text" name="who" list="borrower-list" maxlength="120" required autocomplete="off" value="<?= $rv('who', user_display_name(current_user())) ?>"></label>
                        <div class="maint-row">
                            <label>From <input type="date" name="from_date" required min="<?= date('Y-m-d') ?>" value="<?= $rv('from_date', date('Y-m-d')) ?>"></label>
                            <label>To <input type="date" name="to_date" min="<?= date('Y-m-d') ?>" value="<?= $rv('to_date') ?>"></label>
                        </div>
                        <label>Note <input type="text" name="note" maxlength="500" value="<?= $rv('note') ?>" placeholder="optional"></label>
                        <div class="form-actions"><button class="btn btn-sm btn-primary" type="submit">Reserve</button></div>
                    </form>
                    <?php if ($openLoan): // else the Lend form has it ?><datalist id="borrower-list"><?php foreach (loan_borrower_suggestions() as $b): ?><option value="<?= h($b) ?>"><?php endforeach; ?></datalist><?php endif; ?>
                </details>
            <?php endif; ?>
        <?php endif; ?>
        <?php $past = array_values(array_filter($loans, fn($l) => $l['returned_on'] !== null)); if ($past): ?>
            <details class="maint-more">
                <summary class="small">Earlier loans (<?= count($past) ?>)</summary>
                <ul class="maint-log small">
                    <?php foreach ($past as $l): ?>
                        <li><?= h($l['borrower']) ?>: <?= h($l['lent_on']) ?> → <?= h($l['returned_on']) ?><?= $l['note'] ? ' — ' . h($l['note']) : '' ?></li>
                    <?php endforeach; ?>
                </ul>
            </details>
        <?php endif; ?>
    </div>
    <?php endif; ?>

<?php $jv = fn(string $k, string $def = '') => h(($_POST['action'] ?? '') === 'journal_add' ? (string)($_POST[$k] ?? $def) : $def); ?>
<?php if ($canJournal || $journal): // switched off per category (Admin → Item categories); existing entries stay visible ?>
<div class="card" id="journal">
    <h2>Journal<?php if ($journal): ?> <span class="count"><?= count($journal) ?></span><?php endif; ?></h2>
    <?php foreach ($journalErrors as $e): ?><div class="alert alert-error"><?= h($e) ?></div><?php endforeach; ?>
    <?php if ($canEdit && $canJournal): ?>
        <form method="post" class="form journal-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="journal_add">
            <textarea name="text" rows="2" maxlength="5000" required placeholder="What happened? e.g. Replaced the power supply, firmware 2.4 installed" aria-label="Journal entry"><?= $jv('text') ?></textarea>
            <div class="inline-form">
                <input type="date" name="entry_date" value="<?= $jv('entry_date', date('Y-m-d')) ?>" aria-label="Date">
                <button class="btn btn-sm btn-primary" type="submit">Add entry</button>
            </div>
        </form>
    <?php endif; ?>
    <?php if (!$journal): ?>
        <p class="muted small">Dated notes about this item: repairs, updates, settings, anything worth remembering.</p>
    <?php else: ?>
        <ol class="journal">
            <?php foreach ($journal as $j): ?>
                <li>
                    <div class="journal-head">
                        <strong class="nowrap"><?= h($j['entry_date']) ?></strong>
                        <?php if ($j['user_name']): ?><span class="muted small"><?= h($j['user_name']) ?></span><?php endif; ?>
                        <?php if ($canEdit): ?>
                            <form method="post" class="inline journal-del" data-confirm="Remove this journal entry?">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="journal_delete">
                                <input type="hidden" name="entry_id" value="<?= (int)$j['id'] ?>">
                                <button class="btn-link small" type="submit" title="Remove this entry" aria-label="Remove this entry">✕</button>
                            </form>
                        <?php endif; ?>
                    </div>
                    <div class="journal-text"><?= nl2br(h($j['text'])) ?></div>
                </li>
            <?php endforeach; ?>
        </ol>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php if ($canEdit && ($canRetire || item_retired($item))): ?>
    <div class="card" id="retire">
        <?php if (item_retired($item)): ?>
            <h2>Retired</h2>
            <p><?= h(retire_text($item)) ?></p>
            <?php if ($item['retired_note']): ?><p class="muted small"><?= nl2br(h($item['retired_note'])) ?></p><?php endif; ?>
            <form method="post" class="inline">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="unretire">
                <button class="btn btn-sm" type="submit">↻ Bring back into use</button>
            </form>
        <?php else: $rv = fn(string $k, string $def = '') => h(($_POST['action'] ?? '') === 'retire' ? (string)($_POST[$k] ?? $def) : $def); ?>
            <details class="maint-add"<?= $retireErrors ? ' open' : '' ?>>
                <summary class="btn btn-sm">Retire…</summary>
                <p class="muted small">Sold, given away, broken or recycled: the item leaves the lists, labels and alerts but keeps its page, history and journal.</p>
                <?php foreach ($retireErrors as $e): ?><div class="alert alert-error"><?= h($e) ?></div><?php endforeach; ?>
                <form method="post" class="form maint-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="retire">
                    <div class="maint-row">
                        <label>What happened <select name="retired_how" required>
                            <option value="">—</option>
                            <?php foreach (RETIRE_HOW as $k => $label): ?><option value="<?= $k ?>"<?= $rv('retired_how') === $k ? ' selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
                        </select></label>
                        <label>On <input type="date" name="retired_on" value="<?= $rv('retired_on', date('Y-m-d')) ?>" max="<?= date('Y-m-d') ?>"></label>
                    </div>
                    <label>Sale price <input type="text" inputmode="decimal" name="retired_price" class="input-num" value="<?= $rv('retired_price') ?>" placeholder="optional"></label>
                    <label>Note <input type="text" name="retired_note" maxlength="1000" value="<?= $rv('retired_note') ?>" placeholder="e.g. sold to a neighbour, broken display"></label>
                    <div class="form-actions"><button class="btn btn-sm btn-primary" type="submit">Retire</button></div>
                </form>
            </details>
        <?php endif; ?>
    </div>
<?php endif; ?>
</div>

<?php if ($canEdit && !item_retired($item) && ($canGuest || $item['guest_token'])): $guestUrl = $item['guest_token'] ? public_base_url() . 'guest?t=' . $item['guest_token'] : '';
    $guestFields = array_column(array_filter($fields, fn($f) => !empty($f['guest_visible'])), 'name'); ?>
    <details class="card plan-card" id="guest"<?= ($_GET['guest'] ?? '') !== '' ? ' open' : '' ?>>
        <summary class="plan-summary"><h2>Guest page</h2> <span class="muted small"><?= $guestUrl !== '' ? h(t('on')) : h(t('off')) ?></span></summary>
        <p class="muted small">A public page for people without an account, opened by a secret link or its QR code: the name, the photos,
            the text below and the custom fields marked for guests. No location, history or other items.</p>
        <p class="muted small"><?php if ($guestFields): ?><span>Fields shown to guests</span>: <?= h(implode(', ', $guestFields)) ?>. <?php endif; ?><span>Which custom fields are shown is set per field in Admin → Custom fields (“Show on guest pages”).</span></p>
        <?php if (!$canGuest): ?>
            <div class="alert alert-warning small">Guest pages are switched off for this item category, so this link does not work. Turn it off, or switch guest pages on in Admin → Item categories.</div>
        <?php endif; ?>
        <?php if ($guestUrl !== ''): ?>
            <div class="qr-card">
                <?= qr_tag($guestUrl) ?>
                <div>
                    <p class="small"><a href="<?= h($guestUrl) ?>" target="_blank" rel="noopener"><?= h($guestUrl) ?></a> <?= copy_button($guestUrl) ?></p>
                    <div class="form-actions">
                        <form method="post" class="inline" data-confirm="Make a new link? The old link and its printed QR code stop working.">
                            <?= csrf_field() ?><input type="hidden" name="action" value="guest_new"><button class="btn btn-sm" type="submit">New link</button>
                        </form>
                        <form method="post" class="inline" data-confirm="Turn the guest page off? The link stops working.">
                            <?= csrf_field() ?><input type="hidden" name="action" value="guest_off"><button class="btn btn-sm btn-ghost" type="submit">Turn off</button>
                        </form>
                    </div>
                </div>
            </div>
        <?php else: ?>
            <form method="post" class="inline">
                <?= csrf_field() ?><input type="hidden" name="action" value="guest_on">
                <button class="btn btn-sm btn-primary" type="submit">Create guest page</button>
            </form>
        <?php endif; ?>
        <form method="post" class="form guest-text-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="guest_text">
            <label>Text for guests <textarea name="guest_text" rows="5" maxlength="20000" placeholder="How to use it, where the manual is, the Wi-Fi password, who to call…"><?= h((string)$item['guest_text']) ?></textarea></label>
            <p class="muted small hint-under">Markdown: **bold**, *italic*, - lists, [link](https://…), # headings.</p>
            <div class="form-actions"><button class="btn btn-sm btn-primary" type="submit">Save text</button></div>
        </form>
    </details>
<?php endif; ?>

<?php if (!$images && $productPhoto !== ''): ?>
    <div class="card">
        <h2>Product photo</h2>
        <div class="ean-product">
            <a href="<?= h($productPhoto) ?>" target="_blank" rel="noopener noreferrer"><img src="<?= h($productPhoto) ?>" alt="Product photo" class="ean-image" referrerpolicy="no-referrer" loading="lazy"></a>
            <div>
                <p class="muted small">From <a href="<?= h($product['url']) ?>" target="_blank" rel="noopener noreferrer"><?= h($product['source']) ?></a>,
                    found by the item's barcode. It is loaded from there and not stored with the item.</p>
                <?php if ($canEdit): ?>
                    <form method="post">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="save_product_photo">
                        <button class="btn btn-sm" type="submit">Save as item photo</button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </div>
<?php endif; ?>

<?php
// History of this item (audit log), only for users with the audit right
$history = can_audit() ? q("SELECT a.*, u.username AS cur_username, u.display_name, u.email FROM audit_log a LEFT JOIN users u ON u.id = a.user_id
              WHERE a.entity = 'item' AND a.entity_id = ? ORDER BY a.id DESC LIMIT 20", [$id])->fetchAll() : [];
if ($history): ?>
    <div class="card">
        <div class="card-head"><h2>History</h2><a class="small" href="<?= h(url('admin/audit', ['entity' => 'item', 'id' => $id])) ?>">Full audit log →</a></div>
        <ul class="history">
            <?php foreach ($history as $hrow):
                $who = $hrow['user_id'] && $hrow['cur_username'] !== null
                    ? ['username' => $hrow['cur_username'], 'display_name' => $hrow['display_name'], 'email' => $hrow['email']]
                    : ['username' => (string)$hrow['username'], 'display_name' => $hrow['username'], 'email' => null]; ?>
                <li>
                    <?= user_avatar($who, 24) ?>
                    <div>
                        <strong><?= h(user_display_name($who)) ?></strong>
                        <span class="audit-action audit-<?= h($hrow['action']) ?>"><?= h(AUDIT_ACTIONS[$hrow['action']] ?? $hrow['action']) ?></span>
                        <span class="muted small"><?= h(substr($hrow['created_at'], 0, 16)) ?></span>
                        <?php if ($hrow['action'] === 'update' && ($sum = audit_summary($hrow['changes'], 4)) !== ''): ?><div class="small muted"><?= h($sum) ?></div><?php endif; ?>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>


<div class="card qr-card">
    <?= qr_tag(item_qr($item)) ?>
    <div>
        <h2>QR code</h2>
        <p class="muted small">Scan<?= label_qr_mode('items') === 'code' ? ' with the PolStock scanner (<code>' . h(item_qr_code($item['code'])) . '</code>)' : '' ?> to open this item: <br><a href="<?= h(item_url($item['code'])) ?>"><?= h(item_url($item['code'])) ?></a></p>
    </div>
</div>


<?php layout_footer();
