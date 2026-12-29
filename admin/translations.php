<?php
require __DIR__ . '/../lib/bootstrap.php';
require_admin();

// Translations of the interface (lib/i18n.php): edit the German and French texts. Edited texts are stored in the
// database (i18n_texts) and win over the built-in file lang/translations.php; "Download" writes both together as a
// new translations.php. "Collected" lists texts seen on pages that have no translation yet.

const I18N_PER_PAGE = 100;
$tab = in_array($_GET['tab'] ?? '', ['collected', 'names'], true) ? $_GET['tab'] : 'texts';

/** Names you typed yourself, by kind: categories, custom fields, location / item types, collections (shown in every language as typed, unless translated here). */
function i18n_own_names(): array
{
    $groups = [
        'Item categories' => 'SELECT name FROM item_categories',
        'Custom fields'   => 'SELECT DISTINCT name FROM custom_fields',
        'Location types'  => 'SELECT name FROM location_types',
        'Item types'      => 'SELECT name FROM item_types',
        'Collections'     => 'SELECT name FROM collections',
        'Dropdown options' => "SELECT options FROM custom_fields WHERE field_type = 'select'",
    ];
    $out = [];
    foreach ($groups as $label => $sql) {
        $names = [];
        foreach (q($sql)->fetchAll(PDO::FETCH_COLUMN) as $v) {
            foreach ($label === 'Dropdown options' ? preg_split('/\R/u', (string)$v) : [(string)$v] as $n) {
                if (trim($n) !== '') {
                    $names[trim($n)] = true;
                }
            }
        }
        $names = array_keys($names);
        natcasesort($names);
        $out[$label] = $names;
    }
    return $out;
}
$builtin = i18n_builtin();

/**
 * Save the posted rows: en[i], de[i], fr[i]. A value equal to the built-in one is not stored; a row without own values
 * is removed. Returns [en => [old, new]] for the audit log.
 */
function i18n_save_rows(array $en, array $de, array $fr, array $builtin): array
{
    $merged = i18n_merged();
    $changes = [];
    foreach ($en as $i => $text) {
        $text = trim((string)$text);
        if ($text === '' || !array_key_exists($i, $de) && !array_key_exists($i, $fr)) {
            continue;
        }
        $old = $merged[$text] ?? ['', ''];
        $new = [trim((string)($de[$i] ?? $old[0])), trim((string)($fr[$i] ?? $old[1]))];
        if ($new === [(string)$old[0], (string)$old[1]]) {
            continue;
        }
        // own values only where they differ from the built-in file
        $own = [];
        foreach ([0 => 'de', 1 => 'fr'] as $col => $code) {
            $own[$code] = $new[$col] !== '' && $new[$col] !== (string)($builtin[$text][$col] ?? '') ? $new[$col] : null;
        }
        if ($own['de'] === null && $own['fr'] === null) {
            q('DELETE FROM i18n_texts WHERE en = ?', [$text]);
        } else {
            q("INSERT INTO i18n_texts (en, de, fr, updated_by) VALUES (?, ?, ?, ?)
               ON CONFLICT(en) DO UPDATE SET de = excluded.de, fr = excluded.fr, updated_at = datetime('now', 'localtime'), updated_by = excluded.updated_by",
                [$text, $own['de'], $own['fr'], current_user()['id'] ?? null]);
        }
        q('DELETE FROM i18n_missing WHERE en = ?', [$text]);
        $changes[mb_substr($text, 0, 80)] = ['de: ' . $old[0] . ' / fr: ' . $old[1], 'de: ' . $new[0] . ' / fr: ' . $new[1]];
    }
    return $changes;
}

