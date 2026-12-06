<?php
// CLI only: set a user's password, creating an administrator if the user doesn't exist.
// Usage: php tools/reset_admin_password.php <username> <new-password>
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
if ($argc < 3) {
    exit("Usage: php tools/reset_admin_password.php <username> <new-password (min. 12 characters)>\n");
}
require __DIR__ . '/../lib/config.php';
$GLOBALS['config'] = load_config(dirname(__DIR__));
require __DIR__ . '/../lib/db.php';
require __DIR__ . '/../lib/auth.php';
[, $username, $password] = $argv;
if ($problem = password_problem($password, $username)) {
    exit($problem . "\n");
}
$hash = password_hash($password, PASSWORD_DEFAULT);
if (q('SELECT 1 FROM users WHERE username = ?', [$username])->fetchColumn()) {
    q('UPDATE users SET password_hash = ? WHERE username = ?', [$hash, $username]);
    echo "Password of \"$username\" changed.\n";
} else {
    q('INSERT INTO users (username, password_hash, is_admin) VALUES (?, ?, 1)', [$username, $hash]);
    echo "Administrator \"$username\" created.\n";
}
