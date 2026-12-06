<?php
declare(strict_types=1);

/*
 * Users & permissions
 *   - admin:  everything, including the admin area and items without a collection
 *   - editor: per collection — view, add, edit and delete its items
 *   - viewer: per collection — read only
 * Locations are shared by all collections; every logged-in user can browse them, only admins manage them.
 * The audit right (users.can_audit) is separate: only users with it see item history and the audit log.
 */

const ROLES = ['editor' => 'Editor', 'viewer' => 'Viewer'];

function current_user(): ?array
{
    static $user = false;
    if ($user === false) {
        $user = null;
        if (!empty($_SESSION['user_id'])) {
            $user = q('SELECT * FROM users WHERE id = ?', [(int)$_SESSION['user_id']])->fetch() ?: null;
        }
    }
    return $user;
}

/** Name shown in the interface: the display name, or the username when none is set. */
function user_display_name(?array $user): string
{
    if (!$user) {
        return '';
    }
    return trim((string)($user['display_name'] ?? '')) !== '' ? $user['display_name'] : $user['username'];
}

/**
 * Gravatar image URL for an e-mail address (SHA-256 of the trimmed, lower-cased address), or null without e-mail.
 * d=404: Gravatar answers 404 when the address has no picture, so the page can fall back to initials.
 */
function gravatar_url(?string $email, int $size): ?string
{
    $email = strtolower(trim((string)$email));
    if ($email === '') {
        return null;
    }
    return 'https://www.gravatar.com/avatar/' . hash('sha256', $email) . '?s=' . ($size * 2) . '&d=404';
}

/**
 * Round user picture: the Gravatar of the user's e-mail, laid over an initials circle that stays visible
 * when there is no e-mail or no Gravatar. Pictures are never uploaded or stored by PolStock.
 */
function user_avatar(?array $user, int $size = 28): string
{
    $name = user_display_name($user);
    // initials from letters/digits only ("Pol Admin" → PA, "anna.weber" → AW)
    $words = preg_split('/[^\p{L}\p{N}]+/u', strip_tags($name), -1, PREG_SPLIT_NO_EMPTY) ?: ['?'];
    $initials = mb_strtoupper(mb_substr($words[0], 0, 1) . (count($words) > 1 ? mb_substr(end($words), 0, 1) : ''));
    $color = LOCATION_TYPE_COLORS[abs(crc32((string)($user['username'] ?? $name))) % count(LOCATION_TYPE_COLORS)];
    $url = gravatar_url($user['email'] ?? null, $size);
    return '<span class="avatar" style="width:' . $size . 'px;height:' . $size . 'px;font-size:' . round($size * 0.42) . 'px;background:' . $color . '" aria-hidden="true">'
        . h($initials)
        . ($url ? '<img src="' . h($url) . '" alt="" width="' . $size . '" height="' . $size . '" loading="lazy" referrerpolicy="no-referrer" onerror="this.remove()">' : '')
        . '</span>';
}

/** Validate profile fields; returns [displayName|null, email|null, errors]. */
function user_profile_input(int $userId): array
{
    $name = mb_substr(post_str('display_name'), 0, 100);
    $email = post_str('email');
    $errors = [];
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Please enter a valid e-mail address.';
    } elseif ($email !== '' && q('SELECT 1 FROM users WHERE email = ? COLLATE NOCASE AND id != ?', [$email, $userId])->fetchColumn()) {
        $errors[] = 'This e-mail address is already used by another user.';
    }
    return [$name !== '' ? $name : null, $email !== '' ? $email : null, $errors];
}

const PASSWORD_MIN_LENGTH = 12;

/** Why a new password is not acceptable, or null when it is fine. */
function password_problem(string $password, string $username): ?string
{
    if (mb_strlen($password) < PASSWORD_MIN_LENGTH) {
        return 'Password must be at least ' . PASSWORD_MIN_LENGTH . ' characters.';
    }
    if ($username !== '' && mb_stripos($password, $username) !== false) {
        return 'Password must not contain the username.';
    }
    return null;
}

/* Login throttling: after too many failures within the window, further attempts are refused. */
const LOGIN_WINDOW_SECONDS = 15 * 60;
const LOGIN_MAX_FAILURES_IP = 10;
const LOGIN_MAX_FAILURES_USER = 5;

