<?php
require __DIR__ . '/../lib/bootstrap.php';
require_admin();

$me = current_user();
$collections = collections_all();
$errors = [];
$form = ['id' => 0, 'username' => '', 'display_name' => '', 'email' => '', 'is_admin' => 0, 'can_audit' => 0];
$formRoles = [];


if (is_post()) {
    $action = $_POST['action'] ?? '';
    $id = (int)($_POST['id'] ?? 0);
    $target = $id ? q('SELECT * FROM users WHERE id = ?', [$id])->fetch() : null;

    if ($action === 'delete' && $target) {
        if ((int)$target['id'] === (int)$me['id']) {
            flash('You cannot delete your own account.', 'error');
        } else {
            audit_record_delete('user', $id, $target['username']);
            q('DELETE FROM users WHERE id = ?', [$id]);
            setting_set('items_cols_u' . $id, null); // their item list columns
            flash("User “{$target['username']}” deleted.");
        }
        redirect(url('admin/users'));
    }

    if ($action === 'save') {
        [$displayName, $email, $profileErrors] = user_profile_input($id);
        $errors = array_merge($errors, $profileErrors);
        $form = ['id' => $id, 'username' => post_str('username'), 'display_name' => post_str('display_name'), 'email' => post_str('email'), 'is_admin' => isset($_POST['is_admin']) ? 1 : 0, 'can_audit' => isset($_POST['can_audit']) ? 1 : 0];
        $password = (string)($_POST['password'] ?? '');
        foreach ($collections as $c) {
            $r = (string)($_POST['role'][$c['id']] ?? '');
            if (isset(ROLES[$r])) {
                $formRoles[(int)$c['id']] = $r;
            }
        }

        if (!preg_match('/^[A-Za-z0-9._@-]{2,50}$/', $form['username'])) {
            $errors[] = 'Username: 2–50 characters, letters, digits and . _ @ - only.';
        } elseif (q('SELECT 1 FROM users WHERE username = ? AND id != ?', [$form['username'], $id])->fetchColumn()) {
            $errors[] = 'This username is already taken.';
        }
        if ($id && !$target) {
            $errors[] = 'User not found.';
        }
        if ((!$id || $password !== '') && ($problem = password_problem($password, $form['username']))) {
            $errors[] = $id ? $problem . ' (Leave it empty to keep the current one.)' : $problem;
        }
        if ($target && (int)$target['id'] === (int)$me['id'] && !$form['is_admin']) {
            $errors[] = 'You cannot remove your own administrator rights.';
        }

        if (!$errors) {
            $pdo = db();
            $pdo->beginTransaction();
            $auditBefore = $id ? audit_snapshot('user', $id) : [];
            if ($id) {
                q('UPDATE users SET username = ?, display_name = ?, email = ?, is_admin = ?, can_audit = ? WHERE id = ?', [$form['username'], $displayName, $email, $form['is_admin'], $form['can_audit'], $id]);
                if ($password !== '') {
                    q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $id]);
                }
            } else {
                q('INSERT INTO users (username, display_name, email, password_hash, is_admin, can_audit) VALUES (?, ?, ?, ?, ?, ?)', [$form['username'], $displayName, $email, password_hash($password, PASSWORD_DEFAULT), $form['is_admin'], $form['can_audit']]);
                $id = (int)$pdo->lastInsertId();
            }
            q('DELETE FROM user_collections WHERE user_id = ?', [$id]);
            foreach ($formRoles as $cid => $role) {
                q('INSERT INTO user_collections (user_id, collection_id, role) VALUES (?, ?, ?)', [$id, $cid, $role]);
            }
            audit_record('user', $id, $form['username'], $auditBefore);
            if ($auditBefore && $password !== '') {
                audit('password', 'user', $id, $form['username'], ['Password' => ['', 'changed by an administrator']]);
            }
            $pdo->commit();
            flash("User “{$form['username']}” saved.");
            redirect(url('admin/users'));
        }
    }
} elseif ($editId = (int)($_GET['edit'] ?? 0)) {
    if ($row = q('SELECT * FROM users WHERE id = ?', [$editId])->fetch()) {
        $form = $row;
        $formRoles = q('SELECT collection_id, role FROM user_collections WHERE user_id = ?', [$editId])->fetchAll(PDO::FETCH_KEY_PAIR);
    }
}

$users = q('SELECT * FROM users ORDER BY username COLLATE NOCASE')->fetchAll();
$colNames = array_column($collections, 'name', 'id');
$allRoles = [];
foreach (q('SELECT user_id, collection_id, role FROM user_collections')->fetchAll() as $r) {
    $allRoles[(int)$r['user_id']][(int)$r['collection_id']] = $r['role'];
}

