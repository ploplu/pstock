<?php
require __DIR__ . '/lib/bootstrap.php';

// Bulk edit: apply values to many items at once. Reached from the item list (step "select"),
// the form posts back to itself (step "apply"). Only ticked fields are changed.

if (!is_post()) {
    redirect(url('items'));
}
if (!can_edit_anything()) {
    forbidden('You have read-only access.');
}

$filterQs = (string)($_POST['filter'] ?? '');
parse_str($filterQs, $filterArr);
$back = url('items') . ($filterQs !== '' ? '?' . $filterQs : '');

// ---- Which items? ----
if (($_POST['all'] ?? '0') === '1') {
    [$whereSql, $params] = item_filter_sql(item_filter_input($filterArr));
    $ids = q("SELECT i.id FROM items i $whereSql", $params)->fetchAll(PDO::FETCH_COLUMN);
} elseif (isset($_POST['ids_csv'])) {
    $ids = explode(',', (string)$_POST['ids_csv']);
} else {
    $ids = (array)($_POST['ids'] ?? []);
}
$ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
$rows = $ids ? q('SELECT id, name, collection_id, category_id, comment, parent_id FROM items WHERE id IN (' . implode(',', $ids) . ') ORDER BY name COLLATE NOCASE')->fetchAll() : [];
$items = array_values(array_filter($rows, fn($r) => can_edit_collection(item_collection_id($r))));
$readOnly = count($rows) - count($items);
if (!$items) {
    flash($rows ? 'You cannot edit any of the selected items.' : 'No items selected.', 'error');
    redirect($back);
}

$categories = item_categories_all();
$categoryIds = array_map(fn($t) => (int)$t['id'], $categories);
$editableCols = array_values(array_filter(collections_all(), fn($c) => can_edit_collection((int)$c['id'])));
$fields = custom_fields_all();
$fieldsById = array_column($fields, null, 'id');

$change = (array)($_POST['change'] ?? []);
$on = fn(string $k): bool => !empty($change[$k]);
$val = fn(string $k): string => post_str($k);
$errors = [];

// ---- Bulk delete: confirmation page, then delete ----
if (($_POST['step'] ?? '') === 'delete') {
    $delIds = array_map(fn($r) => (int)$r['id'], $items);
    $pdo = db();
    $pdo->beginTransaction();
    trash_items($delIds, 'bulk delete'); // into the recycle bin (lib/trash.php); their sub-items become top-level items
    $pdo->commit();
    flash(count($delIds) . ' item(s) moved to the recycle bin (restorable for ' . TRASH_DAYS . ' days).' . ($readOnly ? " $readOnly item(s) in view-only collections were kept." : ''));
    redirect($back);
}
if (($_POST['bulk_action'] ?? '') === 'delete') {
    $photoCount = (int)q('SELECT COUNT(*) FROM item_images WHERE item_id IN (' . implode(',', array_column($items, 'id')) . ')')->fetchColumn();
    layout_header('Delete ' . count($items) . ' items', 'items');
    ?>
    <div class="page-head">
        <div>
            <p class="crumbs"><a href="<?= h($back) ?>">Items</a></p>
            <h1>Delete <?= count($items) ?> item(s)?</h1>
        </div>
    </div>
    <?php if ($readOnly): ?>
        <div class="alert alert-warning"><?= $readOnly ?> selected item(s) belong to collections you can only view and will be kept.</div>
    <?php endif; ?>
    <div class="alert alert-error">
        This moves <?= count($items) ?> item(s) with their custom field values, tags<?= $photoCount ? " and $photoCount photo(s)" : '' ?> to the <strong>recycle bin</strong>. They can be restored there for <?= TRASH_DAYS ?> days, then they are deleted for good.
    </div>
    <div class="card">
        <details<?= count($items) <= 20 ? ' open' : '' ?>>
            <summary><strong><?= count($items) ?> item(s) to delete</strong></summary>
            <ul class="bulk-names small">
                <?php foreach (array_slice($items, 0, 300) as $it): ?><li><a href="<?= h(url('item', ['id' => (int)$it['id']])) ?>" target="_blank"><?= h($it['name']) ?></a></li><?php endforeach; ?>
                <?php if (count($items) > 300): ?><li class="muted">… and <?= count($items) - 300 ?> more</li><?php endif; ?>
            </ul>
        </details>
    </div>
    <form method="post" class="form-actions">
        <?= csrf_field() ?>
        <input type="hidden" name="step" value="delete">
        <input type="hidden" name="ids_csv" value="<?= h(implode(',', array_column($items, 'id'))) ?>">
        <input type="hidden" name="filter" value="<?= h($filterQs) ?>">
        <label class="check confirm-check"><input type="checkbox" required> Yes, delete these <?= count($items) ?> item(s)</label>
        <button class="btn btn-danger btn-solid" type="submit">Delete <?= count($items) ?> item(s)</button>
        <a class="btn btn-ghost" href="<?= h($back) ?>">Cancel</a>
    </form>
    <?php
    layout_footer();
    exit;
}

