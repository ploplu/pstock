<?php
require __DIR__ . '/../lib/bootstrap.php';
require_admin();

// Tags of all items: rename (renaming onto an existing tag merges the two), merge several into one, delete from all items.
// Every changed item gets an audit entry, like a bulk edit.

/** Items carrying a tag. */
function tag_item_ids(int $tagId): array
{
    return array_map('intval', q('SELECT item_id FROM item_tags WHERE tag_id = ?', [$tagId])->fetchAll(PDO::FETCH_COLUMN));
}

/** Put the items of the source tags on the target tag (created if needed), then remove the sources. Returns the changed items. */
function tags_merge_into(array $sourceIds, string $target): int
{
    $befores = [];
    foreach ($sourceIds as $sid) {
        foreach (tag_item_ids($sid) as $iid) {
            $befores[$iid] ??= item_snapshot($iid);
        }
    }
    q('INSERT OR IGNORE INTO tags (name) VALUES (?)', [$target]);
    $tid = (int)q('SELECT id FROM tags WHERE name = ?', [$target])->fetchColumn();
    // keep the spelling typed now ("Tools" → "tools" changes the case of the existing tag too)
    q('UPDATE tags SET name = ? WHERE id = ?', [$target, $tid]);
    foreach ($sourceIds as $sid) {
        if ((int)$sid === $tid) {
            continue;
        }
        q('INSERT OR IGNORE INTO item_tags (item_id, tag_id) SELECT item_id, ? FROM item_tags WHERE tag_id = ?', [$tid, (int)$sid]);
        q('DELETE FROM tags WHERE id = ?', [(int)$sid]); // its item_tags go by cascade
    }
    $changed = 0;
    foreach ($befores as $iid => $before) {
        if ($diff = audit_diff($before, item_snapshot($iid))) {
            audit('update', 'item', $iid, $before['Name'] ?? '', $diff, item_collection_of($iid));
            $changed++;
        }
    }
    return $changed;
}

if (is_post()) {
    $action = $_POST['action'] ?? '';
    $pdo = db();
    if ($action === 'rename') {
        $tag = q('SELECT * FROM tags WHERE id = ?', [(int)($_POST['id'] ?? 0)])->fetch();
        $name = trim(preg_replace('/[,#]+/', ' ', (string)($_POST['name'] ?? '')));
        $name = mb_substr(preg_replace('/\s+/u', ' ', $name), 0, 60);
        if ($tag && $name !== '' && $name !== $tag['name']) {
            $pdo->beginTransaction();
            $n = tags_merge_into([(int)$tag['id']], $name);
            $pdo->commit();
            flash(t('Tag “{name}” is now “{k}” ({n} item(s) changed).', ['name' => $tag['name'], 'k' => $name, 'n' => $n]));
        }
    } elseif ($action === 'merge') {
        $ids = array_map('intval', (array)($_POST['ids'] ?? []));
        $target = trim((string)($_POST['target'] ?? ''));
        if (count($ids) < 2 || $target === '') {
            flash(t('Tick at least two tags and choose the name to keep.'), 'error');
        } else {
            $pdo->beginTransaction();
            $n = tags_merge_into($ids, mb_substr($target, 0, 60));
            $pdo->commit();
            flash(t('Tags merged into “{name}” ({n} item(s) changed).', ['name' => $target, 'n' => $n]));
        }
    } elseif ($action === 'delete') {
        $tag = q('SELECT * FROM tags WHERE id = ?', [(int)($_POST['id'] ?? 0)])->fetch();
        if ($tag) {
            $pdo->beginTransaction();
            $befores = [];
            foreach (tag_item_ids((int)$tag['id']) as $iid) {
                $befores[$iid] = item_snapshot($iid);
            }
            q('DELETE FROM tags WHERE id = ?', [(int)$tag['id']]);
            foreach ($befores as $iid => $before) {
                audit_item_update($iid, $before);
            }
            $pdo->commit();
            flash(t('Tag “{name}” removed from {n} item(s).', ['name' => $tag['name'], 'n' => count($befores)]));
        }
    }
    redirect(url('admin/tags'));
}

