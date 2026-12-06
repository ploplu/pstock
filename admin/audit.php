<?php
require __DIR__ . '/../lib/bootstrap.php';
require_login();
if (!can_audit()) {
    forbidden('The audit log is only available to users with the audit right.');
}

// Audit log: who changed what, newest first, with filters. Users with the audit right see it; only admins can purge.

if (is_post() && ($_POST['action'] ?? '') === 'purge' && is_admin()) {
    $n = q("DELETE FROM audit_log WHERE created_at < datetime('now', 'localtime', '-1 year')")->rowCount();
    flash("$n audit entries older than one year deleted.");
    redirect(url('admin/audit'));
}

$f = [
    'user'   => (int)($_GET['user'] ?? 0),
    'entity' => isset(AUDIT_ENTITIES[$_GET['entity'] ?? '']) ? $_GET['entity'] : '',
    'action' => isset(AUDIT_ACTIONS[$_GET['action'] ?? '']) ? $_GET['action'] : '',
    'from'   => valid_date((string)($_GET['from'] ?? '')) ? $_GET['from'] : '',
    'to'     => valid_date((string)($_GET['to'] ?? '')) ? $_GET['to'] : '',
    'q'      => trim((string)($_GET['q'] ?? '')),
    'id'     => (int)($_GET['id'] ?? 0), // entries of one record (used with entity, e.g. from an item's history)
];
$where = ['1'];
$params = [];
if ($f['user']) { $where[] = 'a.user_id = ?'; $params[] = $f['user']; }
if ($f['entity']) { $where[] = 'a.entity = ?'; $params[] = $f['entity']; }
if ($f['action']) { $where[] = 'a.action = ?'; $params[] = $f['action']; }
if ($f['from']) { $where[] = 'a.created_at >= ?'; $params[] = $f['from'] . ' 00:00:00'; }
if ($f['to']) { $where[] = 'a.created_at <= ?'; $params[] = $f['to'] . ' 23:59:59'; }
if ($f['q'] !== '') { $where[] = '(a.label LIKE ? OR a.changes LIKE ?)'; $params[] = '%' . $f['q'] . '%'; $params[] = '%' . $f['q'] . '%'; }
if ($f['id']) { $where[] = 'a.entity_id = ?'; $params[] = $f['id']; }
$whereSql = implode(' AND ', $where);

