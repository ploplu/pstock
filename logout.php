<?php
const PUBLIC_PAGE = true;
require __DIR__ . '/lib/bootstrap.php';

if (hash_equals(csrf_token(), (string)($_GET['t'] ?? ''))) {
    logout_user();
}
redirect(url('login'));