if (is_post()) {
    $action = $_POST['action'] ?? '';
    $back = url('admin/translations', [], array_filter(['tab' => $tab !== 'texts' ? $tab : null,
        'q' => $_GET['q'] ?? null, 'show' => $_GET['show'] ?? null, 'page' => $_GET['page'] ?? null]));

    if ($action === 'save' || $action === 'add') {
        $en = (array)($_POST['en'] ?? []);
        $de = (array)($_POST['de'] ?? []);
        $fr = (array)($_POST['fr'] ?? []);
        if ($action === 'add' && trim((string)($en[0] ?? '')) === '') {
            flash('Enter the English text.', 'error');
            redirect($back);
        }
        // a reset button: forget the edited values of that row
        if (isset($_POST['reset'])) {
            $text = (string)($en[(string)$_POST['reset']] ?? '');
            if ($text !== '' && isset(i18n_overrides()[$text])) {
                q('DELETE FROM i18n_texts WHERE en = ?', [$text]);
                audit('setting', 'setting', null, 'Translations', [mb_substr($text, 0, 80) => ['edited', 'built-in']]);
                flash('Back to the built-in translation.');
            }
            redirect($back);
        }
        $changes = i18n_save_rows($en, $de, $fr, $builtin);
        // collected texts: ignore ticked ones
        $ignored = 0;
        foreach ((array)($_POST['ignore'] ?? []) as $i => $on) {
            if (isset($en[$i])) {
                $ignored += q('UPDATE i18n_missing SET ignored = 1 WHERE en = ?', [(string)$en[$i]])->rowCount();
            }
        }
        if ($changes) {
            audit('setting', 'setting', null, 'Translations', $changes);
        }
        flash(($changes ? count($changes) . ' text(s) saved.' : 'Nothing changed.') . ($ignored ? " $ignored text(s) ignored." : ''), $changes || $ignored ? 'success' : 'warning');
        redirect($back);
    }
    if ($action === 'collect') {
        $on = !empty($_POST['on']) ? '1' : '0';
        audit_setting('Collect untranslated texts', setting_get('i18n_collect', '0') === '1' ? 'on' : 'off', $on === '1' ? 'on' : 'off');
        setting_set('i18n_collect', $on);
        flash($on === '1' ? 'Collecting is on: browse the site in German or French, the texts without translation appear here.' : 'Collecting is off.');
        redirect($back);
    }
    if ($action === 'clear_collected') {
        q(!empty($_POST['ignored']) ? 'DELETE FROM i18n_missing WHERE ignored = 1' : 'DELETE FROM i18n_missing WHERE ignored = 0');
        flash(!empty($_POST['ignored']) ? 'The ignored texts are forgotten: they can be collected again.' : 'The list is cleared.');
        redirect($back);
    }
}

// Download the merged dictionary as a new lang/translations.php
if (($_GET['download'] ?? '') === '1') {
    $out = "<?php\n// Interface translations (lib/i18n.php): English => [German, French]. Exported from Admin → Translations on " . date('Y-m-d H:i') . ".\n"
        . "// Keys are the English texts without trailing punctuation. {n} matches a number, any other {name} any text.\nreturn [\n";
    $merged = i18n_merged();
    $exp = fn(string $s) => "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $s) . "'";
    foreach ($merged as $en => [$de, $fr]) {
        $out .= '    ' . $exp((string)$en) . ' => [' . $exp((string)$de) . ', ' . $exp((string)$fr) . "],\n";
    }
    $out .= "];\n";
    header('Content-Type: application/x-php; charset=utf-8');
    header('Content-Disposition: attachment; filename="translations.php"');
    echo $out;
    exit;
}

$over = i18n_overrides();
$merged = i18n_merged();
$collectOn = setting_get('i18n_collect', '0') === '1';
$collectedCount = (int)q('SELECT COUNT(*) FROM i18n_missing WHERE ignored = 0')->fetchColumn();
$ignoredCount = (int)q('SELECT COUNT(*) FROM i18n_missing WHERE ignored = 1')->fetchColumn();

layout_header('Translations', 'admin-translations');
?>
<div class="page-head">
    <div>
        <h1>Translations</h1>
        <p class="muted">The German and French texts of the site. Users choose their language in My account.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= h(url('admin/translations', [], ['download' => 1])) ?>" title="Built-in and edited texts together, as lang/translations.php">Download translations.php</a>
    </div>
</div>

<nav class="seg" aria-label="Translations">
    <a href="<?= h(url('admin/translations')) ?>" class="<?= $tab === 'texts' ? 'active' : '' ?>">Texts <span class="count"><?= count($merged) ?></span></a>
    <a href="<?= h(url('admin/translations', [], ['tab' => 'names'])) ?>" class="<?= $tab === 'names' ? 'active' : '' ?>">Your names</a>
    <a href="<?= h(url('admin/translations', [], ['tab' => 'collected'])) ?>" class="<?= $tab === 'collected' ? 'active' : '' ?>">Collected <span class="count"><?= $collectedCount ?></span></a>
