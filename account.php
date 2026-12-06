<?php
require __DIR__ . '/lib/bootstrap.php';

$user = current_user();
$error = null;

$profileErrors = [];
if (is_post() && ($_POST['action'] ?? '') === 'profile') {
    [$displayName, $email, $profileErrors] = user_profile_input((int)$user['id']);
    if (!$profileErrors) {
        $auditBefore = audit_snapshot('user', (int)$user['id']);
        q('UPDATE users SET display_name = ?, email = ? WHERE id = ?', [$displayName, $email, $user['id']]);
        audit_record('user', (int)$user['id'], $user['username'], $auditBefore);
        flash('Profile saved.');
        redirect(url('account'));
    }
}

// Colour theme (empty = the site default)
if (is_post() && ($_POST['action'] ?? '') === 'theme') {
    $themeId = (int)($_POST['theme_id'] ?? 0);
    if ($themeId && !q('SELECT 1 FROM themes WHERE id = ?', [$themeId])->fetchColumn()) {
        $themeId = 0;
    }
    $auditBefore = audit_snapshot('user', (int)$user['id']);
    q('UPDATE users SET theme_id = ? WHERE id = ?', [$themeId ?: null, $user['id']]);
    audit_record('user', (int)$user['id'], $user['username'], $auditBefore);
    flash('Theme saved.');
    redirect(url('account'));
}

// Interface language (lib/i18n.php); also kept in a cookie for the login page
if (is_post() && ($_POST['action'] ?? '') === 'lang') {
    $lang = (string)($_POST['lang'] ?? 'en');
    $lang = isset(LANGS[$lang]) ? $lang : 'en';
    q('UPDATE users SET lang = ? WHERE id = ?', [$lang === 'en' ? null : $lang, $user['id']]);
    audit('update', 'user', (int)$user['id'], $user['username'], ['Language' => [LANGS[(string)($user['lang'] ?? '')] ?? 'English', LANGS[$lang]]]);
    lang_cookie($lang);
    flash('Language saved.');
    redirect(url('account'));
}

if (is_post() && ($_POST['action'] ?? '') === 'password') {
    $current = (string)($_POST['current'] ?? '');
    $new = (string)($_POST['new'] ?? '');
    if (!password_verify($current, $user['password_hash'])) {
        $error = 'Current password is wrong.';
    } elseif ($problem = password_problem($new, $user['username'])) {
        $error = $problem;
    } elseif ($new !== (string)($_POST['confirm'] ?? '')) {
        $error = 'New passwords do not match.';
    } else {
        q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), $user['id']]);
        audit('password', 'user', (int)$user['id'], $user['username'], ['Password' => ['', 'changed']]);
        flash('Password changed.');
        redirect(url('account'));
    }
}

// Calendar feed (lib/calendar.php): create / renew the secret link, or turn it off
require_once __DIR__ . '/lib/calendar.php';
if (is_post() && in_array($_POST['action'] ?? '', ['ical_new', 'ical_off'], true)) {
    $new = $_POST['action'] === 'ical_new' ? bin2hex(random_bytes(20)) : null;
    q('UPDATE users SET ical_token = ? WHERE id = ?', [$new, $user['id']]);
    audit('update', 'user', (int)$user['id'], $user['username'], ['Calendar feed' => [$user['ical_token'] ? 'on' : 'off', $new ? ($user['ical_token'] ? 'new link' : 'on') : 'off']]);
    flash($new ? 'Calendar link created. Add it to your calendar app as a subscription (“From URL”).' : 'Calendar feed turned off.');
    redirect(url('account') . '#calendar');
}