// ---- Apply ----
if (($_POST['step'] ?? '') === 'apply') {
    $set = [];      // column => value for the UPDATE
    // Collection kinds of the items after the change (a collection change counts): food allows quantities below 1
    $targetCid = $on('collection_id') ? ((int)$val('collection_id') ?: null) : false;
    $kinds = array_values(array_unique(array_map(fn($it) => collection_kind($targetCid !== false ? $targetCid : item_collection_id($it)), $items)));
    $foodOnly = $kinds === ['food'];
    if ($on('name')) {
        if ($val('name') === '') {
            $errors[] = 'Name cannot be empty.';
        }
        $set['name'] = mb_substr($val('name'), 0, 255);
    }
    if ($on('active')) {
        $set['active'] = $val('active') === '0' ? 0 : 1;
    }
    if ($on('brand')) {
        $set['brand'] = $val('brand') !== '' ? $val('brand') : null;
    }
    if ($on('model')) {
        $set['model'] = $val('model') !== '' ? $val('model') : null;
    }
    if ($on('type')) {
        $set['type'] = item_type_normalize($val('type'));
    }
    if ($on('quantity')) {
        $qRaw = str_replace(',', '.', $val('quantity'));
        if ($qRaw !== '' && (!is_numeric($qRaw) || (float)$qRaw < ($foodOnly ? 0 : 1))) {
            $errors[] = $foodOnly ? 'Quantity must be a number (0 or more).'
                : 'Quantity must be a number of at least 1' . (in_array('food', $kinds, true) ? ' (some items are not in a food collection)' : '') . '.';
        }
        $set['quantity'] = $qRaw !== '' ? (float)$qRaw : 1; // empty means 1
    }
    if ($on('unit')) {
        $unit = mb_substr($val('unit'), 0, 20);
        $set['unit'] = $unit !== '' ? $unit : null;
    }
    if ($on('purchase_from')) {
        $set['purchase_from'] = $val('purchase_from') !== '' ? $val('purchase_from') : null;
    }
    if ($on('purchase_price')) {
        $pRaw = $val('purchase_price');
        $pParsed = $pRaw !== '' ? money_parse($pRaw) : null;
        if ($pRaw !== '' && $pParsed === null) {
            $errors[] = 'Purchase price must be an amount, e.g. 129,90.';
        }
        $set['purchase_price'] = $pParsed !== null ? (float)$pParsed : null;
    }
    // The location is set per item: sub-items keep their parent's location
    $newLocation = null;
    if ($on('location_id')) {
        $newLocation = (int)$val('location_id');
        if (!isset(locations_all()[$newLocation])) {
            $errors[] = 'Please choose a location.';
        } elseif (!location_takes_items($newLocation)) {
            $errors[] = location_no_items_message($newLocation);
        }
    }
    // Part of another item (validated per item); empty = top-level
    $newParent = false; // false = unchanged, null = top-level, else the parent row
    if ($on('parent')) {
        $parentCode = $val('parent_code');
        $newParent = $parentCode !== '' ? item_by_code($parentCode) : null;
        if ($parentCode !== '' && !$newParent) {
            $errors[] = 'No item has the ID “' . $parentCode . '” (Part of).';
        }
    }
    $newCategory = false; // false = category unchanged
    if ($on('category_id')) {
        $newCategory = (int)$val('category_id') ?: null;
        if ($newCategory !== null && !in_array($newCategory, $categoryIds, true)) {
            $errors[] = 'Invalid item category.';
        }
        $set['category_id'] = $newCategory;
    }
    if ($on('collection_id')) {
        $cid = (int)$val('collection_id') ?: null;
        if (!can_edit_collection($cid) || ($cid === null && !is_admin())) {
            $errors[] = 'You cannot move items into that collection.';
        }
        $set['collection_id'] = $cid;
    }
    if ($on('insert_date')) {
        if (!valid_date($val('insert_date'))) {
            $errors[] = 'Insert date is not a valid date.';
        }
        $set['insert_date'] = $val('insert_date');
    }
    if ($on('buy_date')) {
        if ($val('buy_date') !== '' && !valid_date($val('buy_date'))) {
            $errors[] = 'Purchase date is not a valid date.';
        }
        $set['buy_date'] = $val('buy_date') !== '' ? $val('buy_date') : null;
    }
    if ($on('best_before')) {
        if ($val('best_before') !== '' && !valid_date($val('best_before'))) {
            $errors[] = 'Best before is not a valid date.';
        }
        $set['best_before'] = $val('best_before') !== '' ? $val('best_before') : null;
    }
    $commentMode = $on('comment') ? ($_POST['comment_mode'] ?? 'replace') : null;
    $tagMode = $on('tags') ? ($_POST['tag_mode'] ?? 'add') : null;
    $tagList = tags_parse($val('tags'));
    if ($tagMode && $tagMode !== 'replace' && !$tagList) {
        $errors[] = 'Enter the tags to add or remove.';
    }

    // Custom fields: validated like on the item form
    $cfPosted = (array)($_POST['cf'] ?? []);
    $cfChanges = []; // field id => value (null = clear)
    foreach ($fields as $f) {
        if (!$on('cf_' . $f['id'])) {
            continue;
        }
        $raw = $cfPosted[$f['id']] ?? '';
        if ($f['field_type'] === 'checkbox' && is_array($raw) && !field_is_list($f)) {
            $raw = end($raw);
        }
        [$v, $err] = field_validate(['required' => 0] + $f, $raw);
        if ($err) {
            $errors[] = $err;
        }
        $cfChanges[(int)$f['id']] = $v;
    }

    // Move a custom field's value to another field (e.g. MAC-LAN → MAC-WLAN); checked per item below
    $move = null;
    if ($on('cf_move')) {
        $from = $fieldsById[(int)$val('move_from')] ?? null;
        $to = $fieldsById[(int)$val('move_to')] ?? null;
        if (!$from || !$to) {
            $errors[] = 'Choose both fields for “Move a value”.';
        } elseif ($from['id'] === $to['id']) {
            $errors[] = '“Move a value” needs two different fields.';
        } elseif (isset($cfChanges[(int)$from['id']]) || isset($cfChanges[(int)$to['id']])) {
            $errors[] = 'A field can’t be set and moved at the same time: untick “' . $from['name'] . '” / “' . $to['name'] . '” or the move.';
        } else {
            $move = ['from' => $from, 'to' => $to, 'overwrite' => ($_POST['move_mode'] ?? 'skip') === 'overwrite'];
        }
    }
    $moveStats = ['moved' => 0, 'occupied' => 0, 'not_applicable' => 0, 'invalid' => []];

    // Add the same maintenance task to every selected item (lib/maintenance.php)
    $newTask = null;
    if ($on('task')) {
        [$newTask, $taskErrors] = maint_input($_POST);
        $errors = array_merge($errors, $taskErrors);
    }

    // Mandatory standard fields (Admin → Item fields) can't be emptied
    $emptied = [
        'brand'          => array_key_exists('brand', $set) && $set['brand'] === null,
        'model'          => array_key_exists('model', $set) && $set['model'] === null,
        'type'           => array_key_exists('type', $set) && $set['type'] === null,
        'category'       => array_key_exists('category_id', $set) && $set['category_id'] === null,
        'buy_date'       => array_key_exists('buy_date', $set) && $set['buy_date'] === null,
        'best_before'    => array_key_exists('best_before', $set) && $set['best_before'] === null,
        'purchase_from'  => array_key_exists('purchase_from', $set) && $set['purchase_from'] === null,
        'purchase_price' => array_key_exists('purchase_price', $set) && $set['purchase_price'] === null,
        'comment'        => $commentMode === 'clear' || ($commentMode === 'replace' && $val('comment') === ''),
        'tags'           => $tagMode === 'replace' && !$tagList,
    ];
    // mandatory in the layout of any of the items' collection kinds (Admin → Item fields)
    $requiredAny = fn(string $k): bool => (bool)array_filter($kinds, fn($kind) => item_field_required($k, $kind));
    if ($tagMode === 'remove' && $requiredAny('tags')) {
        foreach ($items as $it) {
            $left = array_filter(item_tags((int)$it['id']), fn($t) => !in_array(mb_strtolower($t), array_map('mb_strtolower', $tagList), true));
            if (!$left) {
                $emptied['tags'] = true;
                break;
            }
        }
    }
    foreach (ITEM_FIELDS_REQUIRABLE as $rk => $rlabel) {
        if ($emptied[$rk] && $requiredAny($rk)) {
            $errors[] = "“{$rlabel}” is mandatory and can't be emptied.";
        }
    }

    if (!$set && !$commentMode && !$tagMode && !$cfChanges && !$move && !$newTask && $newLocation === null && $newParent === false) {
        $errors[] = 'Tick at least one field to change.';
    }

    if (!$errors) {
        $pdo = db();
        $pdo->beginTransaction();
        $notApplicable = [];
        $parentSkipped = [];  // item name => why it can't be part of the chosen item
        $locationSkipped = 0; // sub-items keep their parent's location
        foreach ($items as $it) {
            $id = (int)$it['id'];
            $auditBefore = item_snapshot($id);
            $cols = $set;
            $parentId = $it['parent_id'] !== null ? (int)$it['parent_id'] : null;
            if ($newParent !== false) {
                $err = $newParent ? item_parent_error($id, $newParent, array_key_exists('collection_id', $set) ? $set['collection_id'] : item_collection_id($it)) : null;
                if ($err) {
                    $parentSkipped[$it['name']] = $err;
                } else {
                    $parentId = $newParent ? (int)$newParent['id'] : null;
                    $cols['parent_id'] = $parentId;
                    if ($newParent) {
                        $cols['location_id'] = q('SELECT location_id FROM items WHERE id = ?', [$parentId])->fetchColumn();
                    }
                }
            }
            if ($newLocation !== null && !array_key_exists('location_id', $cols)) {
                if ($parentId === null) {
                    $cols['location_id'] = $newLocation;
                } else {
                    $locationSkipped++;
                }
            }
            if ($commentMode === 'replace') {
                $cols['comment'] = $val('comment') !== '' ? $val('comment') : null;
            } elseif ($commentMode === 'append' && $val('comment') !== '') {
                $cols['comment'] = trim((string)$it['comment'] . "\n\n" . $val('comment'));
            } elseif ($commentMode === 'clear') {
                $cols['comment'] = null;
            }
            $sql = implode(', ', array_map(fn($c) => "$c = ?", array_keys($cols)));
            q('UPDATE items SET ' . ($sql !== '' ? $sql . ', ' : '') . "updated_at = datetime('now', 'localtime') WHERE id = ?", [...array_values($cols), $id]);

            $categoryId = $newCategory !== false ? $newCategory : ($it['category_id'] !== null ? (int)$it['category_id'] : null);
            $collectionId = array_key_exists('collection_id', $set) ? $set['collection_id'] : item_collection_id($it);
            if ($newCategory !== false || array_key_exists('collection_id', $set)) {
                // like the item form: values of fields that no longer apply to the new category / collection are removed
                q('DELETE FROM item_field_values WHERE item_id = ? AND field_id IN
                   (SELECT f.id FROM custom_fields f, items i WHERE i.id = ? AND NOT ' . custom_field_applies_sql() . ')', [$id, $id]);
            }
            foreach ($cfChanges as $fid => $v) {
                $f = $fieldsById[$fid];
                if (!custom_field_applies($f, $categoryId, $collectionId)) {
                    $notApplicable[$f['name']] = ($notApplicable[$f['name']] ?? 0) + 1;
                    continue;
                }
                if ($v === null) {
                    q('DELETE FROM item_field_values WHERE item_id = ? AND field_id = ?', [$id, $fid]);
                } else {
                    q('INSERT INTO item_field_values (item_id, field_id, value) VALUES (?, ?, ?)
                       ON CONFLICT(item_id, field_id) DO UPDATE SET value = excluded.value', [$id, $fid, $v]);
                }
            }

            if ($move) {
                $fromId = (int)$move['from']['id'];
                $toId = (int)$move['to']['id'];
                $src = (string)q('SELECT value FROM item_field_values WHERE item_id = ? AND field_id = ?', [$id, $fromId])->fetchColumn();
                $dst = (string)q('SELECT value FROM item_field_values WHERE item_id = ? AND field_id = ?', [$id, $toId])->fetchColumn();
                if ($src === '') {
                    // nothing to move
                } elseif (!custom_field_applies($move['to'], $categoryId, $collectionId)) {
                    $moveStats['not_applicable']++;
                } elseif ($dst !== '' && !$move['overwrite']) {
                    $moveStats['occupied']++;
                } else {
                    // checked like a typed value of the target field (e.g. a text value moved into a MAC field)
                    // a list or NIC as text ("a; b", "WLAN, 192.168.1.20, AA:…"), so it fits a field of another kind
                    [$v, $err] = field_validate(['required' => 0] + $move['to'], field_is_list($move['from']) || field_is_list($move['to']) ? field_text($move['from'], $src) : $src);
                    if ($err) {
                        $moveStats['invalid'][] = $it['name'];
                    } else {
                        if ($v === null) {
                            q('DELETE FROM item_field_values WHERE item_id = ? AND field_id = ?', [$id, $toId]);
                        } else {
                            q('INSERT INTO item_field_values (item_id, field_id, value) VALUES (?, ?, ?)
                               ON CONFLICT(item_id, field_id) DO UPDATE SET value = excluded.value', [$id, $toId, $v]);
                        }
                        q('DELETE FROM item_field_values WHERE item_id = ? AND field_id = ?', [$id, $fromId]);
                        $moveStats['moved']++;
                    }
                }
            }

            if ($tagMode) {
                $current = item_tags($id);
                $lower = fn(array $a) => array_map('mb_strtolower', $a);
                $new = match ($tagMode) {
                    'replace' => $tagList,
                    'remove'  => array_values(array_filter($current, fn($t) => !in_array(mb_strtolower($t), $lower($tagList), true))),
                    default   => array_merge($current, array_values(array_filter($tagList, fn($t) => !in_array(mb_strtolower($t), $lower($current), true)))),
                };
                tags_save($id, $new);
            }
            $after = item_snapshot($id);
            // moved into another category: its default maintenance tasks (lib/maintenance.php)
            if ($newCategory !== false && $newCategory !== null && (int)$it['category_id'] !== $newCategory && category_tasks_apply($id, $newCategory)) {
                $catTaskItems = ($catTaskItems ?? 0) + 1;
            }
            // not for items whose (new) category has maintenance switched off
            $catNow = $newCategory !== false ? $newCategory : ($it['category_id'] !== null ? (int)$it['category_id'] : null);
            if ($newTask && !category_feature($catNow, 'feat_maintenance')) {
                $taskSkipped = ($taskSkipped ?? 0) + 1;
            } elseif ($newTask) {
                $taskAdded = ($taskAdded ?? 0) + 1;
                q('INSERT INTO maintenance_tasks (item_id, name, every, unit, next_due, warn_days) VALUES (?, ?, ?, ?, ?, ?)',
                    [$id, $newTask['name'], $newTask['every'], $newTask['unit'], $newTask['next_due'], $newTask['warn_days']]);
                audit('update', 'item', $id, $after['Name'] ?? $it['name'], ['Maintenance' => ['', 'added: ' . $newTask['name'] . ' (' . maint_interval_text($newTask)
                    . ', next due ' . $newTask['next_due'] . ')'], 'Bulk' => ['', 'bulk edit of ' . count($items) . ' items']], item_collection_of($id));
            }
            if ($diff = audit_diff($auditBefore, $after)) {
                audit('update', 'item', $id, $after['Name'] ?? $it['name'], $diff + ['Bulk' => ['', 'bulk edit of ' . count($items) . ' items']], item_collection_of($id));
            }
            if (array_key_exists('location_id', $cols)) {
                item_sync_locations($id); // its sub-items follow
            }
        }
        if (array_key_exists('collection_id', $set)) {
            item_fix_collection_links(); // an item and its parent must be in the same collection
        }
        $pdo->commit();

        flash(count($items) . ' item(s) updated.');
        if ($parentSkipped) {
            flash(count($parentSkipped) . ' item(s) were not made part of “' . $newParent['name'] . '”: ' . implode(' ', array_unique($parentSkipped)), 'warning');
        }
        if ($locationSkipped) {
            flash("$locationSkipped sub-item(s) keep their parent's location.", 'warning');
        }
        foreach ($notApplicable as $fname => $n) {
            flash("“{$fname}” was not set on $n item(s) because it belongs to another item category or collection.", 'warning');
        }
        if ($newTask) {
            if (!empty($taskAdded)) {
                flash('Maintenance task “' . $newTask['name'] . '” added to ' . $taskAdded . ' item(s), next due ' . $newTask['next_due'] . '.');
            }
            if (!empty($taskSkipped)) {
                flash("$taskSkipped item(s) got no task: maintenance is switched off for their category.", 'warning');
            }
        }
        if (!empty($catTaskItems)) {
            flash("$catTaskItems item(s) got the default maintenance tasks of their new category.");
        }
        if ($move) {
            $fn = '“' . $move['from']['name'] . '” → “' . $move['to']['name'] . '”';
            flash("Moved $fn on {$moveStats['moved']} item(s).");
            if ($moveStats['occupied']) {
                flash("{$moveStats['occupied']} item(s) skipped: “{$move['to']['name']}” already had a value.", 'warning');
            }
            if ($moveStats['not_applicable']) {
                flash("{$moveStats['not_applicable']} item(s) skipped: “{$move['to']['name']}” belongs to another item category or collection.", 'warning');
            }
            if ($moveStats['invalid']) {
                flash(count($moveStats['invalid']) . " item(s) skipped because the value is not valid for “{$move['to']['name']}”: " . implode(', ', array_slice($moveStats['invalid'], 0, 10)) . (count($moveStats['invalid']) > 10 ? ', …' : '') . '.', 'warning');
            }
        }
        redirect($back);
    }
}

$sel = fn(string $k): string => $on($k) ? ' checked' : '';
$post = fn(string $k, string $default = ''): string => h(isset($_POST[$k]) && ($_POST['step'] ?? '') === 'apply' ? (string)$_POST[$k] : $default);

/** A bulk field row: "change" checkbox + input. */
function bulk_row(string $key, string $label, string $input, bool $checked): string
{
    return '<div class="bulk-field' . ($checked ? ' on' : '') . '">'
        . '<label class="check"><input type="checkbox" name="change[' . h($key) . ']" value="1"' . ($checked ? ' checked' : '') . '> ' . h($label) . '</label>'
        . '<div class="bulk-input">' . $input . '</div></div>';
}

layout_header('Edit ' . count($items) . ' items', 'items');
?>
<div class="page-head">
    <div>
        <p class="crumbs"><a href="<?= h($back) ?>">Items</a></p>
        <h1>Edit <?= count($items) ?> item(s)</h1>
        <p class="muted">Tick the fields to change: their value is applied to all selected items. Unticked fields stay as they are.</p>
    </div>
</div>

<?php if ($readOnly): ?>
    <div class="alert alert-warning"><?= $readOnly ?> selected item(s) belong to collections you can only view and will not be changed.</div>
<?php endif; ?>
<?php foreach ($errors as $e): ?><div class="alert alert-error"><?= h($e) ?></div><?php endforeach; ?>

<form method="post" class="form" id="bulk-edit">
    <?= csrf_field() ?>
    <input type="hidden" name="step" value="apply">
    <input type="hidden" name="ids_csv" value="<?= h(implode(',', array_column($items, 'id'))) ?>">
    <input type="hidden" name="filter" value="<?= h($filterQs) ?>">

    <div class="card">
        <details<?= count($items) <= 12 ? ' open' : '' ?>>
            <summary><strong><?= count($items) ?> selected item(s)</strong></summary>
            <ul class="bulk-names small">
                <?php foreach (array_slice($items, 0, 200) as $it): ?><li><a href="<?= h(url('item', ['id' => (int)$it['id']])) ?>" target="_blank"><?= h($it['name']) ?></a></li><?php endforeach; ?>
                <?php if (count($items) > 200): ?><li class="muted">… and <?= count($items) - 200 ?> more</li><?php endif; ?>
            </ul>
        </details>
    </div>

    <div class="card">
        <h2>Fields</h2>
        <?= bulk_row('name', 'Name', '<input type="text" name="name" value="' . $post('name') . '" maxlength="255">', $on('name')) ?>
        <?= bulk_row('active', 'Status', '<select name="active"><option value="1">Active</option><option value="0"' . (($_POST['active'] ?? '') === '0' ? ' selected' : '') . '>Inactive</option></select>', $on('active')) ?>
        <?= bulk_row('brand', 'Brand', '<input type="text" name="brand" value="' . $post('brand') . '" placeholder="empty = remove brand">', $on('brand')) ?>
        <?= bulk_row('model', 'Model', '<input type="text" name="model" value="' . $post('model') . '" placeholder="empty = remove model">', $on('model')) ?>
        <?= bulk_row('type', 'Type', '<input type="text" name="type" list="item-type-list" autocomplete="off" value="' . $post('type') . '" placeholder="empty = remove type">' . item_type_datalist(), $on('type')) ?>
        <?= bulk_row('quantity', 'Quantity', '<input type="number" name="quantity" min="0" step="any" class="input-num" value="' . $post('quantity') . '" placeholder="empty = 1">'
            . '<p class="muted small">At least 1; items in food collections can have any amount (0 or more).</p>', $on('quantity')) ?>
        <?= bulk_row('unit', 'Unit', '<input type="text" name="unit" list="unit-list" maxlength="20" class="input-unit" value="' . $post('unit') . '" placeholder="empty = remove">'
            . '<datalist id="unit-list">' . implode('', array_map(fn($u) => '<option value="' . h($u) . '">', FOOD_UNITS)) . '</datalist>'
            . '<p class="muted small">Shown after the quantity, e.g. kg or l (food collections).</p>', $on('unit')) ?>
        <?= bulk_row('purchase_from', 'Purchased from', '<input type="text" name="purchase_from" value="' . $post('purchase_from') . '" placeholder="empty = remove">', $on('purchase_from')) ?>
        <?= bulk_row('purchase_price', 'Purchase price', '<span class="money-input"><input type="text" inputmode="decimal" name="purchase_price" value="' . $post('purchase_price') . '" placeholder="empty = remove"><span class="money-symbol">' . h(site_currency()['symbol']) . '</span></span>', $on('purchase_price')) ?>
        <?= bulk_row('location_id', 'Location', '<select name="location_id"><option value="">— choose —</option>'
            . location_options(isset($_POST['location_id']) ? (int)$_POST['location_id'] : null, forItems: true) . '</select>'
            . '<p class="muted small">Sub-items keep the location of their parent; the sub-items of moved items move with them.</p>', $on('location_id')) ?>
        <?= bulk_row('parent', 'Part of', '<input type="text" name="parent_code" list="item-parent-list" autocomplete="off" value="' . $post('parent_code') . '" placeholder="ID of the parent item; empty = not part of an item">'
            . item_parent_datalist(false)
            . '<p class="muted small">The items get the location of the parent item.</p>', $on('parent')) ?>
        <?php
        $categoryOpts = '<option value="">— none —</option>';
        foreach ($categories as $t) {
            $categoryOpts .= '<option value="' . (int)$t['id'] . '"' . ((int)($_POST['category_id'] ?? 0) === (int)$t['id'] ? ' selected' : '') . '>' . h($t['name']) . '</option>';
        }
        echo bulk_row('category_id', 'Category', '<select name="category_id">' . $categoryOpts . '</select>'
            . '<p class="muted small">Custom field values that belong to another category are removed, like when editing a single item.</p>', $on('category_id'));

        if ($editableCols) {
            $colOpts = '';
            $selCol = (int)($_POST['collection_id'] ?? active_collection_id() ?? 0);
            foreach ($editableCols as $c) {
                $colOpts .= '<option value="' . (int)$c['id'] . '"' . ($selCol === (int)$c['id'] ? ' selected' : '') . '>' . h($c['name']) . '</option>';
            }
            if (is_admin()) {
                $colOpts .= '<option value=""' . (isset($_POST['collection_id']) && $_POST['collection_id'] === '' ? ' selected' : '') . '>— no collection —</option>';
            }
            echo bulk_row('collection_id', 'Collection', '<select name="collection_id">' . $colOpts . '</select>', $on('collection_id'));
        }
        ?>
        <?= bulk_row('insert_date', 'Insert date', '<input type="date" name="insert_date" value="' . $post('insert_date', date('Y-m-d')) . '">', $on('insert_date')) ?>
        <?= bulk_row('buy_date', 'Purchase date', '<input type="date" name="buy_date" value="' . $post('buy_date') . '"><p class="muted small">Leave empty to remove the purchase date.</p>', $on('buy_date')) ?>
        <?= bulk_row('best_before', 'Best before', '<input type="date" name="best_before" value="' . $post('best_before') . '"><p class="muted small">Leave empty to remove the best-before date.</p>', $on('best_before')) ?>
        <?php
        $cm = $_POST['comment_mode'] ?? 'append';
        echo bulk_row('comment', 'Comment', '<div class="bulk-mode">'
            . '<label class="check"><input type="radio" name="comment_mode" value="append"' . ($cm === 'append' ? ' checked' : '') . '> Add to the end</label>'
            . '<label class="check"><input type="radio" name="comment_mode" value="replace"' . ($cm === 'replace' ? ' checked' : '') . '> Replace</label>'
            . '<label class="check"><input type="radio" name="comment_mode" value="clear"' . ($cm === 'clear' ? ' checked' : '') . '> Remove</label></div>'
            . '<textarea name="comment" rows="3">' . $post('comment') . '</textarea>', $on('comment'));

        $tm = $_POST['tag_mode'] ?? 'add';
        $suggest = '';
        foreach (array_keys(tags_all()) as $t) {
            $suggest .= '<button type="button" class="tag tag-label" data-tag="' . h($t) . '">#' . h($t) . '</button>';
        }
        echo bulk_row('tags', 'Tags', '<div class="bulk-mode">'
            . '<label class="check"><input type="radio" name="tag_mode" value="add"' . ($tm === 'add' ? ' checked' : '') . '> Add</label>'
            . '<label class="check"><input type="radio" name="tag_mode" value="remove"' . ($tm === 'remove' ? ' checked' : '') . '> Remove</label>'
            . '<label class="check"><input type="radio" name="tag_mode" value="replace"' . ($tm === 'replace' ? ' checked' : '') . '> Replace all</label></div>'
            . '<input type="text" name="tags" id="bulk-tags" value="' . $post('tags') . '" placeholder="comma separated">'
            . ($suggest !== '' ? '<div class="tag-suggest mt-sm">' . $suggest . '</div>' : ''), $on('tags'));

        $tu = $_POST['task_unit'] ?? 'month';
        echo bulk_row('task', 'Add maintenance task', '<div class="maint-row">'
            . '<label>Task <input type="text" name="task_name" maxlength="120" value="' . $post('task_name') . '" placeholder="e.g. Change the battery"></label></div>'
            . '<div class="maint-row"><label>Every <input type="number" name="task_every" min="1" max="1000" class="input-num" value="' . $post('task_every', '12') . '"></label>'
            . '<label>&nbsp;<select name="task_unit">' . implode('', array_map(fn($k, $l) => '<option value="' . $k . '"' . ($tu === $k ? ' selected' : '') . '>' . h($l) . '</option>', array_keys(MAINT_UNITS), MAINT_UNITS)) . '</select></label>'
            . '<label>First due <input type="date" name="task_due" value="' . $post('task_due') . '"></label>'
            . '<label>Warn <input type="number" name="task_warn" min="0" max="365" class="input-num" value="' . $post('task_warn', '7') . '"> days</label></div>'
            . '<p class="muted small">Added to every selected item (e.g. all smoke detectors). Empty “First due” = one interval from today.</p>', $on('task'));
        ?>
    </div>

    <?php if ($fields): ?>
        <div class="card">
            <h2>Custom fields</h2>
            <p class="muted small">Fields of a specific category or collection are only set on items of that category or collection. An empty value removes the field's value.</p>
            <?php foreach ($fields as $f):
                $posted = isset($_POST['cf'][$f['id']]) && ($_POST['step'] ?? '') === 'apply' ? $_POST['cf'][$f['id']] : null;
                $input = str_replace(' required', '', field_input($f, field_is_list($f) || !is_array($posted) ? $posted : (string)end($posted)));
                $label = $f['name'] . ($f['category_name'] ? ' (' . $f['category_name'] . ')' : ($f['collection_name'] ? ' (' . $f['collection_name'] . ')' : ''));
                if (($f['comment'] ?? '') !== '') {
                    $input .= '<div class="muted small field-comment">' . nl2br(h($f['comment'])) . '</div>';
                }
                echo bulk_row('cf_' . $f['id'], $label, $input, $on('cf_' . $f['id']));
            endforeach;

            // Move a value from one custom field to another
            $fieldOpts = function (string $name) use ($fields): string {
                $out = '<select name="' . $name . '"><option value="">— field —</option>';
                foreach ($fields as $f) {
                    $label = $f['name'] . ($f['category_name'] ? ' (' . $f['category_name'] . ')' : ($f['collection_name'] ? ' (' . $f['collection_name'] . ')' : ''));
                    $out .= '<option value="' . (int)$f['id'] . '"' . ((int)($_POST[$name] ?? 0) === (int)$f['id'] ? ' selected' : '') . '>' . h($label) . '</option>';
                }
                return $out . '</select>';
            };
            $mm = $_POST['move_mode'] ?? 'skip';
            echo bulk_row('cf_move', 'Move a value', '<div class="bulk-move">From ' . $fieldOpts('move_from') . ' to ' . $fieldOpts('move_to') . '</div>'
                . '<div class="bulk-mode">'
                . '<label class="check"><input type="radio" name="move_mode" value="skip"' . ($mm !== 'overwrite' ? ' checked' : '') . '> Skip items where the target already has a value</label>'
                . '<label class="check"><input type="radio" name="move_mode" value="overwrite"' . ($mm === 'overwrite' ? ' checked' : '') . '> Overwrite</label></div>'
                . '<p class="muted small">The value is moved (the source field is emptied) and checked like a typed value of the target field.</p>', $on('cf_move'));
            ?>
        </div>
    <?php endif; ?>

    <div class="form-actions">
        <button class="btn btn-primary" type="submit" data-count="<?= count($items) ?>">Apply to <?= count($items) ?> item(s)</button>
        <a class="btn btn-ghost" href="<?= h($back) ?>">Cancel</a>
    </div>
</form>

<script>
    (function () {
        const form = document.getElementById('bulk-edit');
        // Editing a value ticks its "change" box; the row is highlighted while ticked
        form.querySelectorAll('.bulk-field').forEach(row => {
            const cb = row.querySelector('input[name^="change["]');
            const sync = () => row.classList.toggle('on', cb.checked);
            cb.addEventListener('change', sync);
            row.querySelector('.bulk-input').addEventListener('input', () => { cb.checked = true; sync(); });
            row.querySelector('.bulk-input').addEventListener('change', () => { cb.checked = true; sync(); });
        });
        // Tag suggestions
        const tags = document.getElementById('bulk-tags');
        form.querySelectorAll('[data-tag]').forEach(b => b.addEventListener('click', () => {
            const list = tags.value.split(',').map(s => s.trim()).filter(Boolean);
            if (!list.some(t => t.toLowerCase() === b.dataset.tag.toLowerCase())) list.push(b.dataset.tag);
            tags.value = list.join(', ');
            tags.dispatchEvent(new Event('input', { bubbles: true }));
        }));
        form.addEventListener('submit', e => {
            const n = form.querySelectorAll('input[name^="change["]:checked').length;
            if (!n) { e.preventDefault(); alert('Tick at least one field to change.'); return; }
            if (!confirm('Change ' + n + ' field(s) on ' + form.querySelector('[data-count]').dataset.count + ' item(s)?')) e.preventDefault();
        });
    })();
</script>
<?php layout_footer();
