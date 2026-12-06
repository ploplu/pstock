<?php
declare(strict_types=1);

/*
 * Weekly change summary by mail (opt-in per user: My account → Weekly summary). Sent on Mondays for the 7 days before,
 * from the audit log: items added, moved, deleted / restored, lent / returned, maintenance done, and other changes.
 * Users only see changes of collections they can see (administrators all). Weeks without changes send nothing.
 */

require_once __DIR__ . '/mail.php';

const DIGEST_SECTIONS = [
    'added'    => 'Added',
    'moved'    => 'Moved',
    'lent'     => 'Lent / returned',
    'maint'    => 'Maintenance done',
    'changed'  => 'Changed',
    'deleted'  => 'Deleted (in the recycle bin)',
    'restored' => 'Restored',
];

/** Collections the user may see, or null = all (administrator). */
function digest_collections(array $user): ?array
{
    if ($user['is_admin']) {
        return null;
    }
    return array_map('intval', q('SELECT collection_id FROM user_collections WHERE user_id = ?', [(int)$user['id']])->fetchAll(PDO::FETCH_COLUMN));
}

/** The changes since $since (Y-m-d H:i:s) as [section => [item key => ['name', 'code', 'lines' => [...]]]]. */
function digest_build(array $user, string $since): array
{
    $cols = digest_collections($user);
    $where = $cols === null ? '' : ($cols ? ' AND collection_id IN (' . implode(',', $cols) . ')' : ' AND 0');
    $rows = q("SELECT * FROM audit_log WHERE entity = 'item' AND created_at >= ?$where ORDER BY created_at, id", [$since])->fetchAll();
    $codes = [];
    if ($rows) {
        $ids = implode(',', array_unique(array_map(fn($r) => (int)$r['entity_id'], $rows)));
        $codes = q("SELECT id, code FROM items WHERE id IN ($ids)")->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    $out = [];
    $put = function (string $section, array $r, string $line) use (&$out, $codes) {
        $key = (int)$r['entity_id'];
        $out[$section][$key] ??= ['name' => (string)$r['label'], 'code' => $codes[$key] ?? null, 'lines' => []];
        if ($line !== '' && !in_array($line, $out[$section][$key]['lines'], true)) {
            $out[$section][$key]['lines'][] = $line;
        }
    };
    $who = fn(array $r) => ' (' . $r['username'] . ', ' . substr((string)$r['created_at'], 0, 10) . ')';
    foreach ($rows as $r) {
        $changes = json_decode((string)$r['changes'], true) ?: [];
        switch ($r['action']) {
            case 'create':
                $put('added', $r, trim(($changes['Location'][1] ?? '') !== '' ? 'in ' . $changes['Location'][1] : '') . $who($r));
                break;
            case 'delete':
                $put('deleted', $r, trim($who($r)));
                break;
            case 'restore':
                $put('restored', $r, trim($who($r)));
                break;
            case 'update':
            case 'move':
                unset($changes['Bulk']);
                $other = [];
                foreach ($changes as $field => [$old, $new]) {
                    if ($field === 'Location') {
                        $put('moved', $r, ($old !== '' ? $old : '—') . ' → ' . ($new !== '' ? $new : '—') . $who($r));
                    } elseif ($field === 'Lent to') {
                        $put('lent', $r, (str_starts_with((string)$new, 'returned') ? 'back from ' . preg_replace('/ since .*/', '', (string)$old) . ', ' . $new : 'lent to ' . $new) . $who($r));
                    } elseif (str_starts_with((string)$field, 'Maintenance: ') && str_starts_with((string)$new, 'done ')) {
                        $put('maint', $r, substr((string)$field, 13) . ': ' . $new . $who($r));
                    } elseif ($field !== 'Recycle bin' && $field !== 'Updated') {
                        $other[] = (string)$field;
                    }
                }
                if ($other) {
                    $put('changed', $r, implode(', ', $other) . $who($r));
                }
                break;
        }
    }
    // an item added this week is not listed again as "changed"
    foreach (array_keys($out['added'] ?? []) as $k) {
        unset($out['changed'][$k]);
    }
    return array_filter(array_replace(array_fill_keys(array_keys(DIGEST_SECTIONS), []), $out));
}

/** Plain-text mail body. */
function digest_body(array $user, array $sections, string $since): string
{
    $name = trim((string)$user['display_name']) !== '' ? $user['display_name'] : $user['username'];
    $total = array_sum(array_map('count', $sections));
    $lines = ["Hello $name,", '', 'What changed in ' . cfg('app_name') . ' since ' . substr($since, 0, 10) . " ($total item(s)):"];
    foreach ($sections as $key => $items) {
        $lines[] = '';
        $lines[] = mb_strtoupper(DIGEST_SECTIONS[$key]) . ' (' . count($items) . ')';
        $shown = 0;
        foreach ($items as $it) {
            if (++$shown > 40) {
                $lines[] = '  … and ' . (count($items) - 40) . ' more';
                break;
            }
            $lines[] = '- ' . $it['name'] . ($it['code'] !== null ? ' [' . $it['code'] . ']' : '');
            foreach (array_slice($it['lines'], 0, 3) as $l) {
                $lines[] = '    ' . $l;
            }
            if ($key !== 'deleted' && $it['code'] !== null) {
                $lines[] = '    ' . item_url((string)$it['code']);
            }
        }
    }
    $lines[] = '';
    $lines[] = '--';
    $lines[] = 'You get this summary every Monday. Turn it off under My account → Weekly summary: ' . public_base_url() . 'account';
    return implode("\n", $lines);
}

/** Build and mail the summary for one user. Returns null when sent, 'empty' when there was nothing, or the mail error. */
function digest_send(array $user, ?string $since = null): ?string
{
    $since ??= date('Y-m-d H:i:s', strtotime('-7 days'));
    $sections = digest_build($user, $since);
    if (!$sections) {
        return 'empty';
    }
    $total = array_sum(array_map('count', $sections));
    return mail_send((string)$user['email'], cfg('app_name') . ": weekly summary ($total item(s) changed)", digest_body($user, $sections, $since));
}

/** On Mondays, once a day: send the summary to every user who wants it and hasn't had one for 6 days. */
function digest_run_weekly(): void
{
    $today = date('Y-m-d');
    if ((int)date('N') !== 1 || setting_get('digest_day') === $today) {
        return;
    }
    setting_set('digest_day', $today);
    $users = q("SELECT * FROM users WHERE weekly_digest = 1 AND email IS NOT NULL AND trim(email) <> ''
                AND (digest_sent_at IS NULL OR digest_sent_at < datetime('now', 'localtime', '-6 days'))")->fetchAll();
    foreach ($users as $u) {
        try {
            $err = digest_send($u);
            if ($err === null || $err === 'empty') {
                q("UPDATE users SET digest_sent_at = datetime('now', 'localtime') WHERE id = ?", [(int)$u['id']]);
            } else {
                error_log('PolStock weekly summary for ' . $u['username'] . ': ' . $err);
            }
        } catch (Throwable $e) {
            error_log('PolStock weekly summary: ' . $e->getMessage());
        }
    }
}
