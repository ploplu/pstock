<?php
require __DIR__ . '/lib/bootstrap.php';
require_login();

// Activity (/activity): what happened to the items lately — new, moved, quantity changed, lent and returned,
// missing and found, retired, journal entries, deleted, other changes. Read from the change history (audit_log),
// limited to the collections the user may see (or the active one). Filter by period, person and kind.

const ACTIVITY_KINDS = [
    'new'      => ['✚', 'New'],
    'moved'    => ['📍', 'Moved'],
    'quantity' => ['🔢', 'Quantity changed'],
    'lent'     => ['🤝', 'Lent'],
    'returned' => ['↩', 'Returned'],
    'missing'  => ['⚠', 'Missing'],
    'found'    => ['✓', 'Found'],
    'retired'  => ['📤', 'Retired'],
    'journal'  => ['📓', 'Journal'],
    'deleted'  => ['🗑', 'Deleted'],
    'changed'  => ['✎', 'Changed'],
];
const ACTIVITY_DAYS = [7 => 'Last 7 days', 30 => 'Last 30 days', 90 => 'Last 3 months', 365 => 'Last 12 months'];

/** Sort one item entry of the change history into a kind, with a short detail text. */
function activity_classify(array $r): array
{
    $c = json_decode((string)$r['changes'], true) ?: [];
    $pair = fn(string $k): array => is_array($c[$k] ?? null) ? [(string)$c[$k][0], (string)$c[$k][1]] : ['', ''];
    $arrow = fn(array $p): string => trim(($p[0] !== '' ? $p[0] : '—') . ' → ' . ($p[1] !== '' ? $p[1] : '—'));
    switch ($r['action']) {
        case 'create':
        case 'import':
            return ['new', $pair('Location')[1]];
        case 'delete':
            return ['deleted', ''];
        case 'restore':
            return ['changed', 'Restored'];
    }
    if (isset($c['Retired'])) {
        $p = $pair('Retired');
        return $p[1] !== '' ? ['retired', $p[1]] : ['changed', 'Back in use'];
    }
    if (isset($c['Missing'])) {
        $p = $pair('Missing');
        return $p[1] !== '' ? ['missing', ''] : ['found', $pair('Location')[1]];
    }
    if (isset($c['Lent to'])) {
        $p = $pair('Lent to');
        return $p[0] === '' ? ['lent', $p[1]] : ['returned', preg_replace('/ since .*$/', '', $p[0])];
    }
    if (isset($c['Location']) || isset($c['Collection'])) {
        return ['moved', $arrow($pair(isset($c['Location']) ? 'Location' : 'Collection'))];
    }
    if (isset($c['Quantity']) && count($c) <= 2) {
        return ['quantity', $arrow($pair('Quantity'))];
    }
    if (isset($c['Journal'])) {
        $p = $pair('Journal');
        return ['journal', $p[1] !== '' ? $p[1] : $p[0]];
    }
    return ['changed', audit_summary($r['changes'])];
}

$days = isset(ACTIVITY_DAYS[(int)($_GET['days'] ?? 0)]) ? (int)$_GET['days'] : 7;
$userF = (int)($_GET['user'] ?? 0);
$kindF = isset(ACTIVITY_KINDS[$_GET['kind'] ?? '']) ? $_GET['kind'] : '';
$since = date('Y-m-d 00:00:00', strtotime('-' . ($days - 1) . ' days'));

// the collections whose items the user may see
$ac = active_collection_id();
if ($ac) {
    $scope = 'a.collection_id = ' . (int)$ac;
} elseif (is_admin()) {
    $scope = '1';
} else {
    $ids = readable_collection_ids();
    $scope = $ids ? 'a.collection_id IN (' . implode(',', array_map('intval', $ids)) . ')' : '0';
}
$base = "FROM audit_log a WHERE a.entity = 'item' AND a.created_at >= ? AND $scope";

$people = q("SELECT a.user_id, MAX(a.username) AS username, COUNT(*) AS n $base AND a.user_id IS NOT NULL GROUP BY a.user_id", [$since])->fetchAll();
$names = array_map(fn($u) => $u['name'], people_all());
usort($people, fn($x, $y) => strnatcasecmp($names[(int)$x['user_id']] ?? $x['username'], $names[(int)$y['user_id']] ?? $y['username']));

$params = [$since];
$userSql = '';
if ($userF) {
    $userSql = ' AND a.user_id = ?';
    $params[] = $userF;
}
$rows = q("SELECT a.* $base$userSql ORDER BY a.id DESC LIMIT 5000", $params)->fetchAll();

