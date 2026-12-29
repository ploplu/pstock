<?php
require __DIR__ . '/../lib/bootstrap.php';
require_admin();

$all = locations_all();
$errors = [];

/** Renumber the siblings of a parent 10, 20, 30… in their current order (optionally with a new order of ids). */
function renumber_siblings(?int $parent, ?array $orderedIds = null): void
{
    $ids = $orderedIds ?? q('SELECT id FROM locations WHERE parent_id IS ? ORDER BY sort_order, name COLLATE NOCASE', [$parent])->fetchAll(PDO::FETCH_COLUMN);
    foreach (array_values($ids) as $i => $lid) {
        q('UPDATE locations SET sort_order = ? WHERE id = ?', [($i + 1) * 10, $lid]);
    }
}

/** A location's own date-alert recipients as text, for the audit log ("Anna, bob@example.com"). */
function recipients_text(int $locationId): string
{
    return implode(', ', array_map(fn($r) => $r['user_id'] !== null ? $r['name'] : $r['email'], location_recipients_own()[$locationId] ?? []));
}

if (is_post()) {
    $action = $_POST['action'] ?? '';
    $id = (int)($_POST['id'] ?? 0);

    // Date-alert recipients of a location (users and free addresses); none = inherit from the parent locations
    if ($action === 'recipients' && isset($all[$id])) {
        $userIds = array_map('intval', (array)($_POST['user_ids'] ?? []));
        $valid = q("SELECT id FROM users WHERE email IS NOT NULL AND trim(email) <> ''")->fetchAll(PDO::FETCH_COLUMN);
        $userIds = array_values(array_intersect($userIds, array_map('intval', $valid)));
        $emails = [];
        $bad = [];
        foreach (preg_split('/[\s,;]+/', post_str('emails'), -1, PREG_SPLIT_NO_EMPTY) as $e) {
            if (filter_var($e, FILTER_VALIDATE_EMAIL)) {
                $emails[mb_strtolower($e)] = $e;
            } else {
                $bad[] = $e;
            }
        }
        if ($bad) {
            flash('Not valid e-mail addresses (not saved): ' . implode(', ', $bad), 'error');
        } else {
            $before = recipients_text($id);
            $pdo = db();
            $pdo->beginTransaction();
            q('DELETE FROM location_alert_recipients WHERE location_id = ?', [$id]);
            foreach ($userIds as $uid) {
                q('INSERT INTO location_alert_recipients (location_id, user_id) VALUES (?, ?)', [$id, $uid]);
            }
            foreach ($emails as $e) {
                q('INSERT INTO location_alert_recipients (location_id, email) VALUES (?, ?)', [$id, $e]);
            }
            $pdo->commit();
            $after = implode(', ', array_merge(
                array_map(fn($uid) => user_display_name(q('SELECT * FROM users WHERE id = ?', [$uid])->fetch() ?: null), $userIds), array_values($emails)));
            if ($before !== $after) {
                audit('update', 'location', $id, $all[$id]['name'], ['Date-alert recipients' => [$before, $after !== '' ? $after : '(inherited)']]);
            }
            flash($userIds || $emails ? 'Date-alert recipients saved.' : 'Date-alert recipients removed: this location inherits them now.');
        }
        redirect(url('admin/locations', ['edit' => $id]) . '#recipients');
    }

    if ($action === 'delete' && isset($all[$id])) {
        $kids = (int)q('SELECT COUNT(*) FROM locations WHERE parent_id = ?', [$id])->fetchColumn();
        $items = (int)q('SELECT COUNT(*) FROM items WHERE location_id = ?', [$id])->fetchColumn();
        if ($kids || $items) {
            flash("Cannot delete “{$all[$id]['name']}”: it still contains $kids sub-location(s) and $items item(s) (in all collections). Move or delete them first.", 'error');
        } else {
            audit_record_delete('location', $id, $all[$id]['name']);
            $files = q('SELECT file FROM location_images WHERE location_id = ?', [$id])->fetchAll(PDO::FETCH_COLUMN);
            $files = array_merge($files, q('SELECT file FROM location_plans WHERE location_id = ?', [$id])->fetchAll(PDO::FETCH_COLUMN)); // its floor plan
            q('DELETE FROM locations WHERE id = ?', [$id]); // photo rows, plan and pins go by cascade
            setting_set('sheet_options_' . $id, null); // the contents sheet's remembered options
            setting_set('sheet_cols_' . $id, null);    // (earlier setting: only the columns)
            array_map('image_delete_file', $files);
            flash("Location “{$all[$id]['name']}” deleted.");
        }
        redirect(url('admin/locations'));
    }

    // Move a location one step up/down among its siblings
    if (($action === 'up' || $action === 'down') && isset($all[$id])) {
        $parent = $all[$id]['parent_id'] !== null ? (int)$all[$id]['parent_id'] : null;
        $ids = array_map('intval', q('SELECT id FROM locations WHERE parent_id IS ? ORDER BY sort_order, name COLLATE NOCASE', [$parent])->fetchAll(PDO::FETCH_COLUMN));
        $pos = array_search($id, $ids, true);
        $swap = $action === 'up' ? $pos - 1 : $pos + 1;
        if (isset($ids[$swap])) {
            [$ids[$pos], $ids[$swap]] = [$ids[$swap], $ids[$pos]];
            renumber_siblings($parent, $ids);
            audit('update', 'location', $id, $all[$id]['name'], ['Position' => ['', 'moved ' . $action]]);
        }
        redirect(url('admin/locations') . '#loc-' . $id);
    }

    // Drag & drop in the tree: put a location before / after another one (same parent), or inside it
    if ($action === 'dnd' && isset($all[$id])) {
        $target = (int)($_POST['target'] ?? 0);
        $pos = (string)($_POST['pos'] ?? '');
        if (!isset($all[$target]) || $target === $id || !in_array($pos, ['before', 'after', 'inside'], true)) {
            redirect(url('admin/locations') . '#loc-' . $id);
        }
        if (in_array($target, location_descendants($id), true)) {
            flash(t('A location cannot be moved into one of its own sub-locations.'), 'error');
            redirect(url('admin/locations') . '#loc-' . $id);
        }
        $oldParent = $all[$id]['parent_id'] !== null ? (int)$all[$id]['parent_id'] : null;
        $newParent = $pos === 'inside' ? $target : ($all[$target]['parent_id'] !== null ? (int)$all[$target]['parent_id'] : null);
        $pdo = db();
        $pdo->beginTransaction();
        $before = location_path_text_db($id);
        q('UPDATE locations SET parent_id = ? WHERE id = ?', [$newParent, $id]);
        $ids = array_values(array_filter(array_map('intval', q('SELECT id FROM locations WHERE parent_id IS ? ORDER BY sort_order, name COLLATE NOCASE', [$newParent])->fetchAll(PDO::FETCH_COLUMN)),
            fn($x) => $x !== $id));
        if ($pos === 'inside') {
            $ids[] = $id; // at the end of the target's sub-locations
        } else {
            $at = array_search($target, $ids, true);
            array_splice($ids, $pos === 'before' ? $at : $at + 1, 0, [$id]);
        }
        renumber_siblings($newParent, $ids);
        if ($oldParent !== $newParent) {
            renumber_siblings($oldParent);
            audit('update', 'location', $id, $all[$id]['name'], ['Inside' => [$before, location_path_text_db($id)]]);
        } else {
            audit('update', 'location', $id, $all[$id]['name'], ['Position' => ['', 'moved ' . $pos . ' ' . $all[$target]['name']]]);
        }
        $pdo->commit();
        redirect(url('admin/locations') . '#loc-' . $id);
    }

    if ($action === 'save') {
        $name = post_str('name');
        $type = post_str('type');
        $parent = (int)post_str('parent_id') ?: null;
        $desc = post_str('description');
        $order = post_str('sort_order');
        $described = !empty($_POST['content_in_description']) ? 1 : 0;

        if ($name === '') {
            $errors[] = 'Name is required.';
        }
        if (!isset(location_types()[$type])) {
            $errors[] = 'Invalid location type.';
        }
        if ($parent !== null && !isset($all[$parent])) {
            $errors[] = 'Parent location does not exist.';
        }
        if ($id && $parent !== null && in_array($parent, location_descendants($id), true)) {
            $errors[] = 'A location cannot be placed inside itself or one of its sub-locations.';
        }
        if ($id && !isset($all[$id])) {
            $errors[] = 'Location does not exist.';
        }
        if ($described && $desc === '') {
            $errors[] = t('“Content in description” needs a description of the content.');
        }
        if ($described && $id && ($n = (int)q('SELECT COUNT(*) FROM items WHERE location_id = ?', [$id])->fetchColumn())) {
            $errors[] = t('“Content in description” is only possible without items: {n} item(s) are still here (in all collections). Move them first.', ['n' => $n]);
        }

        // Photos: new uploads are checked here; labels, removals and the default are applied when saving
        $uploads = [];
        foreach (uploaded_files('images') as $n => $upload) {
            [$ext, $err] = image_check($upload);
            if ($err) {
                $errors[] = $err;
            } elseif ($ext) {
                $uploads[] = [$upload, $ext, $n];
            }
        }
        if (count($uploads) > 20) {
            $errors[] = 'Please upload at most 20 images at once.';
        }
        if ($errors && $uploads) {
            $errors[] = 'Please select the new images again.';
        }
        $trimLabels = fn($a) => array_map(fn($v) => mb_substr(trim((string)$v), 0, 100), (array)$a);

        if (!$errors) {
            // Empty order: keep the current one, or put a new location at the end
            if ($order === '') {
                $order = $id && $all[$id]['parent_id'] == $parent
                    ? (int)$all[$id]['sort_order']
                    : (int)q('SELECT COALESCE(MAX(sort_order), 0) + 10 FROM locations WHERE parent_id IS ?', [$parent])->fetchColumn();
            }
            $data = [$name, $type, $parent, $desc !== '' ? $desc : null, (int)$order, $described];
            $auditBefore = $id ? audit_snapshot('location', $id) : [];
            $pdo = db();
            $pdo->beginTransaction();
            $newFiles = $deleteFiles = [];
            try {
                if ($id) {
                    q('UPDATE locations SET name = ?, type = ?, parent_id = ?, description = ?, sort_order = ?, content_in_description = ? WHERE id = ?', [...$data, $id]);
                } else {
                    q('INSERT INTO locations (name, type, parent_id, description, sort_order, content_in_description) VALUES (?, ?, ?, ?, ?, ?)', $data);
                    $id = (int)$pdo->lastInsertId();
                }
                [$newFiles, $deleteFiles] = location_images_save($id, array_map('intval', (array)($_POST['remove_images'] ?? [])),
                    $trimLabels($_POST['image_label'] ?? []), $uploads, $trimLabels($_POST['new_label'] ?? []), (string)($_POST['default_image'] ?? ''));
                audit_record('location', $id, $name, $auditBefore);
                $pdo->commit();
            } catch (Throwable $e) {
                $pdo->rollBack();
                array_map('image_delete_file', $newFiles);
                throw $e;
            }
            array_map('image_delete_file', $deleteFiles);
            flash("Location “{$name}” saved.");
            redirect(url('admin/locations'));
        }
        $form = ['id' => $id, 'name' => $name, 'type' => $type, 'parent_id' => $parent, 'description' => $desc, 'sort_order' => $order, 'content_in_description' => $described];
    }
}

