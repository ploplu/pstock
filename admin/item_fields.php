<?php
require __DIR__ . '/../lib/bootstrap.php';
require_admin();

// Layout of the standard item fields, separately for each collection kind (items, food): order on the item page and
// in the item form, the lines of the form, which fields are shown and which are mandatory.
// A field can start a new form line (optionally with a title, also a heading on the item page); the following fields share it.
// The custom fields are one block in this order (a line of their own); photos keep their own section.

$kind = isset(COLLECTION_KINDS[$_GET['kind'] ?? '']) ? $_GET['kind'] : 'items';
$kindLabel = COLLECTION_KINDS[$kind];
$key_ = fn(string $base): string => item_layout_key($base, $kind);
$here = fn(string $anchor = ''): string => url('admin/item_fields', $kind === 'items' ? [] : ['kind' => $kind]) . ($anchor !== '' ? '#' . $anchor : '');
$auditName = fn(string $what): string => $what . ($kind === 'items' ? '' : " ($kindLabel)");

$order = item_field_order($kind);
$starts = item_field_line_starts($kind);

/** Save the line starts (fields that start a line => title), keeping the order of the fields. */
function save_line_starts(array $starts, array $order, string $settingKey): void
{
    $sorted = [];
    foreach ($order as $k) {
        if (array_key_exists($k, $starts)) {
            $sorted[$k] = (string)$starts[$k];
        }
    }
    setting_set($settingKey, json_encode($sorted, JSON_UNESCAPED_UNICODE));
}

/** Readable layout for the audit log, e.g. "Name, ID | Purchase: Purchase date, Purchased from". */
function lines_text(array $starts, array $order): string
{
    $lines = [];
    foreach ($order as $i => $k) {
        if (item_field_starts_line($order, $i, $starts)) {
            $lines[] = ($k !== ITEM_LAYOUT_CUSTOM && ($starts[$k] ?? '') !== '' ? $starts[$k] . ': ' : '') . item_layout_label($k);
        } else {
            $lines[count($lines) - 1] .= ', ' . item_layout_label($k);
        }
    }
    return implode(' | ', $lines);
}