$perPage = 50;
$total = (int)q("SELECT COUNT(*) FROM audit_log a WHERE $whereSql", $params)->fetchColumn();
$pages = max(1, (int)ceil($total / $perPage));
$page = min(max(1, (int)($_GET['page'] ?? 1)), $pages);
$rows = q("SELECT a.*, u.username AS cur_username, u.display_name, u.email FROM audit_log a LEFT JOIN users u ON u.id = a.user_id
           WHERE $whereSql ORDER BY a.id DESC LIMIT $perPage OFFSET " . (($page - 1) * $perPage), $params)->fetchAll();
$users = q('SELECT id, username, display_name FROM users ORDER BY username COLLATE NOCASE')->fetchAll();

/** Link to the record if it still exists. */
function audit_link(array $r): string
{
    $label = h($r['label'] !== null && $r['label'] !== '' ? $r['label'] : '—');
    $id = $r['entity_id'] !== null ? (int)$r['entity_id'] : 0;
    if ($r['action'] === 'delete' || !$id) {
        return $label;
    }
    $links = [
        'item'       => ['items', 'item'],
        'location'   => ['locations', 'locations'],
    ];
    if (is_admin()) { // the other records are edited in the admin area
        $links += [
            'item_category' => ['item_categories', 'admin/categories'],
            'item_type'     => ['item_types', 'admin/types'],
            'custom_field' => ['custom_fields', 'admin/fields'],
            'collection' => ['collections', 'admin/collections'],
            'user'       => ['users', 'admin/users'],
            'theme'      => ['themes', 'admin/themes'],
        ];
    }
    $exists = $links[$r['entity']] ?? null;
    if ($exists && q("SELECT 1 FROM {$exists[0]} WHERE id = ?", [$id])->fetchColumn()) {
        // items and locations open their page, admin records their edit form
        return '<a href="' . h(url($exists[1], [str_starts_with($exists[1], 'admin/') ? 'edit' : 'id' => $id])) . '">' . $label . '</a>';
    }
    return $label;
}

layout_header('Audit log', 'admin-audit');
?>
<div class="page-head">
    <div>
        <h1>Audit log <span class="count"><?= $total ?></span></h1>
        <p class="muted">Every change with the user who made it. Passwords are never recorded.</p>
    </div>
    <?php if (is_admin()): ?>
        <form method="post" class="inline" data-confirm="Delete all audit entries older than one year?">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="purge">
            <button class="btn" type="submit">Delete entries older than 1 year</button>
        </form>
    <?php endif; ?>
</div>

<form method="get" class="filters card">
    <select name="user">
        <option value="">All users</option>
        <?php foreach ($users as $u): ?>
            <option value="<?= (int)$u['id'] ?>"<?= $f['user'] === (int)$u['id'] ? ' selected' : '' ?>><?= h(user_display_name($u)) ?></option>
        <?php endforeach; ?>
    </select>
    <select name="entity">
        <option value="">Everything</option>
        <?php foreach (AUDIT_ENTITIES as $k => $label): ?>
            <option value="<?= $k ?>"<?= $f['entity'] === $k ? ' selected' : '' ?>><?= h($label) ?></option>
        <?php endforeach; ?>
    </select>
    <select name="action">
        <option value="">All actions</option>
        <?php foreach (AUDIT_ACTIONS as $k => $label): ?>
            <option value="<?= $k ?>"<?= $f['action'] === $k ? ' selected' : '' ?>><?= h($label) ?></option>
        <?php endforeach; ?>
    </select>
    <input type="date" name="from" value="<?= h($f['from']) ?>" title="From" aria-label="From">
    <input type="date" name="to" value="<?= h($f['to']) ?>" title="To" aria-label="To">
    <input type="search" name="q" value="<?= h($f['q']) ?>" placeholder="Search name or value…">
    <?php if ($f['id']): ?><input type="hidden" name="id" value="<?= $f['id'] ?>"><?php endif; ?>
    <button class="btn" type="submit">Filter</button>
    <?php if (array_filter($f)): ?><a class="btn btn-ghost" href="<?= ROOT ?>admin/audit">Reset</a><?php endif; ?>
</form>

<div class="card table-wrap">
    <?php if (!$rows): ?>
        <p class="muted">No entries<?= array_filter($f) ? ' for these filters' : ' yet' ?>.</p>
    <?php else: ?>
        <table class="table audit-table">
            <thead><tr><th>When</th><th>Who</th><th>What</th><th>Changes</th></tr></thead>
            <tbody>
            <?php foreach ($rows as $r):
                $changes = json_decode((string)$r['changes'], true) ?: [];
                $who = $r['user_id'] && $r['cur_username'] !== null
                    ? ['username' => $r['cur_username'], 'display_name' => $r['display_name'], 'email' => $r['email']]
                    : ['username' => (string)$r['username'], 'display_name' => $r['username'], 'email' => null]; ?>
                <tr>
                    <td class="nowrap small"><?= h(substr($r['created_at'], 0, 16)) ?></td>
                    <td class="nowrap"><span class="user-cell"><?= user_avatar($who, 24) ?><span><?= h(user_display_name($who)) ?></span></span></td>
                    <td><span class="audit-action audit-<?= h($r['action']) ?>"><?= h(AUDIT_ACTIONS[$r['action']] ?? $r['action']) ?></span>
                        <span class="muted small"><?= h(AUDIT_ENTITIES[$r['entity']] ?? $r['entity']) ?></span><br><?= audit_link($r) ?></td>
                    <td class="audit-changes">
                        <?php if ($changes): ?>
                            <?php $shown = 0; foreach ($changes as $field => $pair): $shown++; if ($shown === 6): ?><details><summary class="small"><?= count($changes) - 5 ?> more</summary><?php endif; ?>
                                <div><span class="muted"><?= h((string)$field) ?>:</span>
                                    <?php if (is_array($pair) && (string)$pair[0] !== '' && (string)$pair[1] !== ''): ?>
                                        <del><?= h(mb_strimwidth((string)$pair[0], 0, 120, '…')) ?></del> → <ins><?= h(mb_strimwidth((string)$pair[1], 0, 120, '…')) ?></ins>
                                    <?php elseif (is_array($pair) && (string)$pair[1] !== ''): ?>
                                        <ins><?= h(mb_strimwidth((string)$pair[1], 0, 120, '…')) ?></ins>
                                    <?php elseif (is_array($pair)): ?>
                                        <del><?= h(mb_strimwidth((string)$pair[0], 0, 120, '…')) ?></del>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; if (count($changes) > 5): ?></details><?php endif; ?>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<?php if ($pages > 1): ?>
    <nav class="pager">
        <?php for ($p = max(1, $page - 5); $p <= min($pages, $page + 5); $p++): ?>
            <a class="<?= $p === $page ? 'active' : '' ?>" href="<?= h(query_with(['page' => $p])) ?>"><?= $p ?></a>
        <?php endfor; ?>
    </nav>
<?php endif; ?>
<?php layout_footer();