</nav>

<?php if ($tab === 'names'): $groups = i18n_own_names(); $i = 0; ?>
    <form method="post" class="card table-wrap i18n-form" id="i18n-form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save">
        <div class="card-head"><h2>Your names</h2><button class="btn btn-primary" type="submit">Save changes</button></div>
        <p class="muted small">Names you typed in the administration are shown as typed in every language. Translate them here, e.g. the
            field “Serial number” or the location type “Fuse box”; an empty field keeps the name as it is. The names of items and locations are not translated.</p>
        <table class="table i18n-table">
            <thead><tr><th>Name</th><th>Deutsch</th><th>Français</th><th></th></tr></thead>
            <?php foreach ($groups as $label => $names): if (!$names) continue; ?>
                <tbody>
                <tr class="props-group"><th colspan="4"><?= h($label) ?> <span class="count"><?= count($names) ?></span></th></tr>
                <?php foreach ($names as $en): $i++; [$de, $fr] = array_map('strval', $merged[$en] ?? ['', '']); ?>
                    <tr class="i18n-row">
                        <td class="i18n-en" translate="no"><input type="hidden" name="en[<?= $i ?>]" value="<?= h($en) ?>"><?= h($en) ?></td>
                        <td><textarea name="de[<?= $i ?>]" rows="1" lang="de" aria-label="Deutsch" data-orig="<?= h($de) ?>"><?= h($de) ?></textarea></td>
                        <td><textarea name="fr[<?= $i ?>]" rows="1" lang="fr" aria-label="Français" data-orig="<?= h($fr) ?>"><?= h($fr) ?></textarea></td>
                        <td class="nowrap"><?php if (isset($over[$en]) && isset($builtin[$en])): ?>
                            <button class="btn-link" type="submit" name="reset" value="<?= $i ?>" title="Back to the built-in translation" aria-label="Back to the built-in translation">↺</button><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            <?php endforeach; ?>
        </table>
        <div class="form-actions"><button class="btn btn-primary" type="submit">Save changes</button></div>
    </form>
<?php endif; ?>

