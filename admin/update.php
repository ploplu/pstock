<?php
require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/updater.php';
require_admin();

// Admin → Update: installed version, newest version on GitHub, install / roll back (see lib/updater.php)

$configError = null;
$up = null;
try {
    $up = Updater::fromConfig();
} catch (UpdateError $e) {
    $configError = $e->getMessage();
}

if (is_post() && $up) {
    $action = $_POST['action'] ?? '';
    session_write_close();      // other pages of this admin stay usable while GitHub is asked
    if ($action === 'check') {
        try {
            $up->check();
        } catch (Throwable $e) {
            session_start();
            flash('Checking for updates failed: ' . $e->getMessage(), 'error');
        }
        redirect(url('admin/update'));
    }
    if ($action === 'install' || $action === 'rollback') {
        session_start();
        if ($problems = $up->webProblems()) {
            flash('Cannot update from the browser: ' . implode('; ', $problems) . '.', 'error');
            redirect(url('admin/update'));
        }
        ignore_user_abort(true);
        @set_time_limit(600);
        try {
            if ($action === 'install') {
                $r = $up->update();
                if ($r['up_to_date']) {
                    flash('PolStock is already up to date.');
                } else {
                    audit('upgrade', 'program', null, 'PolStock ' . ($r['version'] ?: substr($r['to'], 0, 7)),
                        ['Version' => [$r['version_from'], $r['version']]]);
                    flash('PolStock ' . ($r['version'] ?: substr($r['to'], 0, 7)) . ' installed: '
                        . (count($r['added']) + count($r['changed']) + count($r['deleted'])) . ' file(s) changed.');
                    if ($r['kept']) {
                        flash('Kept your changed ' . implode(', ', $r['kept']) . ' — the new version is beside it as *.new; compare and merge by hand.', 'warning');
                    }
                }
            } else {
                $r = $up->rollback();
                audit('rollback', 'program', null, 'PolStock ' . ($r['sha'] ? substr($r['sha'], 0, 7) : ''));
                $r['failed'] ? flash('Not restored: ' . implode(', ', $r['failed']), 'error')
                    : flash('The previous version was restored (' . count($r['restored']) . ' file(s)).');
            }
        } catch (Throwable $e) {
            flash('Update failed: ' . $e->getMessage(), 'error');
        }
        redirect(url('admin/update'));
    }
    redirect(url('admin/update'));
}

$installed = $up?->installed();
$check = $up?->lastCheck();
// a check made before the last installation is outdated
if ($check && ($check['installed']['sha'] ?? null) !== ($installed['sha'] ?? null)) {
    $check = null;
}
$problems = $up ? $up->webProblems() : [];
$backups = $up ? $up->backups() : [];
$u = (array)(cfg('updater') ?? []);
$short = fn(?string $sha) => $sha ? substr($sha, 0, 7) : '—';

layout_header('Update', 'admin-update');
?>
<div class="page-head"><h1>Update</h1></div>

<?php if ($configError): ?>
    <div class="alert alert-error"><?= h($configError) ?> Check <code>'updater'</code> in <code>config.local.php</code>.</div>
<?php else: ?>
<div class="card">
    <h2>Installed</h2>
    <dl class="props">
        <dt>Version</dt><dd><strong><?= h($installed['version']) ?></strong></dd>
        <dt>Commit</dt><dd><code><?= h($short($installed['sha'])) ?></code><?= $installed['ref'] ? ' <span class="muted small">(' . h($installed['ref']) . ')</span>' : '' ?></dd>
        <dt>Kind</dt><dd><?= $installed['mode'] === 'git' ? 'git checkout' : 'unpacked download' ?><?= $installed['installed_at'] ? ' <span class="muted small">· installed ' . h($installed['installed_at']) . '</span>' : '' ?></dd>
        <dt>Source</dt><dd><a href="https://github.com/<?= h($up->repo()) ?>" target="_blank" rel="noopener"><?= h($up->repo()) ?></a> · <?= h($up->ref() === 'release' ? 'newest release' : $up->ref()) ?></dd>
    </dl>
    <form method="post" class="form-actions">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="check">
        <button class="btn" type="submit">Check for updates</button>
        <?php if ($check): ?><span class="muted small">Last check: <?= h($check['checked_at']) ?></span><?php endif; ?>
    </form>
</div>

<?php if ($check): $l = $check['latest']; ?>
    <div class="card">
        <?php if (!$check['available']): ?>
            <div class="alert alert-success">PolStock is up to date<?= $l['version'] ? ' (' . h($l['version']) . ')' : '' ?>.</div>
        <?php else: ?>
            <h2>New version <?= h($l['version'] ?: $short($l['sha'])) ?> available</h2>
            <p class="muted small"><?= h($l['ref']) ?> · <code><?= h($short($l['sha'])) ?></code> · <?= h(substr((string)$l['date'], 0, 10)) ?> · <?= h($l['message']) ?></p>
            <?php if ($check['commits']): ?>
                <details><summary><?= count($check['commits']) ?> change(s)</summary>
                    <ul class="small"><?php foreach (array_slice($check['commits'], 0, 100) as $c): ?>
                        <li><code><?= h($short($c['sha'])) ?></code> <?= h($c['message']) ?> <span class="muted"><?= h(substr($c['date'], 0, 10)) ?></span></li>
                    <?php endforeach; ?></ul>
                </details>
            <?php endif; ?>
            <?php if ($problems): ?>
                <div class="alert alert-warning">Install it on the server with <code>php tools/update.php</code>:
                    <?= h(implode('; ', $problems)) ?>.</div>
            <?php else: ?>
                <p>A <a href="<?= h(url('admin/backup')) ?>">backup of your data</a> first is a good idea. The program files are replaced;
                    your data, photos and <code>config.local.php</code> stay. The replaced files are kept, so the update can be rolled back.</p>
                <form method="post" class="form-actions" data-confirm="Install PolStock <?= h($l['version'] ?: $short($l['sha'])) ?> now?">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="install">
                    <button class="btn btn-primary" type="submit">Install update</button>
                    <span class="muted small">Takes up to a minute; the site shows “updating” meanwhile.</span>
                </form>
            <?php endif; ?>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php if ($backups && $installed['mode'] === 'zip'): ?>
    <div class="card">
        <h2>Roll back</h2>
        <p>Restores the program files replaced by the last update (backup <?= h($backups[0]['name']) ?>, <?= h(date('Y-m-d H:i', $backups[0]['time'])) ?>).
            Your data is not changed by this; database changes a newer version made stay.</p>
        <form method="post" class="form-actions" data-confirm="Go back to the version before the last update?">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="rollback">
            <button class="btn btn-danger" type="submit" <?= $problems ? 'disabled' : '' ?>>Roll back the last update</button>
        </form>
    </div>
<?php endif; ?>

<div class="card">
    <h2>On the server</h2>
    <p>Updates can also be installed from the command line: <code>php tools/update.php</code>
        (<code>check</code>, <code>--dry-run</code>, <code>rollback</code>). A git checkout is updated with <code>git pull</code>.</p>
    <p class="muted small">Settings: <code>'updater'</code> in <code>config.local.php</code> (repository, <code>ref</code> = <code>release</code> or a branch, <code>web</code> = allow this page to install).</p>
</div>
<?php endif; ?>
<?php layout_footer();