$editId = (int)($_GET['edit'] ?? 0);
if (!isset($form)) {
    if ($editId && isset($all[$editId])) {
        $form = $all[$editId];
    } else {
        $parent = (int)($_GET['parent'] ?? 0);
        $defaultType = 'room';
        if ($parent && isset($all[$parent])) {
            $defaultType = location_child_type($all[$parent]['type']);
        }
        $form = ['id' => 0, 'name' => '', 'type' => $defaultType, 'parent_id' => $parent ?: null, 'description' => '', 'sort_order' => '', 'content_in_description' => 0];
    }
}

$children = locations_children();
$direct = location_item_counts(q('SELECT location_id, COUNT(*) FROM items WHERE location_id IS NOT NULL GROUP BY location_id')->fetchAll(PDO::FETCH_KEY_PAIR));

function move_button(int $id, string $dir, bool $enabled): string
{
    return '<form method="post" class="inline">' . csrf_field()
        . '<input type="hidden" name="action" value="' . $dir . '"><input type="hidden" name="id" value="' . $id . '">'
        . '<button class="btn btn-sm btn-icon" type="submit" title="Move ' . $dir . '"' . ($enabled ? '' : ' disabled') . '>' . ($dir === 'up' ? '↑' : '↓') . '</button></form>';
}

