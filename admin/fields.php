<?php
require __DIR__ . '/../lib/bootstrap.php';
require_admin();

$categories = item_categories_all();
$categoryIds = array_map(fn($t) => (int)$t['id'], $categories);
$collections = collections_all();
$collectionIds = array_map(fn($c) => (int)$c['id'], $collections);
$errors = [];
$form = [
    'id' => 0, 'name' => '', 'field_type' => 'text', 'options' => '', 'required' => 0, 'sort_order' => 0, 'validity' => 0, 'warn_days' => 30, 'default_value' => '', 'guest_visible' => 0, 'comment' => '', 'multiple' => 0,
    'item_category_id' => isset($_GET['category']) ? ((int)$_GET['category'] ?: null) : null,
    'collection_id' => null,
];

if (is_post()) {
    $action = $_POST['action'] ?? '';
    $id = (int)($_POST['id'] ?? 0);

    if ($action === 'delete') {
        $name = q('SELECT name FROM custom_fields WHERE id = ?', [$id])->fetchColumn();
        if ($name !== false) {
            audit_record_delete('custom_field', $id, $name);
            q('DELETE FROM custom_fields WHERE id = ?', [$id]);
            flash("Custom field “{$name}” deleted.");
        }
        redirect(url('admin/fields'));
    }

    if ($action === 'save') {
        $form = [
            'id'           => $id,
            'name'         => post_str('name'),
            'field_type'   => post_str('field_type'),
            'options'      => post_str('options'),
            'required'     => isset($_POST['required']) ? 1 : 0,
            'sort_order'   => (int)post_str('sort_order'),
            'item_category_id' => (int)post_str('item_category_id') ?: null,
            'collection_id' => (int)post_str('collection_id') ?: null,
            'validity'     => isset($_POST['validity']) ? 1 : 0,
            'warn_days'    => (int)post_str('warn_days'),
            'default_value' => post_str('default_value'),
            'guest_visible' => isset($_POST['guest_visible']) ? 1 : 0,
            'comment'      => mb_substr(post_str('comment'), 0, 1000),
            'multiple'     => isset($_POST['multiple']) ? 1 : 0,
        ];
        if ($form['name'] === '') {
            $errors[] = 'Name is required.';
        }
        if (!isset(FIELD_TYPES[$form['field_type']])) {
            $errors[] = 'Invalid field type.';
        }
        if ($form['item_category_id'] !== null && !in_array($form['item_category_id'], $categoryIds, true)) {
            $errors[] = 'Invalid item category.';
        }
        if ($form['item_category_id'] !== null) {
            $form['collection_id'] = null; // category fields apply in every collection
        } elseif ($form['collection_id'] !== null && !in_array($form['collection_id'], $collectionIds, true)) {
            $errors[] = 'Invalid collection.';
        }
        if ($form['field_type'] === 'select' && !field_options($form)) {
            $errors[] = 'A dropdown needs at least one option (one per line).';
        }
        if (!in_array($form['field_type'], FIELD_MULTI_TYPES, true)) {
            $form['multiple'] = 0;
        }
        if ($form['field_type'] === 'nic') {
            $form['default_value'] = ''; // a NIC has no default
        }
        if (in_array($form['field_type'], ['ip', 'nic'], true)) {
            $form['options'] = isset($_POST['ip_https']) ? 'https' : ''; // how the address link opens, see field_display()
        } elseif ($form['field_type'] !== 'select') {
            $form['options'] = '';
        }
        if ($form['field_type'] !== 'date') {
            $form['validity'] = 0;
        }
        // the default value must be valid for the field (stored normalized, e.g. a MAC address as AA:BB:…)
        if ($form['default_value'] !== '' && isset(FIELD_TYPES[$form['field_type']])) {
            [$dv, $dvErr] = field_validate(['name' => 'Default value', 'required' => 0, 'multiple' => 0] + $form, $form['default_value']);
            if ($dvErr) {
                $errors[] = $dvErr;
            }
            $form['default_value'] = $dv === null ? '' : (string)$dv;
        }
        if ($form['warn_days'] < 0 || $form['warn_days'] > 3650) {
            $errors[] = 'Warn days must be between 0 and 3650.';
        }

        // Existing values when the kind or "Multiple values" changes: a NIC is stored differently from the other kinds,
        // and a field can only go back to one value when no item has several
        $old = $id ? q('SELECT * FROM custom_fields WHERE id = ?', [$id])->fetch() : null;
        $convert = null;
        if ($old && !$errors) {
            $stored = q('SELECT item_id, value FROM item_field_values WHERE field_id = ? AND COALESCE(value, \'\') <> \'\'', [$id])->fetchAll(PDO::FETCH_KEY_PAIR);
            if ($stored && ($old['field_type'] === 'nic') !== ($form['field_type'] === 'nic')) {
                $errors[] = t('The kind cannot be changed to or from NIC while {n} item(s) have a value in this field.', ['n' => count($stored)]);
            } elseif ($stored && field_is_list($old) !== field_is_list($form) || (field_allows_many($old) && !field_allows_many($form))) {
                $tooMany = array_filter($stored, fn($v) => count(field_entries($old, $v)) > 1);
                if ($tooMany && !field_allows_many($form)) {
                    $errors[] = t('{n} item(s) have several values in this field: remove the extra values first, then switch off “Multiple values”.', ['n' => count($tooMany)]);
                } else {
                    $convert = $stored; // re-stored below in the new form (a list, or one plain value)
                }
            }
        }

        if (!$errors) {
            $data = [$form['name'], $form['field_type'], $form['options'] !== '' ? $form['options'] : null,
                     $form['required'], $form['sort_order'], $form['item_category_id'], $form['collection_id'], $form['validity'], $form['warn_days'],
                     $form['default_value'] !== '' ? $form['default_value'] : null, $form['guest_visible'], $form['comment'] !== '' ? $form['comment'] : null, $form['multiple']];
            $auditBefore = $id ? audit_snapshot('custom_field', $id) : [];
            if ($id) {
                q('UPDATE custom_fields SET name = ?, field_type = ?, options = ?, required = ?, sort_order = ?, item_category_id = ?, collection_id = ?, validity = ?, warn_days = ?, default_value = ?, guest_visible = ?, comment = ?, multiple = ? WHERE id = ?', [...$data, $id]);
            } else {
                q('INSERT INTO custom_fields (name, field_type, options, required, sort_order, item_category_id, collection_id, validity, warn_days, default_value, guest_visible, comment, multiple) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', $data);
            }
            foreach ($convert ?? [] as $itemId => $v) {
                $new = field_encode($form, field_entries($old, $v));
                q('UPDATE item_field_values SET value = ? WHERE item_id = ? AND field_id = ?', [$new, $itemId, $id]);
            }
            audit_record('custom_field', $id ?: (int)db()->lastInsertId(), $form['name'], $auditBefore);
            flash("Custom field “{$form['name']}” saved.");
            redirect(url('admin/fields'));
        }
    }
} elseif ($editId = (int)($_GET['edit'] ?? 0)) {
    $form = q('SELECT * FROM custom_fields WHERE id = ?', [$editId])->fetch() ?: $form;
}