if (is_post()) {
    $action = $_POST['action'] ?? '';
    $key = (string)($_POST['key'] ?? '');
    $pos = array_search($key, $order, true);
    if (($action === 'up' || $action === 'down') && $pos !== false) {
        $swap = $action === 'up' ? $pos - 1 : $pos + 1;
        if (isset($order[$swap])) {
            // line boundaries stay in place: the two fields also swap their "starts a line" setting
            // (not with the custom fields: they are a line of their own, the boundaries move with them)
            $other = $order[$swap];
            $s = $starts;
            if ($key !== ITEM_LAYOUT_CUSTOM && $other !== ITEM_LAYOUT_CUSTOM) {
                unset($s[$key], $s[$other]);
                if (array_key_exists($key, $starts)) {
                    $s[$other] = $starts[$key];
                }
                if (array_key_exists($other, $starts)) {
                    $s[$key] = $starts[$other];
                }
            }
            [$order[$pos], $order[$swap]] = [$order[$swap], $order[$pos]];
            setting_set($key_('item_field_order'), json_encode($order));
            save_line_starts($s, $order, $key_('item_field_lines'));
            audit('setting', 'setting', null, $auditName('Item field order'), [item_layout_label($key) => ['', 'moved ' . $action]]);
        }
        redirect($here('f-' . $key));
    }
    // A field starts a new line or joins the previous one (the first field always starts a line)
    if ($action === 'line' && $pos !== false && $pos > 0 && $key !== ITEM_LAYOUT_CUSTOM && $order[$pos - 1] !== ITEM_LAYOUT_CUSTOM) {
        $s = $starts;
        if (!empty($_POST['on'])) {
            $s[$key] = $s[$key] ?? '';
        } else {
            unset($s[$key]);
        }
        audit_setting($auditName('Item field lines'), lines_text($starts, $order), lines_text($s, $order));
        save_line_starts($s, $order, $key_('item_field_lines'));
        redirect($here('f-' . $key));
    }
    // Title of the line a field starts ('' = no title)
    if ($action === 'line_title' && $pos !== false && $key !== ITEM_LAYOUT_CUSTOM && item_field_starts_line($order, $pos, $starts)) {
        $s = $starts;
        $s[$key] = mb_substr(post_str('title'), 0, 60);
        audit_setting($auditName('Item field lines'), lines_text($starts, $order), lines_text($s, $order));
        save_line_starts($s, $order, $key_('item_field_lines'));
        flash($s[$key] !== '' ? "Line title “{$s[$key]}” saved." : 'Line title removed.');
        redirect($here('f-' . $key));
    }
    // Default values of new items (all fields in one form)
    if ($action === 'defaults') {
        $in = (array)($_POST['def'] ?? []);
        $get = fn(string $k): string => is_string($in[$k] ?? null) ? trim($in[$k]) : '';
        $new = [];
        $bad = [];
        foreach ([...ITEM_FIELDS_DEFAULTABLE, 'unit'] as $k) {
            $v = $get($k);
            if ($v === '') {
                continue;
            }
            switch ($k) {
                case 'category':
                    $ok = (bool)q('SELECT 1 FROM item_categories WHERE id = ?', [(int)$v])->fetchColumn();
                    break;
                case 'location':
                    $ok = isset(locations_all()[(int)$v]);
                    break;
                case 'active':
                    $ok = in_array($v, ['1', '0'], true);
                    break;
                case 'buy_date':
                    $ok = $v === 'today';
                    break;
                case 'best_before':
                    $ok = ctype_digit($v) && (int)$v <= 3650;
                    break;
                case 'quantity':
                    $v = str_replace(',', '.', $v);
                    $ok = is_numeric($v) && (float)$v >= ($kind === 'food' ? 0 : 1);
                    break;
                case 'purchase_price':
                    $v = (string)money_parse($v);
                    $ok = $v !== '';
                    break;
                case 'type':
                    $v = (string)item_type_normalize($v);
                    $ok = $v !== '';
                    break;
                default:
                    $v = mb_substr($v, 0, $k === 'comment' ? 2000 : 200);
                    $ok = true;
            }
            if ($ok) {
                $new[$k] = $v;
            } else {
                $bad[] = $k === 'unit' ? 'Unit' : ITEM_FIELDS[$k];
            }
        }
        if ($bad) {
            flash('Invalid default value for: ' . implode(', ', $bad) . '. Nothing saved.', 'error');
            redirect($here('defaults'));
        }
        $old = item_field_defaults($kind);
        $text = fn(array $d) => implode(', ', array_map(fn($k, $v) => ($k === 'unit' ? 'Unit' : ITEM_FIELDS[$k]) . ' = ' . $v, array_keys($d), $d));
        audit_setting($auditName('Item field defaults'), $text($old), $text($new));
        setting_set($key_('item_field_defaults'), $new ? json_encode($new, JSON_UNESCAPED_UNICODE) : null);
        // a field that is hidden and mandatory without a default can't stay hidden
        $hidden = array_values(array_filter(ITEM_FIELDS_HIDEABLE, fn($k) => item_field_hidden($k, $kind)));
        $unhide = array_filter($hidden, fn($k) => item_field_required($k, $kind) && !isset($new[$k]) && in_array($k, ['name', 'location'], true));
        if ($unhide) {
            setting_set($key_('item_field_hidden'), json_encode(array_values(array_diff($hidden, $unhide))));
            flash('Shown again (mandatory, no default any more): ' . implode(', ', array_map(fn($k) => ITEM_FIELDS[$k], $unhide)) . '.', 'warning');
        }
        flash('Default values saved.');
        redirect($here('defaults'));
    }
    // Shown / hidden for one field (stored values of hidden fields are kept)
    if ($action === 'shown' && in_array($key, ITEM_FIELDS_HIDEABLE, true)) {
        if (empty($_POST['on']) && !item_field_can_hide($key, $kind)) {
            flash(ITEM_FIELDS[$key] . ' is mandatory: give it a default value first, then it can be hidden.', 'error');
            redirect($here('f-' . $key));
        }
        $hidden = array_values(array_filter(ITEM_FIELDS_HIDEABLE, fn($k) => item_field_hidden($k, $kind) && $k !== $key));
        if (empty($_POST['on'])) {
            $hidden[] = $key;
        }
        audit_setting($auditName('Shown: ' . ITEM_FIELDS[$key]), item_field_hidden($key, $kind) ? 'No' : 'Yes', !empty($_POST['on']) ? 'Yes' : 'No');
        setting_set($key_('item_field_hidden'), json_encode($hidden));
        flash(ITEM_FIELDS[$key] . (!empty($_POST['on']) ? ' is now shown' : ' is now hidden') . " in $kindLabel collections.");
        redirect($here('f-' . $key));
    }
    // Mandatory on/off for one field (name and location are always mandatory)
    if ($action === 'required' && isset(ITEM_FIELDS_REQUIRABLE[$key])) {
        if (!empty($_POST['on']) && item_field_hidden($key, $kind) && !isset(item_field_defaults($kind)[$key])) {
            flash(ITEM_FIELDS[$key] . ' is hidden: give it a default value first, or show it, then it can be mandatory.', 'error');
            redirect($here('f-' . $key));
        }
        $saved = json_decode((string)setting_get($key_('item_field_required'), ''), true);
        $list = array_values(array_diff(is_array($saved) ? $saved : [], [$key]));
        if (!empty($_POST['on'])) {
            $list[] = $key;
        }
        audit_setting($auditName('Mandatory: ' . ITEM_FIELDS_REQUIRABLE[$key]), item_field_required($key, $kind) ? 'Yes' : 'No', !empty($_POST['on']) ? 'Yes' : 'No'); // before saving: old value
        setting_set($key_('item_field_required'), $list ? json_encode($list) : null);
        flash(ITEM_FIELDS_REQUIRABLE[$key] . (!empty($_POST['on']) ? ' is now mandatory.' : ' is now optional.'));
        redirect($here('f-' . $key));
    }
    if ($action === 'reset') {
        setting_set($key_('item_field_order'), null);
        setting_set($key_('item_field_lines'), null);
        setting_set($key_('item_field_hidden'), null);
        audit('setting', 'setting', null, $auditName('Item field layout'), ['Layout' => ['', 'default order, lines and shown fields restored']]);
        flash('Default layout restored.');
        redirect($here());
    }
}

