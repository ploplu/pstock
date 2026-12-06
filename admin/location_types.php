<?php
require __DIR__ . '/../lib/bootstrap.php';
require_admin();

// Location types: name, icon, badge colour and order (largest → smallest; used to suggest the type of a new sub-location).
// Locations reference a type by its key, which never changes, so renaming a type is safe.

$types = location_types();
$errors = [];
$form = ['key' => '', 'name' => '', 'icon' => '📍', 'color' => LOCATION_TYPE_COLORS[0]];

function renumber_types(array $keys): void
{
    foreach (array_values($keys) as $i => $k) {
        q('UPDATE location_types SET sort_order = ? WHERE key = ?', [($i + 1) * 10, $k]);
    }
}

/** Stable key for a new type, derived from its name. */
function new_type_key(string $name): string
{
    $base = strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '-', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name) ?: ''), '-')) ?: 'type';
    $key = substr($base, 0, 40);
    for ($i = 2; q('SELECT 1 FROM location_types WHERE key = ?', [$key])->fetchColumn(); $i++) {
        $key = substr($base, 0, 36) . '-' . $i;
    }
    return $key;
}

if (is_post()) {
    $action = $_POST['action'] ?? '';
    $key = (string)($_POST['key'] ?? '');

    if ($action === 'delete' && isset($types[$key])) {
        $used = (int)q('SELECT COUNT(*) FROM locations WHERE type = ?', [$key])->fetchColumn();
        if ($used) {
            flash("Cannot delete “{$types[$key]['name']}”: $used location(s) use it. Change their type first.", 'error');
        } elseif (count($types) === 1) {
            flash('At least one location type is needed.', 'error');
        } else {
            audit_record_delete('location_type', $key, $types[$key]['name']);
            q('DELETE FROM location_types WHERE key = ?', [$key]);
            flash("Location type “{$types[$key]['name']}” deleted.");
        }
        redirect(url('admin/location_types'));
    }

    if (($action === 'up' || $action === 'down') && isset($types[$key])) {
        $keys = array_keys($types);
        $pos = array_search($key, $keys, true);
        $swap = $action === 'up' ? $pos - 1 : $pos + 1;
        if (isset($keys[$swap])) {
            [$keys[$pos], $keys[$swap]] = [$keys[$swap], $keys[$pos]];
            renumber_types($keys);
            audit('update', 'location_type', null, $types[$key]['name'], ['Position' => ['', 'moved ' . $action]]);
        }
        redirect(url('admin/location_types'));
    }

    if ($action === 'save') {
        $form = [
            'key'   => $key,
            'name'  => post_str('name'),
            'icon'  => mb_substr(post_str('icon'), 0, 8),
            'color' => post_str('color'),
        ];
        if ($form['name'] === '') {
            $errors[] = 'Name is required.';
        } elseif (q('SELECT 1 FROM location_types WHERE name = ? AND key != ?', [$form['name'], $key])->fetchColumn()) {
            $errors[] = 'A location type with this name already exists.';
        }
        if ($key !== '' && !isset($types[$key])) {
            $errors[] = 'Location type not found.';
        }
        if (!preg_match('/^#[0-9a-f]{6}$/i', $form['color'])) {
            $form['color'] = LOCATION_TYPE_COLORS[0];
        }
        if (!$errors) {
            $auditBefore = $key !== '' ? audit_snapshot('location_type', $key) : [];
            if ($key !== '') {
                q('UPDATE location_types SET name = ?, icon = ?, color = ? WHERE key = ?', [$form['name'], $form['icon'] ?: null, $form['color'], $key]);
            } else {
                $order = (int)q('SELECT COALESCE(MAX(sort_order), 0) + 10 FROM location_types')->fetchColumn();
                $key = new_type_key($form['name']);
                q('INSERT INTO location_types (key, name, icon, color, sort_order) VALUES (?, ?, ?, ?, ?)',
                    [$key, $form['name'], $form['icon'] ?: null, $form['color'], $order]);
            }
            audit_record('location_type', $key, $form['name'], $auditBefore);
            flash("Location type “{$form['name']}” saved.");
            redirect(url('admin/location_types'));
        }
    }
} elseif (isset($_GET['edit'], $types[$_GET['edit']])) {
    $form = $types[$_GET['edit']];
}

$usage = q('SELECT type, COUNT(*) FROM locations GROUP BY type')->fetchAll(PDO::FETCH_KEY_PAIR);
$keys = array_keys($types);

layout_header('Location types', 'admin-location-types');
?>
<div class="page-head"><h1>Location types</h1></div>