<?php if ($tab === 'texts'):
    $q = trim((string)($_GET['q'] ?? ''));
    $show = in_array($_GET['show'] ?? '', ['missing', 'edited'], true) ? $_GET['show'] : '';
    $rows = [];
    foreach ($merged as $en => [$de, $fr]) {
        $en = (string)$en;
        if ($show === 'missing' && trim((string)$de) !== '' && trim((string)$fr) !== '') continue;
        if ($show === 'edited' && !isset($over[$en])) continue;
        if ($q !== '' && mb_stripos($en . "\n" . $de . "\n" . $fr, $q) === false) continue;
        $rows[$en] = [(string)$de, (string)$fr];
    }
    uksort($rows, 'strnatcasecmp');
    $total = count($rows);
    $pages = max(1, (int)ceil($total / I18N_PER_PAGE));
    $page = min($pages, max(1, (int)($_GET['page'] ?? 1)));
    $rows = array_slice($rows, ($page - 1) * I18N_PER_PAGE, I18N_PER_PAGE, true);
    ?>
    <form method="get" class="card filters">
        <input type="search" name="q" value="<?= h($q) ?>" placeholder="Search in all three languages" aria-label="Search">
        <select name="show" aria-label="Show">
            <option value="">All texts</option>
            <option value="missing"<?= $show === 'missing' ? ' selected' : '' ?>>Missing a translation</option>
            <option value="edited"<?= $show === 'edited' ? ' selected' : '' ?>>Edited here</option>
        </select>
        <button class="btn" type="submit">Filter</button>
        <?php if ($q !== '' || $show !== ''): ?><a class="btn btn-ghost" href="<?= h(url('admin/translations')) ?>">Reset</a><?php endif; ?>
    </form>

    <form method="post" class="card table-wrap i18n-form" id="i18n-form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save">
        <div class="card-head"><h2><?= $total ?> text(s)</h2>
            <button class="btn btn-primary" type="submit">Save changes</button></div>
        <p class="muted small">Change a text and save; an empty field shows the English text. Edited texts are marked
            <span class="tag tag-sm">edited</span> and win over the built-in ones; ↺ goes back to the built-in text.
            <code>{n}</code> stands for a number and <code>{name}</code> for any text: keep them in the translation.</p>
        <?php if (!$rows): ?>
            <p class="muted">No texts match.</p>
        <?php else: ?>
            <table class="table i18n-table">
                <thead><tr><th>English</th><th>Deutsch</th><th>Français</th><th></th></tr></thead>
                <tbody>
                <?php $i = 0; foreach ($rows as $en => [$de, $fr]): $i++; ?>
                    <tr class="i18n-row">
                        <td class="i18n-en" translate="no"><input type="hidden" name="en[<?= $i ?>]" value="<?= h($en) ?>"><?= h($en) ?></td>
                        <td><textarea name="de[<?= $i ?>]" rows="1" lang="de" aria-label="Deutsch" data-orig="<?= h($de) ?>"<?= $de === '' ? ' class="i18n-empty"' : '' ?>><?= h($de) ?></textarea></td>
                        <td><textarea name="fr[<?= $i ?>]" rows="1" lang="fr" aria-label="Français" data-orig="<?= h($fr) ?>"<?= $fr === '' ? ' class="i18n-empty"' : '' ?>><?= h($fr) ?></textarea></td>
                        <td class="nowrap"><?php if (isset($over[$en])): ?>
                            <span class="tag tag-sm" title="Edited <?= h((string)$over[$en]['updated_at']) ?>">edited</span><?php if (isset($builtin[$en])): ?>
                            <button class="btn-link" type="submit" name="reset" value="<?= $i ?>" title="Back to the built-in translation" aria-label="Back to the built-in translation">↺</button><?php endif; ?>
                        <?php elseif (!isset($builtin[$en])): ?><span class="tag tag-sm">added</span><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <div class="form-actions"><button class="btn btn-primary" type="submit">Save changes</button></div>
        <?php endif; ?>
    </form>

    <?php if ($pages > 1): ?>
        <nav class="pager">
            <?php for ($p = 1; $p <= $pages; $p++): ?>
                <a class="<?= $p === $page ? 'active' : '' ?>" href="<?= h(query_with(['page' => $p])) ?>"><?= $p ?></a>
            <?php endfor; ?>
        </nav>
    <?php endif; ?>

    <div class="card">
        <h2>Add a text</h2>
        <p class="muted small">For an English text of the site that is not in the list yet (or switch on <a href="<?= h(url('admin/translations', [], ['tab' => 'collected'])) ?>">collecting</a> to find them).
            Write it as it appears on the page, without a final “:” or “.”.</p>
        <form method="post" class="form i18n-add">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="add">
            <label>English <input type="text" name="en[0]" required maxlength="1000"></label>
            <label>Deutsch <input type="text" name="de[0]" maxlength="1000" lang="de"></label>
            <label>Français <input type="text" name="fr[0]" maxlength="1000" lang="fr"></label>
            <div class="form-actions"><button class="btn btn-primary" type="submit">Add</button></div>
        </form>
    </div>