function tree_rows(array $children, array $direct, int $parent = 0, int $depth = 0): string
{
    $out = '';
    $siblings = $children[$parent] ?? [];
    foreach ($siblings as $i => $loc) {
        $id = (int)$loc['id'];
        $out .= '<tr id="loc-' . $id . '" draggable="true" data-loc="' . $id . '" title="' . h(t('Drag onto another location to move it there')) . '">'
            . '<td><span style="padding-left:' . ($depth * 1.5) . 'rem">' . ($depth ? '<span class="muted">└ </span>' : '')
            . '<span class="loc-icon">' . h(location_icon($loc)) . '</span> '
            . '<a href="' . url('locations', ['id' => $id]) . '">' . h($loc['name']) . '</a></span>'
            . (!empty(location_recipients_own()[$id]) ? ' <a class="muted small" href="' . h(url('admin/locations', ['edit' => $id]) . '#recipients') . '" title="Date-alert recipients: '
                . h(implode(', ', array_map(fn($r) => $r['user_id'] !== null ? $r['name'] : $r['email'], location_recipients_own()[$id]))) . '">✉ ' . count(location_recipients_own()[$id]) . '</a>' : '')
            . '</td>'
            . '<td>' . type_badge($loc['type']) . '</td>'
            . '<td>' . (int)($direct[$id] ?? 0) . (!empty($loc['content_in_description']) ? ' <span class="muted small" title="' . h(t('Content in description')) . '">✎</span>' : '') . '</td>'
            . '<td class="row-actions">'
            . move_button($id, 'up', $i > 0) . move_button($id, 'down', $i < count($siblings) - 1) . ' '
            . '<a class="btn btn-sm" href="' . url('admin/locations', ['edit' => $id]) . '">Edit</a> '
            . '<a class="btn btn-sm" href="' . url('admin/locations', ['parent' => $id]) . '">+ Child</a> '
            . '<form method="post" class="inline" data-confirm="Delete location “' . h($loc['name']) . '”?">' . csrf_field()
            . '<input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="' . $id . '">'
            . '<button class="btn btn-sm btn-danger" type="submit">Delete</button></form>'
            . '</td></tr>';
        $out .= tree_rows($children, $direct, $id, $depth + 1);
    }
    return $out;
}