$filterCategory = $_GET['category'] ?? '';
$fields = custom_fields_all();
if ($filterCategory !== '') {
    $fields = array_filter($fields, fn($f) => $filterCategory === 'all'
        ? $f['item_category_id'] === null
        : (int)$f['item_category_id'] === (int)$filterCategory);
}
$usage = q('SELECT field_id, COUNT(*) FROM item_field_values GROUP BY field_id')->fetchAll(PDO::FETCH_KEY_PAIR);

layout_header('Custom fields', 'admin-fields');
?>
<div class="page-head">
    <h1>Custom fields</h1>
    <form method="get" class="inline">
        <select name="category" onchange="this.form.submit()">
            <option value="">All fields</option>
            <option value="all"<?= $filterCategory === 'all' ? ' selected' : '' ?>>Global (all categories)</option>
            <?php foreach ($categories as $t): ?>
                <option value="<?= (int)$t['id'] ?>"<?= $filterCategory === (string)$t['id'] ? ' selected' : '' ?>><?= h($t['name']) ?></option>
            <?php endforeach; ?>
        </select>
    </form>
</div>

<div class="grid-side">
    <div class="card table-wrap">
        <?php if (!$fields): ?>
            <p class="muted">No custom fields<?= $filterCategory !== '' ? ' for this filter' : ' yet' ?>. Custom fields add extra properties to items — to every item, to the items of one collection, or only to items of one category.</p>
        <?php else: ?>
            <table class="table">
                <thead><tr><th>Name</th><th>Kind</th><th>Applies to</th><th>Order</th><th>Used</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($fields as $f): ?>
                    <tr>
                        <td><strong><?= h($f['name']) ?></strong><?= $f['required'] ? ' <span class="tag tag-sm">required</span>' : '' ?><?= !empty($f['guest_visible']) ? ' <span class="tag tag-sm" title="Shown on guest pages">guests</span>' : '' ?><?= field_allows_many($f) ? ' <span class="tag tag-sm" title="Items can have several values">multiple</span>' : '' ?><?= $f['field_type'] === 'date' && $f['validity'] ? ' <span class="tag tag-sm" title="Alert ' . (int)$f['warn_days'] . ' days before the date passes">validity check</span>' : '' ?>
                            <?php if ($f['field_type'] === 'select'): ?><div class="muted small"><?= h(implode(', ', field_options($f))) ?></div><?php endif; ?>
                            <?php if (($f['comment'] ?? '') !== ''): ?><div class="muted small field-comment"><?= nl2br(h($f['comment'])) ?></div><?php endif; ?></td>
                        <td><?= h(FIELD_TYPES[$f['field_type']] ?? $f['field_type']) ?></td>
                        <td><?= $f['item_category_id'] === null ? ($f['collection_name'] ? '<span class="muted">All categories in</span> <span class="tag tag-col">' . h($f['collection_name']) . '</span>' : '<span class="muted">All categories, all collections</span>') : '<span class="tag">' . h($f['category_name']) . '</span>' ?></td>
                        <td><?= (int)$f['sort_order'] ?></td>
                        <td><?= (int)($usage[$f['id']] ?? 0) ?></td>
                        <td class="row-actions">
                            <a class="btn btn-sm" href="<?= h(url('admin/fields', ['edit' => (int)$f['id']])) ?>">Edit</a>
                            <form method="post" class="inline" data-confirm="Delete field “<?= h($f['name']) ?>” and all its stored values?">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= (int)$f['id'] ?>">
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
        <h2><?= $form['id'] ? 'Edit custom field' : 'New custom field' ?></h2>
        <?php foreach ($errors as $e): ?><div class="alert alert-error"><?= h($e) ?></div><?php endforeach; ?>
        <form method="post" class="form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" value="<?= (int)$form['id'] ?>">
            <label>Name * <input type="text" name="name" value="<?= h($form['name']) ?>" required placeholder="e.g. Serial number"></label>
            <label>Kind
                <select name="field_type" id="field_type">
                    <?php foreach (FIELD_TYPES as $k => $label): ?>
                        <option value="<?= $k ?>"<?= $form['field_type'] === $k ? ' selected' : '' ?>><?= h($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <div id="multiple-wrap">
                <label class="check"><input type="checkbox" name="multiple" value="1"<?= !empty($form['multiple']) ? ' checked' : '' ?>> Multiple values</label>
                <p class="muted small hint-under">An item can have several values, e.g. several IP addresses: “+ Add” in the item form.</p>
            </div>
            <p class="muted small" id="nic-hint">A network interface: type (LAN / WLAN / VPN), IP address (empty = DHCP) and MAC address.
                Its addresses are listed on the Network page and checked for duplicates like those of IP and MAC fields.</p>
            <label id="options-wrap">Dropdown options (one per line)
                <textarea name="options" rows="4"><?= h($form['options']) ?></textarea>
            </label>
            <div id="ip-wrap">
                <label class="check"><input type="checkbox" name="ip_https" value="1"<?= in_array($form['field_type'], ['ip', 'nic'], true) && trim((string)$form['options']) === 'https' ? ' checked' : '' ?>> Open the address with https://</label>
                <p class="muted small hint-under">Clicking an address on the item page opens the device's web page; tick this for devices that only answer on https.</p>
            </div>
            <label>Applies to
                <select name="item_category_id" id="item_category_id">
                    <option value="">All item categories</option>
                    <?php foreach ($categories as $t): ?>
                        <option value="<?= (int)$t['id'] ?>"<?= (int)$form['item_category_id'] === (int)$t['id'] ? ' selected' : '' ?>><?= h($t['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label id="collection-wrap">Collection
                <select name="collection_id">
                    <option value="">All collections</option>
                    <?php foreach ($collections as $c): ?>
                        <option value="<?= (int)$c['id'] ?>"<?= (int)($form['collection_id'] ?? 0) === (int)$c['id'] ? ' selected' : '' ?>><?= h($c['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <span class="muted small">Fields for all categories can be limited to one collection; category fields apply in every collection.</span>
            </label>
            <label id="default-wrap">Default value <input type="text" name="default_value" value="<?= h((string)($form['default_value'] ?? '')) ?>" maxlength="500" placeholder="empty = none">
                <span class="muted small">Pre-filled on new items (not on duplicates). Yes / No: <code>1</code> or <code>0</code>; dropdown: one of its options.</span></label>
            <label>Comment <textarea name="comment" rows="2" maxlength="1000" placeholder="e.g. Printed on the type plate under the device"><?= h((string)($form['comment'] ?? '')) ?></textarea>
                <span class="muted small">Shown as a hint under the field when an item is edited.</span></label>
            <label>Sort order <input type="number" name="sort_order" value="<?= (int)$form['sort_order'] ?>"></label>
            <label class="check"><input type="checkbox" name="required" value="1"<?= $form['required'] ? ' checked' : '' ?>> Required</label>
            <label class="check"><input type="checkbox" name="guest_visible" value="1"<?= !empty($form['guest_visible']) ? ' checked' : '' ?>> Show on guest pages</label>
            <p class="muted small hint-under">Items with a guest page (item page → Guest page) show this field to everyone who has the link.</p>
            <div id="validity-wrap">
                <label class="check"><input type="checkbox" name="validity" value="1"<?= $form['validity'] ? ' checked' : '' ?>> Check validity (expiry date)</label>
                <p class="muted small hint-under">The date is the last valid day, e.g. a warranty or inspection date. Expired and soon expiring dates
                    are marked on the item and the dashboard and sent by mail (<a href="<?= ROOT ?>admin/alerts">Date alerts</a>).</p>
                <label>Warn days before <input type="number" name="warn_days" min="0" max="3650" value="<?= (int)$form['warn_days'] ?>"></label>
            </div>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit">Save</button>
                <?php if ($form['id']): ?><a class="btn btn-ghost" href="<?= ROOT ?>admin/fields">Cancel</a><?php endif; ?>
            </div>
        </form>
    </div>
</div>
<script>
    (function () {
        const sel = document.getElementById('field_type'), wrap = document.getElementById('options-wrap');
        const validity = document.getElementById('validity-wrap');
        const ipWrap = document.getElementById('ip-wrap');
        const multi = document.getElementById('multiple-wrap'), nicHint = document.getElementById('nic-hint'), defaultWrap = document.getElementById('default-wrap');
        const multiKinds = <?= json_encode(FIELD_MULTI_TYPES) ?>;
        const sync = () => { wrap.hidden = sel.value !== 'select'; validity.hidden = sel.value !== 'date'; ipWrap.hidden = sel.value !== 'ip' && sel.value !== 'nic';
            multi.hidden = !multiKinds.includes(sel.value); nicHint.hidden = sel.value !== 'nic'; defaultWrap.hidden = sel.value === 'nic';
            collectionWrap.hidden = category.value !== ''; };
        const category = document.getElementById('item_category_id'), collectionWrap = document.getElementById('collection-wrap');
        sel.addEventListener('change', sync);
        category.addEventListener('change', sync);
        sync();
    })();
</script>
<?php layout_footer();