// Weekly change summary (lib/digest.php): on / off, or send the last 7 days now
if (is_post() && in_array($_POST['action'] ?? '', ['digest', 'digest_now'], true)) {
    if ($_POST['action'] === 'digest') {
        $on = isset($_POST['weekly_digest']) ? 1 : 0;
        q('UPDATE users SET weekly_digest = ? WHERE id = ?', [$on, $user['id']]);
        audit('update', 'user', (int)$user['id'], $user['username'], ['Weekly summary' => [$user['weekly_digest'] ? 'on' : 'off', $on ? 'on' : 'off']]);
        flash($on ? 'You will get a summary of the changes every Monday.' : 'Weekly summary turned off.');
    } else {
        $err = trim((string)$user['email']) === '' ? 'Enter your e-mail address in the profile first.' : digest_send($user);
        if ($err === null) {
            flash('Summary of the last 7 days sent to ' . $user['email'] . '.');
        } else {
            flash($err === 'empty' ? 'Nothing changed in the last 7 days — no mail sent.' : 'The mail could not be sent: ' . $err, $err === 'empty' ? 'warning' : 'error');
        }
    }
    redirect(url('account') . '#digest');
}

$roles = user_collection_roles();
$names = array_column(collections_all(), 'name', 'id');

layout_header('My account', 'account');
?>
<div class="page-head"><h1>My account</h1></div>