layout_header('Manage locations', 'admin-locations');
?>
<?php // The list takes the page; the form (new, + Child, Edit, or a save with errors) shows alone, without the list
$showForm = $form['id'] || isset($_GET['new']) || isset($_GET['parent']) || is_post(); ?>
<div class="page-head">
    <h1>Locations</h1>
    <?php if (!$showForm): ?><div class="actions"><a class="btn btn-primary" href="<?= h(url('admin/locations', ['new' => 1])) ?>">+ New location</a></div><?php endif; ?>
</div>

<div<?= $showForm ? ' class="edit-only"' : '' ?>>
    <?php if (!$showForm): ?>
    <div class="card table-wrap">
        <?php if (!$all): ?>
            <p class="muted">No locations yet. Create your first building or room with “+ New location”.</p>
        <?php else: ?>
            <table class="table">
                <thead><tr><th>Name</th><th>Type</th><th>Items</th><th></th></tr></thead>
                <tbody id="loc-tree"><?= tree_rows($children, $direct) ?></tbody>
            </table>
            <p class="muted small">Drag a location onto another one: on its upper or lower edge to put it before or after it, in the middle to
                move it inside. On a phone, use ↑ ↓ and Edit → Inside.</p>
            <form method="post" id="dnd-form" hidden>
                <?= csrf_field() ?><input type="hidden" name="action" value="dnd">
                <input type="hidden" name="id"><input type="hidden" name="target"><input type="hidden" name="pos">
            </form>
            <script>
            // Drag & drop of the tree rows: the drop position (before / inside / after) follows the pointer height on the row
            (function () {
                const body = document.getElementById('loc-tree'), form = document.getElementById('dnd-form');
                if (!body || !form) return;
                let dragged = null;
                const where = (tr, e) => { const r = tr.getBoundingClientRect(), y = (e.clientY - r.top) / r.height; return y < .28 ? 'before' : y > .72 ? 'after' : 'inside'; };
                const clear = () => body.querySelectorAll('.dnd-before, .dnd-after, .dnd-inside').forEach(t => t.classList.remove('dnd-before', 'dnd-after', 'dnd-inside'));
                body.addEventListener('dragstart', e => {
                    dragged = e.target.closest('tr[data-loc]');
                    if (!dragged) return;
                    dragged.classList.add('dnd-dragging');
                    e.dataTransfer.effectAllowed = 'move';
                    e.dataTransfer.setData('text/plain', dragged.dataset.loc);
                });
                body.addEventListener('dragend', () => { if (dragged) dragged.classList.remove('dnd-dragging'); dragged = null; clear(); });
                body.addEventListener('dragover', e => {
                    const tr = e.target.closest('tr[data-loc]');
                    if (!dragged || !tr || tr === dragged) return;
                    e.preventDefault();
                    clear();
                    tr.classList.add('dnd-' + where(tr, e));
                });
                body.addEventListener('dragleave', e => { if (!body.contains(e.relatedTarget)) clear(); });
                body.addEventListener('drop', e => {
                    const tr = e.target.closest('tr[data-loc]');
                    if (!dragged || !tr || tr === dragged) return;
                    e.preventDefault();
                    form.elements.id.value = dragged.dataset.loc;
                    form.elements.target.value = tr.dataset.loc;
                    form.elements.pos.value = where(tr, e);
                    form.submit();
                });
            })();
            </script>
        <?php endif; ?>
    </div>
    <?php else: ?>

    <div>
        <div class="card">
            <h2><?= $form['id'] ? 'Edit location' : 'New location' ?></h2>
            <?php foreach ($errors as $e): ?><div class="alert alert-error"><?= h($e) ?></div><?php endforeach; ?>
            <form method="post" class="form" enctype="multipart/form-data">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save">
                <input type="hidden" name="id" value="<?= (int)$form['id'] ?>">
                <label>Name *
                    <input type="text" name="name" value="<?= h($form['name']) ?>" required>
                </label>
                <label>Type *
                    <select name="type">
                        <?php foreach (location_types() as $k => $t): ?>
                            <option value="<?= h($k) ?>"<?= $form['type'] === $k ? ' selected' : '' ?>><?= h(location_icon(['type' => $k]) . ' ' . $t['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <p class="muted small hint-under"><a href="<?= ROOT ?>admin/location_types">Manage location types</a> (names, icons, colours, order)</p>
                <label>Inside
                    <select name="parent_id">
                        <option value="">— top level —</option>
                        <?= location_options($form['parent_id'] ? (int)$form['parent_id'] : null, $form['id'] ? (int)$form['id'] : null) ?>
                    </select>
                </label>
                <label>Sort order
                    <input type="number" name="sort_order" value="<?= h((string)$form['sort_order']) ?>" placeholder="automatic (at the end)">
                </label>
                <p class="muted small hint-under">Lower numbers come first. You can also use ↑ ↓ in the list.</p>
                <label>Description
                    <textarea name="description" rows="3"><?= h($form['description']) ?></textarea>
                </label>
                <label class="check"><input type="checkbox" name="content_in_description" value="1"<?= !empty($form['content_in_description']) ? ' checked' : '' ?>> Content in description</label>
                <p class="muted small hint-under">The content of this location is written in the description: no items can be added here, and it counts as 1 item.</p>
                <fieldset>
                    <legend>Photos</legend>
                    <?php if ($images = $form['id'] ? location_images((int)$form['id']) : []): $chosenDefault = (string)($_POST['default_image'] ?? ''); ?>
                        <div class="image-edit-grid">
                            <?php foreach ($images as $img): ?>
                                <div class="image-edit">
                                    <?= image_tag($img, 'item-thumb item-thumb-lg') ?>
                                    <input type="text" class="image-label" name="image_label[<?= (int)$img['id'] ?>]" maxlength="100" placeholder="Label (optional)"
                                           value="<?= h((string)($_POST['image_label'][$img['id']] ?? $img['label'] ?? '')) ?>">
                                    <label class="check"><input type="radio" name="default_image" value="<?= (int)$img['id'] ?>"
                                            <?= ($chosenDefault !== '' ? $chosenDefault === (string)$img['id'] : (bool)$img['is_default']) ? ' checked' : '' ?>> Default photo</label>
                                    <label class="check"><input type="checkbox" name="remove_images[]" value="<?= (int)$img['id'] ?>"> Remove</label>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                    <label class="file-drop">
                        <input type="file" name="images[]" id="images" accept="image/*" multiple>
                        <span>📷 Add photos <span class="muted small">(large photos are shrunk before upload)</span></span>
                    </label>
                    <div class="image-edit-grid" id="image-preview"></div>
                </fieldset>
                <div class="form-actions">
                    <button class="btn btn-primary" type="submit">Save</button>
                    <a class="btn btn-ghost" href="<?= ROOT ?>admin/locations">Cancel</a>
                </div>
            </form>
        </div>

        <?php if ($form['id']):
            $ownRec = location_recipients_own()[(int)$form['id']] ?? [];
            $ownUsers = array_map('intval', array_filter(array_column($ownRec, 'user_id')));
            $ownEmails = array_column(array_filter($ownRec, fn($r) => $r['user_id'] === null), 'email');
            $inherited = $form['parent_id'] ? location_recipients_effective((int)$form['parent_id']) : ['from' => null, 'rows' => []];
            $mailUsers = q("SELECT * FROM users WHERE email IS NOT NULL AND trim(email) <> '' ORDER BY COALESCE(NULLIF(display_name, ''), username) COLLATE NOCASE")->fetchAll(); ?>
            <div class="card" id="recipients">
                <h2>Date-alert recipients</h2>
                <p class="muted small">Get the mails about expired, soon expiring and invalid dates of the items here and in the sub-locations.
                    Sub-locations with their own recipients use those instead. Users only get items of collections they can see.</p>
                <?php if ($ownRec): ?>
                    <p class="small"><strong>Own recipients</strong> — they replace the inherited ones<?= $inherited['rows'] ? ' (' . h(implode(', ', array_map(fn($r) => $r['user_id'] !== null ? $r['name'] : $r['email'], $inherited['rows']))) . ' from ' . h($all[$inherited['from']]['name'] ?? '?') . ')' : '' ?>.</p>
                <?php elseif ($inherited['rows']): ?>
                    <p class="small">Inherited from <a href="<?= h(url('admin/locations', ['edit' => (int)$inherited['from']]) . '#recipients') ?>"><?= h(location_path_text((int)$inherited['from'])) ?></a>:
                        <?= h(implode(', ', array_map(fn($r) => $r['user_id'] !== null ? $r['name'] : $r['email'], $inherited['rows']))) ?></p>
                <?php else: ?>
                    <div class="alert alert-warning small">No recipients here or above: date alerts of these items are not mailed.</div>
                <?php endif; ?>
                <form method="post" class="form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="recipients">
                    <input type="hidden" name="id" value="<?= (int)$form['id'] ?>">
                    <fieldset>
                        <legend>Users</legend>
                        <?php if (!$mailUsers): ?><p class="muted small">No user has an e-mail address yet.</p><?php endif; ?>
                        <?php foreach ($mailUsers as $u): ?>
                            <label class="check"><input type="checkbox" name="user_ids[]" value="<?= (int)$u['id'] ?>"<?= in_array((int)$u['id'], $ownUsers, true) ? ' checked' : '' ?>>
                                <?= h(user_display_name($u)) ?> <span class="muted small"><?= h($u['email']) ?></span></label>
                        <?php endforeach; ?>
                    </fieldset>
                    <label>Other e-mail addresses <textarea name="emails" rows="2" placeholder="one per line, or separated by commas"><?= h(implode("\n", $ownEmails)) ?></textarea></label>
                    <p class="muted small hint-under">Free addresses get all items of this location, whatever their collection. Leave everything empty to inherit.</p>
                    <div class="form-actions"><button class="btn btn-primary" type="submit">Save recipients</button></div>
                </form>
            </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>
<script src="<?= ROOT ?>assets/images.js?v=<?= (int)@filemtime(APP_DIR . '/assets/images.js') ?>"></script>
<?php layout_footer();