/** Input for the default value of a field (belongs to the form "defaults" below the table). */
function default_input(string $key, string $kind, array $defaults): string
{
    $v = $defaults[$key] ?? '';
    $attr = ' form="defaults" name="def[' . $key . ']"';
    $opt = fn(string $value, string $label, string $current) => '<option value="' . h($value) . '"' . ($value === $current ? ' selected' : '') . '>' . h($label) . '</option>';
    switch ($key) {
        case 'category':
            $o = $opt('', '—', $v);
            foreach (item_categories_all() as $t) {
                $o .= $opt((string)$t['id'], $t['name'], $v);
            }
            return '<select' . $attr . '>' . $o . '</select>';
        case 'location':
            return '<select' . $attr . '><option value="">—</option>' . location_options($v !== '' ? (int)$v : null, forItems: true) . '</select>';
        case 'active':
            return '<select' . $attr . '>' . $opt('', '—', $v) . $opt('1', 'Active', $v) . $opt('0', 'Inactive', $v) . '</select>';
        case 'buy_date':
            return '<select' . $attr . '>' . $opt('', '—', $v) . $opt('today', 'Today', $v) . '</select>';
        case 'best_before':
            return '<span class="def-days"><input type="number" min="0" max="3650"' . $attr . ' value="' . h($v) . '" class="input-num" placeholder="—"> days later</span>';
        case 'quantity':
            $q = '<input type="text" inputmode="decimal"' . $attr . ' value="' . h($v) . '" class="input-num" placeholder="1">';
            if ($kind === 'food') {
                $q .= ' <input type="text" form="defaults" name="def[unit]" value="' . h($defaults['unit'] ?? '') . '" list="unit-list" class="input-unit" placeholder="pcs" maxlength="20">';
            }
            return '<span class="def-days">' . $q . '</span>';
        case 'purchase_price':
            return '<input type="text" inputmode="decimal"' . $attr . ' value="' . h($v !== '' ? format_money($v) : '') . '" placeholder="—">';
        case 'type':
            return '<input type="text" list="item-type-list" autocomplete="off"' . $attr . ' value="' . h($v) . '" placeholder="—">';
        case 'tags':
            return '<input type="text"' . $attr . ' value="' . h($v) . '" placeholder="comma separated">';
        default:
            return '<input type="text"' . $attr . ' value="' . h($v) . '" maxlength="' . ($key === 'comment' ? 2000 : 200) . '" placeholder="—">';
    }
}