<div class="grid-2">
    <div class="card">
        <h2>Profile</h2>
        <div class="user-cell account-avatar">
            <?= user_avatar($user, 72) ?>
            <p class="muted small">
                <?php if (!empty($user['email'])): ?>
                    Your picture comes from <a href="https://gravatar.com" target="_blank" rel="noopener">Gravatar</a>
                    for <strong><?= h($user['email']) ?></strong> — change it there.
                    Without a Gravatar your initials are shown.
                <?php else: ?>
                    Add an e-mail address to use your <a href="https://gravatar.com" target="_blank" rel="noopener">Gravatar</a> picture;
                    until then your initials are shown.
                <?php endif; ?>
            </p>
        </div>
        <?php foreach ($profileErrors as $e): ?><div class="alert alert-error"><?= h($e) ?></div><?php endforeach; ?>
        <form method="post" class="form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="profile">
            <label>Username <input type="text" value="<?= h($user['username']) ?>" disabled></label>
            <label>Display name <input type="text" name="display_name" value="<?= h($_POST['display_name'] ?? (string)$user['display_name']) ?>" maxlength="100"></label>
            <label>E-mail <input type="email" name="email" value="<?= h($_POST['email'] ?? (string)$user['email']) ?>" autocapitalize="none"></label>
            <p class="muted small hint-under">You can log in with your username or your e-mail address.</p>
            <div class="form-actions"><button class="btn btn-primary" type="submit">Save profile</button></div>
        </form>
        <h2 class="mt">Access</h2>
        <?php if (is_admin()): ?>
            <p><span class="tag">Administrator</span> You can see and edit everything.</p>
        <?php elseif (!$roles): ?>
            <p class="muted">You don't have access to any collection yet. Ask an administrator.</p>
        <?php else: ?>
            <table class="table">
                <thead><tr><th>Collection</th><th>Access</th></tr></thead>
                <tbody>
                <?php foreach ($roles as $cid => $role): ?>
                    <tr><td><?= h($names[$cid] ?? '?') ?></td><td><?= h(ROLES[$role]) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>

    <div class="card">
        <h2>Change password</h2>
        <?php if ($error): ?><div class="alert alert-error"><?= h($error) ?></div><?php endif; ?>
        <form method="post" class="form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="password">
            <label>Current password <input type="password" name="current" required autocomplete="current-password"></label>
            <label>New password <input type="password" name="new" required minlength="<?= PASSWORD_MIN_LENGTH ?>" autocomplete="new-password"></label>
            <label>Confirm new password <input type="password" name="confirm" required minlength="<?= PASSWORD_MIN_LENGTH ?>" autocomplete="new-password"></label>
            <div class="form-actions"><button class="btn btn-primary" type="submit">Change password</button></div>
        </form>

        <h2 class="mt">Language</h2>
        <form method="post" class="form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="lang">
            <label>Language of the site
                <select name="lang" onchange="this.form.submit()">
                    <?php foreach (LANGS as $code => $label): ?>
                        <option value="<?= $code ?>"<?= lang_current() === $code ? ' selected' : '' ?> lang="<?= $code ?>"><?= h($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <p class="muted small hint-under">Item names, notes, mails and the help pages stay as they are.</p>
            <noscript><div class="form-actions"><button class="btn" type="submit">Save language</button></div></noscript>
        </form>

        <?php if ($themes = themes_all()): $default = default_theme_id(); ?>
            <h2 class="mt">Theme</h2>
            <form method="post" class="form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="theme">
                <label>Colours
                    <select name="theme_id" onchange="this.form.submit()">
                        <option value="">Site default<?php foreach ($themes as $t) { if ((int)$t['id'] === $default) { echo ' (' . h($t['name']) . ')'; } } ?></option>
                        <?php foreach ($themes as $t): ?>
                            <option value="<?= (int)$t['id'] ?>"<?= (int)($user['theme_id'] ?? 0) === (int)$t['id'] ? ' selected' : '' ?>><?= h($t['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <noscript><div class="form-actions"><button class="btn" type="submit">Save theme</button></div></noscript>
            </form>
        <?php endif; ?>
    </div>
</div>

<div class="card" id="digest">
    <h2>Weekly summary</h2>
    <p class="muted small">A mail every Monday with what changed in the last 7 days in the collections you can see: items added, moved,
        lent or returned, maintenance done, changed, deleted or restored. Weeks without changes send nothing.</p>
    <?php if (trim((string)$user['email']) === ''): ?>
        <div class="alert alert-warning small">Enter your e-mail address in the profile above to get the summary.</div>
    <?php endif; ?>
    <div class="form-actions">
        <form method="post" class="inline">
            <?= csrf_field() ?><input type="hidden" name="action" value="digest">
            <label class="check"><input type="checkbox" name="weekly_digest" value="1"<?= $user['weekly_digest'] ? ' checked' : '' ?> onchange="this.form.submit()"> Send me the weekly summary</label>
            <noscript><button class="btn btn-sm" type="submit">Save</button></noscript>
        </form>
        <?php if (trim((string)$user['email']) !== '' && mail_configured()): ?>
            <form method="post" class="inline">
                <?= csrf_field() ?><input type="hidden" name="action" value="digest_now">
                <button class="btn btn-sm" type="submit">Send me one now</button>
            </form>
        <?php endif; ?>
    </div>
    <?php if ($user['digest_sent_at']): ?><p class="muted small">Last sent <?= h(substr((string)$user['digest_sent_at'], 0, 16)) ?>.</p><?php endif; ?>
</div>

<div class="card" id="calendar">
    <h2>Calendar feed</h2>
    <p class="muted small">Subscribe in your calendar app (Google Calendar, Outlook, Apple Calendar, Thunderbird…) to see maintenance tasks,
        return dates of lent items, warranty / inspection dates and best-before dates of the items you can see. The calendar app updates it by itself.</p>
    <?php if ($icalUrl = ical_url($user)): ?>
        <div class="ical-url">
            <input type="text" readonly value="<?= h($icalUrl) ?>" aria-label="Calendar feed address" onfocus="this.select()">
            <?= copy_button($icalUrl) ?>
        </div>
        <p class="muted small hint-under">Keep this link private: anyone who has it sees these dates.
            <?php if (is_local_url(public_base_url())): ?><br><strong>This address only works on this computer</strong> — an administrator can set the public URL in Admin → Site.<?php endif; ?></p>
        <div class="form-actions">
            <form method="post" class="inline" data-confirm="Create a new link? The current one stops working; calendars subscribed to it must be updated.">
                <?= csrf_field() ?><input type="hidden" name="action" value="ical_new">
                <button class="btn" type="submit">New link</button>
            </form>
            <form method="post" class="inline" data-confirm="Turn the calendar feed off? Subscribed calendars stop updating.">
                <?= csrf_field() ?><input type="hidden" name="action" value="ical_off">
                <button class="btn btn-ghost" type="submit">Turn off</button>
            </form>
        </div>
    <?php else: ?>
        <form method="post">
            <?= csrf_field() ?><input type="hidden" name="action" value="ical_new">
            <button class="btn btn-primary" type="submit">Create calendar link</button>
        </form>
    <?php endif; ?>
</div>
<?php layout_footer();
