<?php
require __DIR__ . '/../lib/bootstrap.php';
require_admin();

// Colour themes: plain CSS loaded after assets/style.css. Users choose one in My account, else the site default applies.

$errors = [];

if (is_post()) {
    $action = $_POST['action'] ?? '';
    $id = (int)($_POST['id'] ?? 0);
    $theme = $id ? q('SELECT * FROM themes WHERE id = ?', [$id])->fetch() : null;

    if ($action === 'default' && $theme) {
        audit_setting('Default theme', (string)(q('SELECT name FROM themes WHERE id = ?', [default_theme_id()])->fetchColumn() ?: ''), $theme['name']);
        setting_set('default_theme', (string)$id);
        flash("“{$theme['name']}” is now the default theme.");
        redirect(url('admin/themes'));
    }

    if ($action === 'delete' && $theme) {
        if ((int)q('SELECT COUNT(*) FROM themes')->fetchColumn() <= 1) {
            flash('The last theme cannot be deleted.', 'error');
        } else {
            audit_record_delete('theme', $id, $theme['name']);
            q('DELETE FROM themes WHERE id = ?', [$id]); // users of this theme fall back to the default
            if (default_theme_id() === null) {
                setting_set('default_theme', (string)q('SELECT id FROM themes ORDER BY sort_order, name COLLATE NOCASE LIMIT 1')->fetchColumn());
            }
            flash("Theme “{$theme['name']}” deleted.");
        }
        redirect(url('admin/themes'));
    }

    if ($action === 'save') {
        $name = mb_substr(post_str('name'), 0, 60);
        $css = str_replace("\r\n", "\n", (string)($_POST['css'] ?? ''));
        $order = post_str('sort_order');
        if ($name === '') {
            $errors[] = 'Name is required.';
        } elseif (q('SELECT 1 FROM themes WHERE name = ? COLLATE NOCASE AND id != ?', [$name, $id])->fetchColumn()) {
            $errors[] = 'Another theme already has this name.';
        }
        if ($id && !$theme) {
            $errors[] = 'Theme not found.';
        }
        if (strlen($css) > 200000) {
            $errors[] = 'The CSS is too long (max. 200 KB).';
        }
        if (!$errors) {
            if ($order === '') {
                $order = $theme ? (int)$theme['sort_order'] : (int)q('SELECT COALESCE(MAX(sort_order), 0) + 10 FROM themes')->fetchColumn();
            }
            $before = $id ? audit_snapshot('theme', $id) : [];
            if ($id) {
                q('UPDATE themes SET name = ?, css = ?, sort_order = ? WHERE id = ?', [$name, $css, (int)$order, $id]);
            } else {
                q('INSERT INTO themes (name, css, sort_order) VALUES (?, ?, ?)', [$name, $css, (int)$order]);
                $id = (int)db()->lastInsertId();
            }
            audit_record('theme', $id, $name, $before);
            flash("Theme “{$name}” saved.");
            redirect(url('admin/themes', ['edit' => $id]));
        }
        $form = ['id' => $id, 'name' => $name, 'css' => $css, 'sort_order' => $order];
    }
}

if (!isset($form)) {
    $editId = (int)($_GET['edit'] ?? 0);
    $copyId = (int)($_GET['copy'] ?? 0);
    if ($editId && ($row = q('SELECT * FROM themes WHERE id = ?', [$editId])->fetch())) {
        $form = $row;
    } elseif ($copyId && ($row = q('SELECT * FROM themes WHERE id = ?', [$copyId])->fetch())) {
        $form = ['id' => 0, 'name' => $row['name'] . ' (copy)', 'css' => $row['css'], 'sort_order' => ''];
    } else {
        $form = ['id' => 0, 'name' => '', 'css' => THEME_LIGHT_CSS, 'sort_order' => ''];
    }
}

$themes = themes_all();
$default = default_theme_id();
$users = q('SELECT theme_id, COUNT(*) FROM users WHERE theme_id IS NOT NULL GROUP BY theme_id')->fetchAll(PDO::FETCH_KEY_PAIR);

layout_header('Themes', 'admin-themes');
?>
<div class="page-head">
    <div>
        <h1>Themes</h1>
        <p class="muted">CSS loaded after the standard stylesheet. Usually a theme only sets the colour variables of <code class="code">:root</code>.
            Users pick their theme in <a href="<?= ROOT ?>account">My account</a>.</p>
    </div>
</div>

<div class="grid-side grid-side-wide">
    <div class="card">
        <h2><?= $form['id'] ? 'Edit theme' : 'New theme' ?></h2>
        <?php foreach ($errors as $e): ?><div class="alert alert-error"><?= h($e) ?></div><?php endforeach; ?>
        <form method="post" class="form" id="theme-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" value="<?= (int)$form['id'] ?>">
            <div class="form-grid">
                <label>Name * <input type="text" name="name" value="<?= h($form['name']) ?>" maxlength="60" required></label>
                <label>Sort order <input type="number" name="sort_order" value="<?= h((string)$form['sort_order']) ?>" placeholder="automatic (at the end)"></label>
            </div>
            <label>CSS
                <textarea name="css" id="theme-css" class="code-area" rows="24" spellcheck="false"><?= h($form['css']) ?></textarea>
            </label>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit">Save</button>
                <button class="btn" type="button" id="theme-preview">Preview on this page</button>
                <?php if ($form['id'] || isset($_GET['copy'])): ?><a class="btn btn-ghost" href="<?= ROOT ?>admin/themes">Cancel</a><?php endif; ?>
            </div>
        </form>
    </div>

    <div class="card table-wrap">
        <table class="table">
            <thead><tr><th>Theme</th><th>Users</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($themes as $t): $tid = (int)$t['id']; ?>
                <tr<?= (int)$form['id'] === $tid ? ' class="row-active"' : '' ?>>
                    <td><a href="<?= h(url('admin/themes', ['edit' => $tid])) ?>"><?= h($t['name']) ?></a>
                        <?php if ($tid === $default): ?><span class="tag tag-sm">Default</span><?php endif; ?></td>
                    <td><?= (int)($users[$tid] ?? 0) ?></td>
                    <td class="row-actions">
                        <?php if ($tid !== $default): ?>
                            <form method="post" class="inline">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="default">
                                <input type="hidden" name="id" value="<?= $tid ?>">
                                <button class="btn btn-sm" type="submit" title="Use for users who haven't chosen a theme">Make default</button>
                            </form>
                        <?php endif; ?>
                        <a class="btn btn-sm" href="<?= h(url('admin/themes', ['copy' => $tid])) ?>" title="New theme based on this one">Copy</a>
                        <?php if (count($themes) > 1): ?>
                            <form method="post" class="inline" data-confirm="Delete theme “<?= h($t['name']) ?>”? Its users get the default theme.">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?= $tid ?>">
                                <button class="btn btn-sm btn-danger" type="submit">Delete</button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <p><a class="btn btn-sm" href="<?= ROOT ?>admin/themes">+ New theme</a></p>
    </div>
</div>
<script>
    // Preview: apply the edited CSS to this page instead of the current theme (until the page is reloaded)
    (function () {
        const area = document.getElementById('theme-css');
        let style = document.getElementById('theme');
        document.getElementById('theme-preview').addEventListener('click', () => {
            if (!style) {
                style = document.createElement('style');
                style.id = 'theme';
                document.head.appendChild(style);
            }
            style.textContent = area.value;
        });
    })();
</script>
<?php layout_footer();