// classify, count per kind, then keep the chosen kind
$counts = array_fill_keys(array_keys(ACTIVITY_KINDS), 0);
$entries = [];
foreach ($rows as $r) {
    [$kind, $detail] = activity_classify($r);
    $counts[$kind]++;
    if ($kindF === '' || $kindF === $kind) {
        $entries[] = $r + ['kind' => $kind, 'detail' => $detail];
    }
}
$total = count($entries);
$entries = array_slice($entries, 0, 500);
$itemIds = array_values(array_unique(array_map(fn($e) => (int)$e['entity_id'], $entries)));
$exists = $itemIds ? array_flip(array_map('intval', q('SELECT id FROM items WHERE id IN (' . implode(',', $itemIds) . ')')->fetchAll(PDO::FETCH_COLUMN))) : [];
$byDay = [];
foreach ($entries as $e) {
    $byDay[substr($e['created_at'], 0, 10)][] = $e;
}
$link = fn(array $over): string => url('activity', [], array_merge(['days' => $days !== 7 ? $days : null, 'user' => $userF ?: null, 'kind' => $kindF], $over));
$today = date('Y-m-d');
$yesterday = date('Y-m-d', strtotime('-1 day'));

layout_header('Activity', 'activity');
?>
<div class="page-head">
    <div>
        <h1>Activity</h1>
        <p class="muted">What happened to the items lately, from the change history.</p>
    </div>
</div>

<form method="get" class="card filters">
    <select name="days" aria-label="Period" onchange="this.form.submit()">
        <?php foreach (ACTIVITY_DAYS as $d => $label): ?><option value="<?= $d ?>"<?= $d === $days ? ' selected' : '' ?>><?= h(t($label)) ?></option><?php endforeach; ?>
    </select>
    <select name="user" aria-label="Person" onchange="this.form.submit()">
        <option value="0">Everyone</option>
        <?php foreach ($people as $u): ?>
            <option value="<?= (int)$u['user_id'] ?>"<?= (int)$u['user_id'] === $userF ? ' selected' : '' ?> translate="no"><?= h($names[(int)$u['user_id']] ?? (string)$u['username']) ?> (<?= (int)$u['n'] ?>)</option>
        <?php endforeach; ?>
    </select>
    <?php if ($kindF !== ''): ?><input type="hidden" name="kind" value="<?= h($kindF) ?>"><?php endif; ?>
    <noscript><button class="btn btn-sm" type="submit">Show</button></noscript>
</form>

<div class="activity-kinds">
    <a class="activity-kind<?= $kindF === '' ? ' is-active' : '' ?>" href="<?= h($link(['kind' => null])) ?>"><span>All</span> <strong><?= count($rows) ?></strong></a>
    <?php foreach (ACTIVITY_KINDS as $k => [$icon, $label]): if (!$counts[$k] && $kindF !== $k) continue; ?>
        <a class="activity-kind<?= $kindF === $k ? ' is-active' : '' ?>" href="<?= h($link(['kind' => $k])) ?>"><span aria-hidden="true"><?= $icon ?></span> <span><?= h(t($label)) ?></span> <strong><?= $counts[$k] ?></strong></a>
    <?php endforeach; ?>
</div>

<?php if (!$entries): ?>
    <div class="card empty"><p class="muted">Nothing happened in this period.</p></div>
<?php else: ?>
    <?php foreach ($byDay as $day => $list): ?>
        <div class="card table-wrap activity-day">
            <h2><?php if ($day === $today): ?>Today<?php elseif ($day === $yesterday): ?>Yesterday<?php else: ?><?= h(t(date('l', strtotime($day)))) ?><?php endif; ?>
                <span class="muted small" translate="no"><?= h($day) ?></span> <span class="count"><?= count($list) ?></span></h2>
            <table class="table">
                <tbody>
                <?php foreach ($list as $e): [$icon, $label] = ACTIVITY_KINDS[$e['kind']]; $id = (int)$e['entity_id']; ?>
                    <tr>
                        <td class="nowrap muted small" translate="no"><?= h(substr($e['created_at'], 11, 5)) ?></td>
                        <td class="nowrap"><span aria-hidden="true"><?= $icon ?></span> <?= h(t($label)) ?></td>
                        <td><?= isset($exists[$id]) ? '<a href="' . h(url('item', ['id' => $id])) . '" translate="no">' . h((string)$e['label']) . '</a>' : '<span translate="no">' . h((string)$e['label']) . '</span>' ?>
                            <?php if ($e['detail'] !== ''): ?><div class="muted small" translate="no"><?= h(mb_strimwidth($e['detail'], 0, 140, '…')) ?></div><?php endif; ?></td>
                        <td class="nowrap muted small" translate="no"><?= h($names[(int)$e['user_id']] ?? (string)$e['username']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endforeach; ?>
    <?php if ($total > count($entries)): ?><p class="muted small"><?= h(t('Showing the newest {n} entries.', ['n' => count($entries)])) ?></p><?php endif; ?>
<?php endif; ?>
<?php layout_footer();