layout_header('Users', 'admin-users');
?>
<div class="page-head"><h1>Users</h1></div>

<div class="grid-side">
    <div class="card table-wrap">
        <table class="table">
            <thead><tr><th>User</th><th>Access</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($users as $u): ?>
                <tr>
                    <td><div class="user-cell"><?= user_avatar($u, 36) ?><div><strong><?= h(user_display_name($u)) ?></strong><?= (int)$u['id'] === (int)$me['id'] ? ' <span class="muted small">(you)</span>' : '' ?>
                        <div class="muted small"><?= h($u['username']) ?><?= $u['email'] ? ' · <a href="mailto:' . h($u['email']) . '">' . h($u['email']) . '</a>' : '' ?></div></div></div></td>
                    <td>
                        <?php if ($u['is_admin']): ?>
                            <span class="tag">Administrator</span>
                        <?php elseif (empty($allRoles[$u['id']])): ?>
                            <span class="muted">No access</span>
                        <?php else: foreach ($allRoles[$u['id']] as $cid => $role): ?>
                            <span class="tag <?= $role === 'editor' ? 'tag-col' : '' ?>"><?= h($colNames[$cid] ?? '?') ?>: <?= h(ROLES[$role]) ?></span>
                        <?php endforeach; endif; ?>
                        <?php if ($u['can_audit']): ?><span class="tag">Audit</span><?php endif; ?>
                    </td>
                    <td class="row-actions">
                        <a class="btn btn-sm" href="<?= h(url('admin/users', ['edit' => (int)$u['id']])) ?>">Edit</a>
                        <?php if ((int)$u['id'] !== (int)$me['id']): ?>
                            <form method="post" class="inline" data-confirm="Delete user “<?= h($u['username']) ?>”?">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                                <button class="btn btn-sm btn-danger" type="submit">Delete</button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <div class="card">
        <h2><?= $form['id'] ? 'Edit user' : 'New user' ?></h2>
        <?php foreach ($errors as $e): ?><div class="alert alert-error"><?= h($e) ?></div><?php endforeach; ?>
        <form method="post" class="form" autocomplete="off">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" value="<?= (int)$form['id'] ?>">
            <label>Username * <input type="text" name="username" value="<?= h($form['username']) ?>" required autocapitalize="none"></label>
            <label>Display name <input type="text" name="display_name" value="<?= h((string)$form['display_name']) ?>" maxlength="100" placeholder="e.g. Pol Muller"></label>
            <label>E-mail <input type="email" name="email" value="<?= h((string)$form['email']) ?>" autocapitalize="none" placeholder="can also be used to log in"></label>
            <label><?= $form['id'] ? 'New password (leave empty to keep)' : 'Password *' ?>
                <input type="password" name="password" minlength="<?= PASSWORD_MIN_LENGTH ?>" autocomplete="new-password"<?= $form['id'] ? '' : ' required' ?>>
            </label>
            <label class="check"><input type="checkbox" name="is_admin" id="is_admin" value="1"<?= $form['is_admin'] ? ' checked' : '' ?>> Administrator (full access to everything)</label>
            <label class="check"><input type="checkbox" name="can_audit" value="1"<?= $form['can_audit'] ? ' checked' : '' ?>> Audit (can see item history and the audit log)</label>

            <fieldset id="roles">
                <legend>Collection access</legend>
                <?php if (!$collections): ?>
                    <p class="muted small">No collections yet. <a href="<?= ROOT ?>admin/collections">Create one</a> first.</p>
                <?php else: ?>
                    <table class="table roles-table">
                        <?php foreach ($collections as $c): $cur = $formRoles[(int)$c['id']] ?? ''; ?>
                            <tr>
                                <td><?= h($c['name']) ?></td>
                                <td>
                                    <select name="role[<?= (int)$c['id'] ?>]">
                                        <option value="">No access</option>
                                        <?php foreach (ROLES as $k => $label): ?>
                                            <option value="<?= $k ?>"<?= $cur === $k ? ' selected' : '' ?>><?= h($label) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </table>
                    <p class="muted small">Viewers can browse and export; editors can also add, edit and delete items.</p>
                <?php endif; ?>
            </fieldset>

            <div class="form-actions">
                <button class="btn btn-primary" type="submit">Save</button>
                <?php if ($form['id']): ?><a class="btn btn-ghost" href="<?= ROOT ?>admin/users">Cancel</a><?php endif; ?>
            </div>
        </form>
    </div>
</div>
<script>
    (function () {
        const cb = document.getElementById('is_admin'), roles = document.getElementById('roles');
        const sync = () => roles.hidden = cb.checked;
        cb.addEventListener('change', sync);
        sync();
    })();
</script>
<?php layout_footer();