<div class="grid-side">
    <div class="card table-wrap">
        <table class="table">
            <thead><tr><th>Type</th><th>Badge</th><th>Locations</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($types as $k => $t): $i = array_search($k, $keys, true); ?>
                <tr>
                    <td><span class="loc-icon"><?= h(location_icon(['type' => $k])) ?></span> <strong><?= h($t['name']) ?></strong></td>
                    <td><?= type_badge($k) ?></td>
                    <td><?= (int)($usage[$k] ?? 0) ?></td>
                    <td class="row-actions">
                        <?php foreach (['up' => '↑', 'down' => '↓'] as $dir => $arrow): ?>
                            <form method="post" class="inline">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="<?= $dir ?>">
                                <input type="hidden" name="key" value="<?= h($k) ?>">
                                <button class="btn btn-sm btn-icon" type="submit" title="Move <?= $dir ?>"<?= ($dir === 'up' ? $i > 0 : $i < count($keys) - 1) ? '' : ' disabled' ?>><?= $arrow ?></button>
                            </form>
                        <?php endforeach; ?>
                        <a class="btn btn-sm" href="<?= h(url('admin/location_types', ['edit' => $k])) ?>">Edit</a>
                        <form method="post" class="inline" data-confirm="Delete location type “<?= h($t['name']) ?>”?">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="key" value="<?= h($k) ?>">
                            <button class="btn btn-sm btn-danger" type="submit"<?= !empty($usage[$k]) ? ' disabled title="In use"' : '' ?>>Delete</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <p class="muted small">Order types from largest to smallest (e.g. building → floor → room → shelf → box):
            a new sub-location suggests the type that follows its parent's type.</p>
    </div>

    <div class="card">
        <h2><?= $form['key'] !== '' ? 'Edit location type' : 'New location type' ?></h2>
        <?php foreach ($errors as $e): ?><div class="alert alert-error"><?= h($e) ?></div><?php endforeach; ?>
        <form method="post" class="form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="key" value="<?= h($form['key']) ?>">
            <label>Name * <input type="text" name="name" value="<?= h($form['name']) ?>" required placeholder="e.g. Cabinet, Drawer, Garage"></label>
            <label>Icon
                <input type="text" name="icon" id="type-icon" value="<?= h((string)$form['icon']) ?>" maxlength="8" class="icon-input">
            </label>
            <div class="icon-picker" data-target="type-icon">
                <?php foreach (LOCATION_ICON_CHOICES as $ic): ?>
                    <button type="button" class="icon-choice" data-icon="<?= h($ic) ?>"><?= h($ic) ?></button>
                <?php endforeach; ?>
            </div>
            <label>Badge colour
                <input type="color" name="color" id="type-color" value="<?= h((string)$form['color']) ?>" class="color-input">
            </label>
            <div class="color-picker">
                <?php foreach (LOCATION_TYPE_COLORS as $c): ?>
                    <button type="button" class="color-choice" data-color="<?= $c ?>" style="background:<?= $c ?>" title="<?= $c ?>"></button>
                <?php endforeach; ?>
            </div>
            <p class="small">Preview: <span class="badge" id="badge-preview" style="color:<?= h((string)$form['color']) ?>"><?= h($form['name'] ?: 'Type') ?></span></p>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit">Save</button>
                <?php if ($form['key'] !== ''): ?><a class="btn btn-ghost" href="<?= ROOT ?>admin/location_types">Cancel</a><?php endif; ?>
            </div>
        </form>
    </div>
</div>
<script>
    (function () {
        const icon = document.getElementById('type-icon'), color = document.getElementById('type-color');
        const name = document.querySelector('input[name=name]'), badge = document.getElementById('badge-preview');
        const sync = () => {
            badge.style.color = color.value;
            badge.textContent = name.value || 'Type';
            document.querySelectorAll('.icon-choice').forEach(b => b.classList.toggle('on', b.dataset.icon === icon.value));
            document.querySelectorAll('.color-choice').forEach(b => b.classList.toggle('on', b.dataset.color.toLowerCase() === color.value.toLowerCase()));
        };
        document.querySelector('.icon-picker').addEventListener('click', e => {
            const b = e.target.closest('.icon-choice');
            if (b) { icon.value = b.dataset.icon; sync(); }
        });
        document.querySelector('.color-picker').addEventListener('click', e => {
            const b = e.target.closest('.color-choice');
            if (b) { color.value = b.dataset.color; sync(); }
        });
        [icon, color, name].forEach(el => el.addEventListener('input', sync));
        sync();
    })();
</script>
<?php layout_footer();
