<?php
// PolStock default configuration — part of the program, replaced by updates.
// Put the settings of your installation into config.local.php (same keys, only the ones you change):
//
//   <?php
//   return [
//       'data_dir'    => '/home/me/polstock-data',
//       'setup_token' => 'a-long-random-string',
//   ];
return [
    'app_name'  => 'PolStock',
    // Folder for the photos, sessions and backups, and the SQLite database file (created automatically).
    // Empty = the data/ folder of the installation (its .htaccess blocks web access). Best outside the web root.
    'data_dir'  => '',
    // Empty = stock.sqlite in data_dir
    'db_path'   => '',
    'per_page'  => 50,
    // Only allow HTTPS: plain-HTTP requests are redirected (GET/HEAD) or refused (forms).
    // localhost stays reachable over HTTP, for development with php -S.
    'force_https' => true,
    // true only behind a reverse proxy that terminates TLS and sets X-Forwarded-Proto
    'trust_proxy' => false,
    // The first administrator can be created from localhost, or from elsewhere with /login/setup/<this token>.
    // Leave empty to allow setup from localhost only (or use tools/reset_admin_password.php).
    'setup_token' => '',
    // Updates from GitHub (Admin → Update, or php tools/update.php)
    'updater' => [
        'repo' => 'ploplu/PolStock',
        // 'release' = newest published release, or a branch / tag name (e.g. 'main', 'v1.2.0')
        'ref' => 'release',
        // Allow installing updates from Admin → Update (the web server must be able to write the program files)
        'web' => true,
        // Only for a private repository: fine-grained token with "Contents: read-only" (or env POLSTOCK_GITHUB_TOKEN)
        'token' => '',
        // git executable, for installations that are a git checkout
        'git' => 'git',
        // Number of update backups kept in data_dir/update/backups
        'keep_backups' => 5,
    ],
];