/** Is logging in blocked for this client address or username? */
function login_throttled(string $username): bool
{
    $since = time() - LOGIN_WINDOW_SECONDS;
    $byIp = (int)q('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND created_at > ?', [$_SERVER['REMOTE_ADDR'] ?? '', $since])->fetchColumn();
    $byUser = (int)q('SELECT COUNT(*) FROM login_attempts WHERE username = ? AND created_at > ?', [mb_strtolower($username), $since])->fetchColumn();
    return $byIp >= LOGIN_MAX_FAILURES_IP || $byUser >= LOGIN_MAX_FAILURES_USER;
}

function login_failed(string $username): void
{
    q('DELETE FROM login_attempts WHERE created_at <= ?', [time() - LOGIN_WINDOW_SECONDS]);
    q('INSERT INTO login_attempts (ip, username, created_at) VALUES (?, ?, ?)', [$_SERVER['REMOTE_ADDR'] ?? '', mb_strtolower($username), time()]);
    audit('login_failed', 'user', null, mb_substr($username, 0, 100), ['IP' => ['', (string)($_SERVER['REMOTE_ADDR'] ?? '')]]);
}

/** After a successful login, forget this user's failures (the address's stay, against password spraying). */
function login_succeeded(string $username): void
{
    q('DELETE FROM login_attempts WHERE username = ?', [mb_strtolower($username)]);
}

function login_user(array $user): void
{
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int)$user['id'];
    unset($_SESSION['collection']);
}

function logout_user(): void
{
    $_SESSION = [];
    session_regenerate_id(true);
}

function is_admin(): bool
{
    return (bool)(current_user()['is_admin'] ?? false);
}

/** Audit right: may see item history and the audit log (granted per user, independent of the admin flag). */
function can_audit(): bool
{
    return (bool)(current_user()['can_audit'] ?? false);
}

function require_login(): void
{
    if (!current_user()) {
        $next = $_SERVER['REQUEST_URI'] ?? '';
        redirect(url('login', [], ['next' => $next]));
    }
}

function require_admin(): void
{
    require_login();
    if (!is_admin()) {
        forbidden('The admin area is only available to administrators.');
    }
}

function forbidden(string $msg = 'You do not have permission to do this.'): never
{
    http_response_code(403);
    layout_header('No access');
    echo '<div class="card"><h1>No access</h1><p>' . h($msg) . '</p><p><a href="' . ROOT . 'items">Back to items</a></p></div>';
    layout_footer();
    exit;
}

/** collection_id => 'editor' | 'viewer' for the current user (admins: editor everywhere). */
function user_collection_roles(): array
{
    static $roles = null;
    if ($roles === null) {
        $roles = [];
        if (is_admin()) {
            foreach (q('SELECT id FROM collections')->fetchAll(PDO::FETCH_COLUMN) as $cid) {
                $roles[(int)$cid] = 'editor';
            }
        } elseif ($u = current_user()) {
            foreach (q('SELECT collection_id, role FROM user_collections WHERE user_id = ?', [(int)$u['id']])->fetchAll() as $r) {
                $roles[(int)$r['collection_id']] = $r['role'];
            }
        }
    }
    return $roles;
}

function readable_collection_ids(): array
{
    return array_keys(user_collection_roles());
}

function editable_collection_ids(): array
{
    return array_keys(array_filter(user_collection_roles(), fn($r) => $r === 'editor'));
}

/** Items without a collection are only visible to admins. */
function can_view_collection(?int $cid): bool
{
    return is_admin() || ($cid !== null && isset(user_collection_roles()[$cid]));
}

function can_edit_collection(?int $cid): bool
{
    return is_admin() || ($cid !== null && (user_collection_roles()[$cid] ?? null) === 'editor');
}

function item_collection_id(array $item): ?int
{
    return $item['collection_id'] !== null ? (int)$item['collection_id'] : null;
}

/** Can the current user edit at least one collection (show edit controls at all)? */
function can_edit_anything(): bool
{
    return is_admin() || (bool)editable_collection_ids();
}

/**
 * Collection a new item is added to: the active collection, or — when "All collections" is active —
 * the only collection the user can edit. Returns [ok, collectionId, message].
 */
function new_item_collection(): array
{
    $active = active_collection_id();
    if ($active !== null) {
        return can_edit_collection($active)
            ? [true, $active, '']
            : [false, null, 'You can only view the active collection. Switch to a collection you can edit to add items.'];
    }
    if (is_admin()) {
        return [true, null, ''];
    }
    $editable = editable_collection_ids();
    if (count($editable) === 1) {
        return [true, $editable[0], ''];
    }
    return $editable
        ? [false, null, 'Choose the collection to add items to in the header first.']
        : [false, null, 'You have read-only access.'];
}