$defaults = item_field_defaults($kind);

$notes = [
    'name'        => 'is the page title on the item page',
    'collection'  => 'item page only (new items go into the active collection)',
    'quantity'    => $kind === 'food' ? 'with a unit (kg, l, pcs…); can be below 1' : 'at least 1',
    'best_before' => 'checked like a validity date (Date alerts)',
];

layout_header('Item fields', 'admin-item-fields');
?>
<div class="page-head">
    <div>
        <h1>Item fields</h1>
        <p class="muted">Order of the standard fields on the item page and in the item form, the lines of the form, and which fields are shown and mandatory.
            Collections of the kind <em>Items</em> and <em>Food</em> (set in <a href="<?= ROOT ?>admin/collections">Collections</a>) each have their own layout.
            Tick <strong>New line</strong> on a field to start a form line there; the fields below it share that line until the next new line.
            A line can get a title: the form shows it as a framed group (like “Purchase”), the item page as a heading in its table (one field per row).
            Hiding a field keeps its stored values; a mandatory field (and the name and location) can be hidden once it has a <a href="#defaults">default value</a>, which then fills it. Item-specific extra fields are managed under <a href="<?= ROOT ?>admin/fields">Custom fields</a>; move the row <em>Custom fields</em> to place them in the form.</p>
    </div>
    <form method="post" class="inline" data-confirm="Restore the default order, lines and shown fields for <?= h($kindLabel) ?> collections?">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="reset">
        <button class="btn" type="submit">Default layout</button>
    </form>
</div>

<nav class="seg" aria-label="Collection kind">
    <?php foreach (COLLECTION_KINDS as $k => $label): ?>
        <a href="<?= h(url('admin/item_fields', $k === 'items' ? [] : ['kind' => $k])) ?>" class="<?= $k === $kind ? 'active' : '' ?>"><?= h($label) ?> collections</a>
    <?php endforeach; ?>
</nav>

