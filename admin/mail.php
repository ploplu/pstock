<?php
require __DIR__ . '/../lib/bootstrap.php';
require_admin();

// Mail server for all mails the site sends (currently the date alerts, see lib/mail.php)
$errors = [];
$mail = mail_settings();

// Save (the password is never shown again: empty keeps it)
if (is_post() && ($_POST['action'] ?? '') === 'mail') {
    $new = [
        'host'       => post_str('host'),
        'port'       => (int)post_str('port') ?: 587,
        'encryption' => post_str('encryption'),
        'username'   => post_str('username'),
        'password'   => isset($_POST['clear_password']) ? '' : ((string)($_POST['password'] ?? '') !== '' ? (string)$_POST['password'] : $mail['password']),
        'from'       => post_str('from'),
        'from_name'  => mb_substr(post_str('from_name'), 0, 100),
    ];
    if ($new['host'] !== '' && !preg_match('/^[A-Za-z0-9.-]+$/', $new['host'])) {
        $errors[] = 'The SMTP server must be a host name, e.g. smtp.example.com.';
    }
    if ($new['port'] < 1 || $new['port'] > 65535) {
        $errors[] = 'Invalid port.';
    }
    if (!isset(MAIL_ENCRYPTIONS[$new['encryption']])) {
        $errors[] = 'Invalid encryption.';
    }
    if (!filter_var($new['from'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'The sender address must be a valid e-mail address.';
    }
    if (!$errors) {
        $describe = fn(array $m) => $m['host'] !== ''
            ? "{$m['host']}:{$m['port']} ({$m['encryption']})" . ($m['username'] !== '' ? ", user {$m['username']}" : '') . ", from {$m['from']}"
            : "PHP mail(), from {$m['from']}";
        audit_setting('Mail server', $mail['from'] !== '' ? $describe($mail) : '', $describe($new));
        if ($new['password'] !== $mail['password']) {
            audit('setting', 'setting', null, 'Mail password', ['Mail password' => ['', $new['password'] !== '' ? 'changed' : 'removed']]);
        }
        setting_set('mail', json_encode($new, JSON_UNESCAPED_UNICODE));
        flash('Mail server saved.');
        redirect(url('admin/mail'));
    }
    $mail = $new;
}

// Test mail to the given address (default: your own)
if (is_post() && ($_POST['action'] ?? '') === 'test') {
    $to = post_str('to');
    $error = mail_send($to, cfg('app_name') . ': test mail', 'This is a test mail from ' . cfg('app_name') . ".\n\nMails from the site will be sent this way.\n" . public_base_url());
    flash($error === null ? "Test mail sent to $to." : 'Test mail failed: ' . $error, $error === null ? 'success' : 'error');
    redirect(url('admin/mail') . '#test');
}

$me = current_user();

layout_header('Mail server', 'admin-mail');
?>
<div class="page-head"><h1>Mail server</h1></div>

<div class="grid-2">
    <div class="card">
        <h2>Server</h2>
        <p class="muted small">Used for all mails the site sends, currently the <a href="<?= ROOT ?>admin/alerts">date alerts</a>.</p>
        <?php foreach ($errors as $e): ?><div class="alert alert-error"><?= h($e) ?></div><?php endforeach; ?>
        <form method="post" class="form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="mail">
            <label>SMTP server <input type="text" name="host" value="<?= h($mail['host']) ?>" placeholder="smtp.example.com" autocapitalize="none"></label>
            <p class="muted small hint-under">Leave empty to use PHP's <code>mail()</code> (needs SMTP settings in php.ini on Windows).</p>
            <label>Port <input type="number" name="port" min="1" max="65535" value="<?= (int)$mail['port'] ?>"></label>
            <label>Encryption
                <select name="encryption">
                    <?php foreach (MAIL_ENCRYPTIONS as $k => $label): ?>
                        <option value="<?= $k ?>"<?= $mail['encryption'] === $k ? ' selected' : '' ?>><?= h($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Username <input type="text" name="username" value="<?= h($mail['username']) ?>" autocomplete="off" autocapitalize="none"></label>
            <label>Password <input type="password" name="password" value="" autocomplete="new-password" placeholder="<?= $mail['password'] !== '' ? '(unchanged)' : '' ?>"></label>
            <?php if ($mail['password'] !== ''): ?>
                <label class="check"><input type="checkbox" name="clear_password" value="1"> Remove the stored password</label>
            <?php endif; ?>
            <p class="muted small hint-under">Stored in the database (and its backups) as entered; use an app password where your provider offers one.</p>
            <label>Sender address * <input type="email" name="from" value="<?= h($mail['from']) ?>" required placeholder="polstock@example.com" autocapitalize="none"></label>
            <label>Sender name <input type="text" name="from_name" value="<?= h($mail['from_name']) ?>" placeholder="<?= h(cfg('app_name')) ?>"></label>
            <div class="form-actions"><button class="btn btn-primary" type="submit">Save</button></div>
        </form>
    </div>

    <div class="card" id="test">
        <h2>Test mail</h2>
        <?php if (!mail_configured()): ?>
            <p class="muted">Save the server settings with a sender address first.</p>
        <?php else: ?>
            <form method="post" class="form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="test">
                <label>Send a test mail to <input type="email" name="to" value="<?= h((string)$me['email']) ?>" required autocapitalize="none"></label>
                <div class="form-actions"><button class="btn" type="submit">Send test mail</button></div>
            </form>
        <?php endif; ?>
    </div>
</div>
<?php layout_footer();