<?php elseif ($tab === 'collected'):
    $rows = q('SELECT * FROM i18n_missing WHERE ignored = 0 ORDER BY seen DESC, last_seen DESC LIMIT 300')->fetchAll(); ?>
    <div class="card">
        <h2>Collect untranslated texts</h2>
        <p class="muted small">While collecting is on, the texts of the pages you open in German or French that have no
            translation are listed below, with the page they were last seen on. Names of items, locations and other data
            show up too: tick <em>Ignore</em> for those. Switch it off when you are done; it slows the pages down a little.</p>
        <form method="post" class="inline-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="collect">
            <input type="hidden" name="on" value="<?= $collectOn ? '' : '1' ?>">
            <span><?= $collectOn ? '<span class="tag tag-sm tag-warn">on</span>' : '<span class="tag tag-sm">off</span>' ?></span>
            <button class="btn btn-sm<?= $collectOn ? '' : ' btn-primary' ?>" type="submit"><?= $collectOn ? 'Stop collecting' : 'Start collecting' ?></button>
            <?php if (lang_current() === 'en'): ?><span class="muted small">Your own language is English: switch to Deutsch or Français in <a href="<?= ROOT ?>account">My account</a> to collect.</span><?php endif; ?>
        </form>
    </div>

    <form method="post" class="card table-wrap i18n-form" id="i18n-form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save">
        <div class="card-head"><h2><?= $collectedCount ?> collected text(s)</h2>
            <?php if ($rows): ?><button class="btn btn-primary" type="submit">Save</button><?php endif; ?></div>
        <?php if (!$rows): ?>
            <p class="muted"><?= $collectOn ? 'Nothing yet: open some pages in German or French.' : 'Nothing collected.' ?></p>
        <?php else: ?>
            <p class="muted small">Translated texts move to the text list. If a text contains a number or a name that changes
                (e.g. “12 items”), add it once with <code>{n}</code> or <code>{name}</code> in its place, e.g. <code>{n} items</code>, under <a href="<?= h(url('admin/translations')) ?>">Texts → Add a text</a>.</p>
            <table class="table i18n-table">
                <thead><tr><th>English</th><th>Deutsch</th><th>Français</th><th>Ignore</th></tr></thead>
                <tbody>
                <?php foreach ($rows as $i => $r): $i++; ?>
                    <tr class="i18n-row">
                        <td class="i18n-en" translate="no"><input type="hidden" name="en[<?= $i ?>]" value="<?= h($r['en']) ?>"><?= h($r['en']) ?>
                            <div class="muted small"><a href="<?= h((string)$r['page']) ?>"><?= h((string)$r['page']) ?></a> · <?= (int)$r['seen'] ?>×</div></td>
                        <td><textarea name="de[<?= $i ?>]" rows="1" lang="de" aria-label="Deutsch" data-orig=""></textarea></td>
                        <td><textarea name="fr[<?= $i ?>]" rows="1" lang="fr" aria-label="Français" data-orig=""></textarea></td>
                        <td><label class="check"><input type="checkbox" name="ignore[<?= $i ?>]" value="1" aria-label="Ignore"></label></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <div class="form-actions"><button class="btn btn-primary" type="submit">Save</button></div>
        <?php endif; ?>
    </form>

    <div class="form-actions">
        <?php if ($collectedCount): ?>
            <form method="post" class="inline" data-confirm="Clear the list of collected texts?">
                <?= csrf_field() ?><input type="hidden" name="action" value="clear_collected">
                <button class="btn btn-sm btn-ghost" type="submit">Clear the list</button>
            </form>
        <?php endif; ?>
        <?php if ($ignoredCount): ?>
            <form method="post" class="inline" data-confirm="Forget the <?= $ignoredCount ?> ignored text(s)? They can be collected again.">
                <?= csrf_field() ?><input type="hidden" name="action" value="clear_collected"><input type="hidden" name="ignored" value="1">
                <button class="btn btn-sm btn-ghost" type="submit">Forget <?= $ignoredCount ?> ignored text(s)</button>
            </form>
        <?php endif; ?>
    </div>
<?php endif; ?>

<script>
// Only the changed rows are sent (fewer form fields); the text boxes grow with their text; leaving with unsaved changes asks first
(function () {
    const form = document.getElementById('i18n-form');
    if (!form) return;
    let dirty = false, sending = false;
    const grow = t => { t.style.height = 'auto'; t.style.height = t.scrollHeight + 'px'; };
    form.querySelectorAll('textarea').forEach(t => {
        grow(t);
        t.addEventListener('input', () => {
            grow(t);
            dirty = true;
            t.closest('tr').classList.add('i18n-changed');
            t.classList.toggle('i18n-empty', t.value.trim() === '');
        });
        t.addEventListener('keydown', e => { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); form.requestSubmit(); } });
    });
    form.querySelectorAll('input[type=checkbox]').forEach(c => c.addEventListener('change', () => { dirty = true; c.closest('tr').classList.add('i18n-changed'); }));
    form.addEventListener('submit', e => {
        sending = true;
        if (e.submitter && e.submitter.name === 'reset') return; // a reset only needs its row
        form.querySelectorAll('tr.i18n-row:not(.i18n-changed)').forEach(tr => tr.querySelectorAll('input, textarea').forEach(el => el.disabled = true));
    });
    window.addEventListener('beforeunload', e => { if (dirty && !sending) { e.preventDefault(); e.returnValue = ''; } });
})();
</script>
<?php layout_footer();