<div class="card table-wrap">
    <table class="table">
        <thead><tr><th>#</th><th>Field</th><th>Shown</th><th>Default for new items</th><th>Line</th><th>Mandatory</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($order as $i => $key): $startsLine = item_field_starts_line($order, $i, $starts); $hidden = item_field_hidden($key, $kind);
            $isCustom = $key === ITEM_LAYOUT_CUSTOM; $forced = $i === 0 || $isCustom || $order[$i - 1] === ITEM_LAYOUT_CUSTOM; ?>
            <tr id="f-<?= h($key) ?>" class="<?= $startsLine && $i > 0 ? 'line-start' : '' ?><?= $hidden ? ' is-inactive' : '' ?>">
                <td class="muted"><?= $i + 1 ?></td>
                <td><strong><?= h(item_layout_label($key)) ?></strong>
                    <?php if (isset($notes[$key])): ?><div class="muted small"><?= h($notes[$key]) ?></div><?php endif; ?></td>
                <?php if ($isCustom): ?>
                <td colspan="4" class="muted small">The fields of <a href="<?= ROOT ?>admin/fields">Custom fields</a> that apply to the item's category, as a block of their own in the item form
                    (the item page shows them in their own card). Each field's default, mandatory setting and categories are set there.</td>
                <?php else: ?>
                <td>
                    <?php if (in_array($key, ITEM_FIELDS_HIDEABLE, true)): $canHide = item_field_can_hide($key, $kind); ?>
                        <form method="post" class="req-toggle">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="shown">
                            <input type="hidden" name="key" value="<?= h($key) ?>">
                            <label class="check"<?= !$canHide && !$hidden ? ' title="Mandatory: set a default value to hide it"' : '' ?>><input type="checkbox" name="on" value="1" onchange="this.form.submit()"<?= $hidden ? '' : ' checked' ?><?= !$canHide && !$hidden ? ' disabled' : '' ?>> shown</label>
                            <noscript><button class="btn btn-sm">Save</button></noscript>
                        </form>
                        <?php if ($hidden && isset($defaults[$key])): ?><div class="muted small">filled with the default</div><?php endif; ?>
                    <?php else: ?>
                        <span class="muted small">always</span>
                    <?php endif; ?>
                </td>
                <td class="def-cell"><?= in_array($key, ITEM_FIELDS_DEFAULTABLE, true) ? default_input($key, $kind, $defaults)
                        : '<span class="muted small">' . ($key === 'insert_date' ? 'today' : ($key === 'code' ? 'generated' : '—')) . '</span>' ?></td>
                <td class="line-cell">
                    <form method="post" class="req-toggle">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="line">
                        <input type="hidden" name="key" value="<?= h($key) ?>">
                        <label class="check"><input type="checkbox" name="on" value="1" onchange="this.form.submit()"<?= $startsLine ? ' checked' : '' ?><?= $forced ? ' disabled' : '' ?>> New line</label>
                        <noscript><button class="btn btn-sm">Save</button></noscript>
                    </form>
                    <?php if ($startsLine): ?>
                        <form method="post" class="line-title">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="line_title">
                            <input type="hidden" name="key" value="<?= h($key) ?>">
                            <input type="text" name="title" value="<?= h($starts[$key] ?? '') ?>" maxlength="60" placeholder="Line title (optional)" aria-label="Title of this line">
                            <button class="btn btn-sm" type="submit">Save</button>
                        </form>
                    <?php endif; ?>
                </td>
                <td class="req-cell">
                    <?php if ($key === 'name' || $key === 'location'): ?>
                        <span class="muted small">always</span>
                    <?php elseif ($key === 'quantity'): ?>
                        <span class="muted small">always (default 1)</span>
                    <?php elseif (!isset(ITEM_FIELDS_REQUIRABLE[$key])): ?>
                        <span class="muted small" title="<?= $key === 'collection' ? 'set automatically' : ($key === 'active' ? 'yes/no (new items are active)' : 'filled in automatically') ?>">—</span>
                    <?php else: ?>
                        <form method="post" class="req-toggle">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="required">
                            <input type="hidden" name="key" value="<?= h($key) ?>">
                            <label class="check"><input type="checkbox" name="on" value="1" onchange="this.form.submit()"<?= item_field_required($key, $kind) ? ' checked' : '' ?>> mandatory</label>
                            <noscript><button class="btn btn-sm">Save</button></noscript>
                        </form>
                    <?php endif; ?>
                </td>
                <?php endif; ?>
                <td class="row-actions">
                    <?php foreach (['up' => '↑', 'down' => '↓'] as $dir => $arrow): ?>
                        <form method="post" class="inline">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="<?= $dir ?>">
                            <input type="hidden" name="key" value="<?= h($key) ?>">
                            <button class="btn btn-sm btn-icon" type="submit" title="Move <?= $dir ?>"<?= ($dir === 'up' ? $i > 0 : $i < count($order) - 1) ? '' : ' disabled' ?>><?= $arrow ?></button>
                        </form>
                    <?php endforeach; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <form method="post" id="defaults" class="form-actions">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="defaults">
        <button class="btn btn-primary" type="submit">Save default values</button>
        <span class="muted small">New items of <?= h($kindLabel) ?> collections start with these values (duplicates keep the copied ones).
            A collection's own default category and the location of “add next here” / sub-items come first.</span>
    </form>
    <?= item_type_datalist() ?>
    <datalist id="unit-list"><?php foreach (FOOD_UNITS as $u): ?><option value="<?= h($u) ?>"><?php endforeach; ?></datalist>
</div>
<?php layout_footer();
