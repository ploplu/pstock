<?php
const PUBLIC_PAGE = true;
require __DIR__ . '/lib/bootstrap.php';

// Only redirect back to pages of this site
$next = (string)($_GET['next'] ?? $_POST['next'] ?? '');
if ($next === '' || !str_starts_with($next, '/') || str_starts_with($next, '//') || preg_match('~/login(\.php)?([?#]|$)~', $next)) {
    $next = url();
}

if (current_user()) {
    redirect($next);
}

$setup = !(int)q('SELECT COUNT(*) FROM users')->fetchColumn();
// The first administrator can only be created from this computer, or with the setup token from config.local.php,
// so nobody on the network can take over a fresh installation.
$setupToken = (string)(cfg('setup_token') ?? '');
$sentToken = (string)($_GET['setup'] ?? $_POST['setup'] ?? '');
$setupAllowed = is_local_client() || ($setupToken !== '' && hash_equals($setupToken, $sentToken));
$error = null;
$username = post_str('username');

if (is_post() && $setup && !$setupAllowed) {
    $error = 'Setup is locked.';
} elseif (is_post()) {
    $password = (string)($_POST['password'] ?? '');

    if ($setup) {
        $confirm = (string)($_POST['confirm'] ?? '');
        if (!preg_match('/^[A-Za-z0-9._@-]{2,50}$/', $username)) {
            $error = 'Username: 2–50 characters, letters, digits and . _ @ - only.';
        } elseif ($problem = password_problem($password, $username)) {
            $error = $problem;
        } elseif ($password !== $confirm) {
            $error = 'Passwords do not match.';
        } else {
            q('INSERT INTO users (username, password_hash, is_admin) VALUES (?, ?, 1)', [$username, password_hash($password, PASSWORD_DEFAULT)]);
            login_user(q('SELECT * FROM users WHERE username = ?', [$username])->fetch());
            flash('Administrator account created. Welcome!');
            redirect(url('admin/'));
        }
    } elseif (login_throttled($username)) {
        sleep(1);
        $error = 'Too many failed attempts. Please wait ' . (LOGIN_WINDOW_SECONDS / 60) . ' minutes and try again.';
    } else {
        $user = q('SELECT * FROM users WHERE username = ? OR (email IS NOT NULL AND email = ? COLLATE NOCASE)
                   ORDER BY (username = ?) DESC LIMIT 1', [$username, $username, $username])->fetch();
        if ($user && password_verify($password, $user['password_hash'])) {
            if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
                q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $user['id']]);
            }
            login_succeeded($username);
            login_user($user);
            redirect($next);
        }
        login_failed($username);
        sleep(1); // slow down brute force attempts
        $error = 'Wrong username or password.';
    }
}

layout_header($setup ? 'Setup' : 'Log in');
?>
<div class="card narrow login-card">
    <h1><?= $setup ? 'Create the administrator' : 'Log in' ?></h1>
    <?php if ($setup && !$setupAllowed): ?>
        <p>There are no users yet. For security, the first administrator can only be created:</p>
        <ul>
            <li>in a browser on the server itself (<code>https://localhost/…</code>), or</li>
            <li>with <code>login/setup/&lt;token&gt;</code>, after setting <code>setup_token</code> in <code>config.local.php</code>, or</li>
            <li>on the server's command line: <code>php tools/reset_admin_password.php &lt;username&gt; &lt;password&gt;</code></li>
        </ul>
    </div>
    <?php layout_footer(); exit; ?>
    <?php endif; ?>
    <?php if ($setup): ?>
        <p class="muted">There are no users yet. Create the first administrator account.</p>
    <?php endif; ?>
    <?php if ($error): ?><div class="alert alert-error"><?= h($error) ?></div><?php endif; ?>
    <form method="post" class="form">
        <?= csrf_field() ?>
        <input type="hidden" name="next" value="<?= h($next) ?>">
        <?php if ($setup && $sentToken !== ''): ?><input type="hidden" name="setup" value="<?= h($sentToken) ?>"><?php endif; ?>
        <label><?= $setup ? 'Username' : 'Username or e-mail' ?>
            <input type="text" name="username" value="<?= h($username) ?>" required autofocus autocapitalize="none" autocomplete="username">
        </label>
        <label>Password
            <input type="password" name="password" required <?= $setup ? 'minlength="' . PASSWORD_MIN_LENGTH . '" autocomplete="new-password"' : 'autocomplete="current-password"' ?>>
        </label>
        <?php if ($setup): ?>
            <label>Confirm password
                <input type="password" name="confirm" required minlength="<?= PASSWORD_MIN_LENGTH ?>" autocomplete="new-password">
            </label>
        <?php endif; ?>
        <div class="form-actions">
            <button class="btn btn-primary" type="submit"><?= $setup ? 'Create account' : 'Log in' ?></button>
        </div>
    </form>
</div>
<?php layout_footer();