$tags = q('SELECT t.id, t.name, COUNT(it.item_id) AS n FROM tags t LEFT JOIN item_tags it ON it.tag_id = t.id GROUP BY t.id ORDER BY t.name COLLATE NOCASE')->fetchAll();
// tags that look alike (same letters ignoring case, spaces, - and _), to hint at merging
$norm = fn(string $s) => preg_replace('/[\s_\-]+/u', '', mb_strtolower($s));
$similar = [];
foreach ($tags as $t) {
    $similar[$norm($t['name'])][] = $t['name'];
}
$similar = array_filter($similar, fn($g) => count($g) > 1);

layout_header('Tags', 'admin-tags');
?>
<div class="page-head">
    <div>
        <h1>Tags <span class="count"><?= count($tags) ?></span></h1>
        <p class="muted">Rename, merge or remove tags on all items at once. Renaming a tag to the name of another tag merges them.</p>
    </div>
</div>

<?php if ($similar): ?>
    <div class="alert alert-warning small"><span>Tags that look alike</span>: <?= h(implode(' · ', array_map(fn($g) => implode(' / ', $g), $similar))) ?></div>
<?php endif; ?>

<form method="post" class="card table-wrap" id="tags-form" data-confirm-delete="<?= h(t('Remove the tag “{name}” from {n} item(s)?')) ?>">
    <?= csrf_field() ?>
    <?php if (!$tags): ?>
        <p class="muted">No tags yet. Tags are added on the items (comma separated).</p>
    <?php else: ?>
        <div class="tags-merge">
            <label>Merge the ticked tags into <input type="text" name="target" list="tag-names" maxlength="60" placeholder="name to keep" aria-label="Name to keep"></label>
            <datalist id="tag-names"><?php foreach ($tags as $t): ?><option value="<?= h($t['name']) ?>"><?php endforeach; ?></datalist>
            <button class="btn btn-sm" type="submit" name="action" value="merge">Merge</button>
        </div>
        <table class="table">
            <thead><tr><th class="packing-check"><span class="sr-only">Merge</span></th><th>Tag</th><th>Items</th><th>Rename</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($tags as $t): ?>
                <tr>
                    <td class="packing-check"><input type="checkbox" name="ids[]" value="<?= (int)$t['id'] ?>" aria-label="Merge <?= h($t['name']) ?>"></td>
                    <td><a class="tag tag-label" href="<?= h(url('items', [], ['tag' => $t['name']])) ?>">#<?= h($t['name']) ?></a></td>
                    <td><?= (int)$t['n'] ?></td>
                    <td><div class="tag-rename-row"><input type="text" class="tag-rename" data-id="<?= (int)$t['id'] ?>" value="<?= h($t['name']) ?>" maxlength="60" aria-label="New name for <?= h($t['name']) ?>">
                        <button class="btn btn-sm" type="button" data-rename="<?= (int)$t['id'] ?>">Rename</button></div></td>
                    <td><button class="btn btn-sm btn-danger" type="button" data-delete="<?= (int)$t['id'] ?>" data-name="<?= h($t['name']) ?>" data-n="<?= (int)$t['n'] ?>">Delete</button></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</form>
<form method="post" id="tag-action" hidden><?= csrf_field() ?><input type="hidden" name="action"><input type="hidden" name="id"><input type="hidden" name="name"></form>
<script>
// Rename / delete one tag (a separate small form, so the merge form keeps its ticks)
(function () {
    const f = document.getElementById('tag-action');
    const send = (action, id, name) => { f.elements.action.value = action; f.elements.id.value = id; f.elements.name.value = name || ''; f.submit(); };
    document.querySelectorAll('[data-rename]').forEach(b => b.addEventListener('click', () => {
        const input = document.querySelector('.tag-rename[data-id="' + b.dataset.rename + '"]');
        send('rename', b.dataset.rename, input.value);
    }));
    document.querySelectorAll('.tag-rename').forEach(i => i.addEventListener('keydown', e => {
        if (e.key === 'Enter') { e.preventDefault(); send('rename', i.dataset.id, i.value); }
    }));
    document.querySelectorAll('[data-delete]').forEach(b => b.addEventListener('click', () => {
        if (confirm(b.closest('form').dataset.confirmDelete.replace('{name}', b.dataset.name).replace('{n}', b.dataset.n))) send('delete', b.dataset.delete);
    }));
})();
</script>
<?php layout_footer();
