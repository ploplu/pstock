<?php
declare(strict_types=1);

/*
 * Network import (Admin → Network import): IP and MAC addresses of hosts from a CSV file, e.g. the client list of a
 * router, a DHCP server or a network scanner. Columns used: "MAC Address", "IP Address", "Name" (others are ignored).
 *
 * Items are matched to rows; no items are created. Each row is matched to one NIC entry:
 *   1. by its MAC address: the NIC with that MAC gets the row's IP address;
 *   2. else by the item name (the part before the first "." too, "nas.home.lan" = "NAS"): the NIC with the row's IP
 *      gets its MAC; otherwise the item's only NIC without a MAC, or its only NIC at all (that replaces a MAC).
 *      An item that can have a NIC (the NIC field applies to its category) but has none yet gets a new NIC with the
 *      row's addresses; its type (LAN / WLAN / VPN) is the most common one in the same /24 network, changeable in the preview.
 * network_import_plan() only reads: it returns the proposed changes for the admin to approve;
 * network_import_apply() writes the approved ones, after checking that nothing changed in the meantime.
 */

require_once __DIR__ . '/import.php';

/** Column of the file → its key ('mac', 'ip', 'name'), by the normalised header (see import_norm()). */
const NETWORK_IMPORT_COLUMNS = [
    'mac'  => ['macaddress', 'mac', 'macadresse', 'adressemac', 'physicaladdress', 'hardwareaddress'],
    'ip'   => ['ipaddress', 'ip', 'ipadresse', 'adresseip', 'ipv4', 'ipv4address'],
    'name' => ['name', 'nom', 'devicename', 'clientname', 'alias'],
    // the host name the device reports (e.g. "shellyplusplugs-08f9e0fdb2d4"): tried after "Name"
    'hostname' => ['hostname', 'host', 'dnsname'],
];

/** Lower-case name for matching, and its first label ("NAS.home.lan" → "nas"). */
function network_import_names(string $name): array
{
    $n = mb_strtolower(trim($name));
    $short = explode('.', $n, 2)[0];
    return array_values(array_unique(array_filter([$n, $short], fn($v) => $v !== '')));
}

/**
 * Every NIC entry of every item: list of ['item_id', 'field_id', 'index', 'type', 'ip', 'mac'], plus the items
 * (id → name, code, collection_id, active), the field definitions, and the items without a NIC that could have one
 * (id → the same + field_id: the first NIC field that applies to the item).
 */
function network_import_nics(): array
{
    $fields = array_column(array_filter(custom_fields_all(), fn($f) => $f['field_type'] === 'nic'), null, 'id');
    $nics = [];
    $items = [];
    $bare = [];
    if (!$fields) {
        return [$nics, $items, $fields, $bare];
    }
    $ids = implode(',', array_map('intval', array_keys($fields)));
    foreach (q("SELECT v.item_id, v.field_id, v.value, i.name, i.code, i.collection_id, i.active FROM item_field_values v
                JOIN items i ON i.id = v.item_id WHERE v.field_id IN ($ids) AND COALESCE(v.value, '') <> ''
                ORDER BY i.name COLLATE NOCASE, v.field_id")->fetchAll() as $r) {
        $entries = field_entries($fields[(int)$r['field_id']], $r['value']);
        foreach ($entries as $index => $e) {
            $nics[] = ['item_id' => (int)$r['item_id'], 'field_id' => (int)$r['field_id'], 'index' => $index] + $e;
        }
        if ($entries) {
            $items[(int)$r['item_id']] = ['name' => (string)$r['name'], 'code' => (string)$r['code'],
                'collection_id' => $r['collection_id'] !== null ? (int)$r['collection_id'] : null, 'active' => (int)$r['active']];
        }
    }
    // items the NIC field applies to (by category / collection), without any NIC entry yet
    foreach (q('SELECT i.id, i.name, i.code, i.collection_id, i.active, f.id AS field_id FROM items i
                JOIN custom_fields f ON f.id IN (' . $ids . ') AND ' . custom_field_applies_sql('f', 'i') . '
                ORDER BY f.sort_order, f.id')->fetchAll() as $r) {
        $id = (int)$r['id'];
        if (!isset($items[$id]) && !isset($bare[$id])) {
            $bare[$id] = ['name' => (string)$r['name'], 'code' => (string)$r['code'], 'field_id' => (int)$r['field_id'],
                'collection_id' => $r['collection_id'] !== null ? (int)$r['collection_id'] : null, 'active' => (int)$r['active']];
        }
    }
    return [$nics, $items, $fields, $bare];
}

/** The NIC type for a new NIC with this IP: the most common type of the NICs in the same IPv4 /24 network, else of all. */
function network_import_guess_type(array $nics, ?string $ip): string
{
    $net = fn(string $a): ?string => filter_var($a, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? substr($a, 0, (int)strrpos($a, '.')) : null;
    $count = fn(array $list): array => array_count_values(array_column($list, 'type'));
    $types = $ip !== null && $net($ip) !== null ? $count(array_filter($nics, fn($x) => $x['ip'] !== '' && $net($x['ip']) === $net($ip))) : [];
    $types = $types ?: $count($nics);
    arsort($types);
    return (string)(array_key_first($types) ?? NIC_TYPES[0]);
}

/**
 * The proposed changes of a CSV file. Returns:
 *   changes:   list of ['key', 'line', 'item_id', 'item', 'code', 'field', 'type', 'old' => [ip, mac], 'new' => [ip, mac],
 *              'by' => 'mac'|'name', 'notes' => [..], 'checked' => bool]
 *   unchanged: number of rows whose NIC already has these addresses
 *   unknown:   list of ['line', 'mac', 'ip', 'name', 'reason'] (no host found, or not clear which NIC)
 *   errors:    [line => message] (unreadable rows)
 *   rows, columns, ignored
 */
function network_import_plan(string $path): array
{
    [$headers, $rows] = import_read_csv($path);
    $col = [];
    $ignored = [];
    foreach ($headers as $i => $hd) {
        $n = import_norm($hd);
        $key = null;
        foreach (NETWORK_IMPORT_COLUMNS as $k => $names) {
            if (!isset($col[$k]) && in_array($n, $names, true)) {
                $key = $k;
            }
        }
        $key !== null ? $col[$key] = $i : ($hd !== '' ? $ignored[] = $hd : null);
    }
    if (!isset($col['mac']) && !isset($col['name']) && !isset($col['hostname'])) {
        throw new RuntimeException(t('The file needs a column “MAC Address” or “Name” (and “IP Address”).'));
    }
    if (!$rows) {
        throw new RuntimeException(t('The file has column names but no rows below them ({n} line(s) read). Check that it is the complete export, saved as CSV.', ['n' => count(file($path, FILE_SKIP_EMPTY_LINES) ?: [])]));
    }

    [$nics, $items, $fields, $bare] = network_import_nics();
    if (!$nics && !$bare) {
        throw new RuntimeException(t('No item has a network interface (NIC) yet.'));
    }
    $byMac = [];
    $byName = [];
    $ipOwners = []; // IP → item ids that have it (any NIC or IP field), for the "already used" note
    foreach ($nics as $k => $nic) {
        if ($nic['mac'] !== '') {
            $byMac[$nic['mac']][] = $k;
        }
    }
    foreach ($items + $bare as $id => $it) { // ids never overlap: $bare has only items without NIC entries
        foreach (network_import_names($it['name']) as $n) {
            $byName[$n][$id] = true;
        }
    }
    foreach (q("SELECT item_id, value FROM item_addresses WHERE kind = 'ip'")->fetchAll() as $a) {
        $ipOwners[(string)$a['value']][(int)$a['item_id']] = true;
    }

    $res = ['changes' => [], 'unchanged' => 0, 'unknown' => [], 'errors' => [], 'rows' => count($rows),
            'columns' => array_map(fn($i) => $headers[$i], array_values($col)), 'ignored' => $ignored];
    $taken = []; // NIC key → line of the row that already changes it

    foreach ($rows as $n => $r) {
        $line = $n + 2;
        $rawMac = isset($col['mac']) ? trim((string)($r[$col['mac']] ?? '')) : '';
        $rawIp = isset($col['ip']) ? trim((string)($r[$col['ip']] ?? '')) : '';
        $names = []; // "Name" first, then "Hostname"
        foreach (['name', 'hostname'] as $k) {
            if (isset($col[$k]) && ($v = trim((string)($r[$col[$k]] ?? ''))) !== '') {
                $names[] = $v;
            }
        }
        $name = $names[0] ?? '';
        $mac = $rawMac !== '' ? mac_normalize($rawMac) : null;
        $ip = $rawIp !== '' ? ip_normalize($rawIp) : null;
        if ($ip !== null && str_contains($ip, '/')) {
            $ip = null; // a network, not a host address
        }
        $bad = [];
        if ($rawMac !== '' && $mac === null) {
            $bad[] = t('“{name}” is not a MAC address.', ['name' => $rawMac]);
        }
        if ($rawIp !== '' && $ip === null) {
            $bad[] = t('“{name}” is not an IP address.', ['name' => $rawIp]);
        }
        if ($mac === null && $ip === null) {
            $bad ? $res['errors'][$line] = implode(' ', $bad) : null; // a row without addresses is skipped silently
            continue;
        }
        $unknown = function (string $reason) use (&$res, $line, $mac, $rawMac, $ip, $rawIp, $name, $bad): void {
            $res['unknown'][] = ['line' => $line, 'mac' => $mac ?? $rawMac, 'ip' => $ip ?? $rawIp, 'name' => $name, 'reason' => implode(' ', [...$bad, $reason])];
        };

        // 1. by MAC address, 2. by name
        $target = null;
        $by = 'mac';
        if ($mac !== null && isset($byMac[$mac])) {
            if (count(array_unique(array_map(fn($k) => $nics[$k]['item_id'], $byMac[$mac]))) > 1) {
                $unknown(t('This MAC address is saved on several items.'));
                continue;
            }
            $target = $byMac[$mac][0];
        } elseif ($names) {
            $by = 'name';
            $found = [];
            foreach ($names as $candidate) { // the first column that finds an item wins
                foreach (network_import_names($candidate) as $nm) {
                    $found += $byName[$nm] ?? [];
                }
                if ($found) {
                    break;
                }
            }
            if (count($found) > 1) {
                $unknown(t('Several items have this name.'));
                continue;
            }
            if (!$found) {
                $unknown(t('No item with a NIC has this MAC address or name.'));
                continue;
            }
            $itemId = (int)array_key_first($found);
            if (isset($bare[$itemId])) {
                // no NIC yet: propose a new one with the row's addresses
                $item = $bare[$itemId];
                $key = $itemId . ':' . $item['field_id'] . ':new';
                if (isset($taken[$key])) {
                    $unknown(t('Row {n} already changes this NIC.', ['n' => $taken[$key]]));
                    continue;
                }
                $taken[$key] = $line;
                $new = ['ip' => $ip ?? '', 'mac' => $mac ?? ''];
                $notes = [...$bad, t('New NIC: the item had no network interface yet.')];
                $checked = true;
                if ($new['ip'] !== '' && ($others = array_diff_key($ipOwners[$new['ip']] ?? [], [$itemId => true]))) {
                    $notes[] = t('{name} is also saved on: {items}', ['name' => $new['ip'], 'items' => implode(', ', array_map(
                        fn($id) => (string)(q('SELECT name FROM items WHERE id = ?', [$id])->fetchColumn() ?: '#' . $id), array_keys($others)))]);
                }
                if (!can_edit_collection($item['collection_id'])) {
                    $notes[] = t('You cannot edit items of this collection.');
                    $checked = false;
                }
                $res['changes'][] = [
                    'key' => $key, 'line' => $line, 'item_id' => $itemId, 'item' => $item['name'], 'code' => $item['code'], 'active' => $item['active'],
                    'field' => (string)$fields[$item['field_id']]['name'], 'type' => network_import_guess_type($nics, $ip), 'new_nic' => true,
                    'old' => ['ip' => '', 'mac' => ''], 'new' => $new, 'by' => 'name', 'notes' => $notes, 'checked' => $checked,
                ];
                continue;
            }
            $mine = array_filter($nics, fn($x) => $x['item_id'] === $itemId);
            $sameIp = array_keys(array_filter($mine, fn($x) => $ip !== null && $x['ip'] === $ip));
            $noMac = array_keys(array_filter($mine, fn($x) => $x['mac'] === ''));
            $target = match (true) {
                count($sameIp) === 1 => $sameIp[0],
                count($noMac) === 1 => $noMac[0],
                count($mine) === 1 => array_key_first($mine),
                default => null,
            };
            if ($target === null) {
                $unknown(t('“{name}” has several NICs: it is not clear which one is meant.', ['name' => $items[$itemId]['name']]));
                continue;
            }
        } else {
            $unknown(t('No item with a NIC has this MAC address.'));
            continue;
        }

        $nic = $nics[$target];
        $item = $items[$nic['item_id']];
        $new = ['ip' => $ip ?? $nic['ip'], 'mac' => $mac ?? $nic['mac']];
        if ($new['ip'] === $nic['ip'] && $new['mac'] === $nic['mac']) {
            $bad ? $res['errors'][$line] = implode(' ', $bad) : $res['unchanged']++;
            continue;
        }
        $key = $nic['item_id'] . ':' . $nic['field_id'] . ':' . $nic['index'];
        if (isset($taken[$key])) {
            $unknown(t('Row {n} already changes this NIC.', ['n' => $taken[$key]]));
            continue;
        }
        $taken[$key] = $line;

        $notes = $bad;
        $checked = true;
        if ($nic['mac'] !== '' && $new['mac'] !== $nic['mac']) {
            $notes[] = t('Replaces the MAC address: a new network card, or another device with this name?');
            $checked = false;
        }
        if ($nic['ip'] === '' && $new['ip'] !== '') {
            $notes[] = t('The NIC uses DHCP: the address becomes a fixed one.');
        }
        if ($new['ip'] !== $nic['ip'] && ($others = array_diff_key($ipOwners[$new['ip']] ?? [], [$nic['item_id'] => true]))) {
            $notes[] = t('{name} is also saved on: {items}', ['name' => $new['ip'], 'items' => implode(', ', array_map(
                fn($id) => (string)(q('SELECT name FROM items WHERE id = ?', [$id])->fetchColumn() ?: '#' . $id), array_keys($others)))]);
        }
        if ($by === 'mac' && $name !== '' && !array_intersect(array_merge(...array_map('network_import_names', $names)), network_import_names($item['name']))) {
            $notes[] = t('Name in the file: {name}', ['name' => $name]);
        }
        if (!can_edit_collection($item['collection_id'])) {
            $notes[] = t('You cannot edit items of this collection.');
            $checked = false;
        }
        $res['changes'][] = [
            'key' => $key, 'line' => $line, 'item_id' => $nic['item_id'], 'item' => $item['name'], 'code' => $item['code'], 'active' => $item['active'],
            'field' => (string)$fields[$nic['field_id']]['name'], 'type' => $nic['type'],
            'old' => ['ip' => $nic['ip'], 'mac' => $nic['mac']], 'new' => $new, 'by' => $by, 'notes' => $notes, 'checked' => $checked,
        ];
    }
    return $res;
}

/**
 * Apply the approved changes (from network_import_plan()). A NIC whose addresses changed since the preview is skipped.
 * Returns ['applied' => n, 'items' => n, 'skipped' => [message, …]].
 */
function network_import_apply(array $changes): array
{
    $fields = array_column(array_filter(custom_fields_all(), fn($f) => $f['field_type'] === 'nic'), null, 'id');
    $byItem = [];
    foreach ($changes as $c) {
        $byItem[(int)$c['item_id']][] = $c;
    }
    $res = ['applied' => 0, 'items' => 0, 'skipped' => []];
    $pdo = db();
    $pdo->beginTransaction();
    try {
        foreach ($byItem as $itemId => $list) {
            $collection = item_collection_of($itemId);
            if (!can_edit_collection($collection)) {
                $res['skipped'][] = t('{name}: you cannot edit items of this collection.', ['name' => $list[0]['item']]);
                continue;
            }
            $before = item_snapshot($itemId);
            $done = 0;
            foreach ($list as $c) {
                [, $fieldId, $index] = explode(':', (string)$c['key']);
                $fieldId = (int)$fieldId;
                $f = $fields[$fieldId] ?? null;
                $raw = $f ? q('SELECT value FROM item_field_values WHERE item_id = ? AND field_id = ?', [$itemId, $fieldId])->fetchColumn() : false;
                $entries = $f && $raw !== false ? field_entries($f, (string)$raw) : [];
                if ($index === 'new') {
                    // a new NIC: only while the item still has none
                    if (!$f || $entries) {
                        $res['skipped'][] = t('{name}: the NIC was changed in the meantime.', ['name' => $c['item']]);
                        continue;
                    }
                    $type = in_array($c['type'], NIC_TYPES, true) ? $c['type'] : NIC_TYPES[0];
                    q('INSERT INTO item_field_values (item_id, field_id, value) VALUES (?, ?, ?) ON CONFLICT(item_id, field_id) DO UPDATE SET value = excluded.value',
                        [$itemId, $fieldId, field_encode($f, [['type' => $type, 'ip' => (string)$c['new']['ip'], 'mac' => (string)$c['new']['mac']]])]);
                    $done++;
                    continue;
                }
                $index = (int)$index;
                $cur = $entries[$index] ?? null;
                if ($cur === null || $cur['ip'] !== $c['old']['ip'] || $cur['mac'] !== $c['old']['mac']) {
                    $res['skipped'][] = t('{name}: the NIC was changed in the meantime.', ['name' => $c['item']]);
                    continue;
                }
                $entries[$index] = ['type' => $cur['type'], 'ip' => (string)$c['new']['ip'], 'mac' => (string)$c['new']['mac']];
                q('UPDATE item_field_values SET value = ? WHERE item_id = ? AND field_id = ?', [field_encode($f, $entries), $itemId, $fieldId]);
                $done++;
            }
            if ($done) {
                q("UPDATE items SET updated_at = datetime('now', 'localtime') WHERE id = ?", [$itemId]);
                if ($diff = audit_diff($before, item_snapshot($itemId))) {
                    audit('import', 'item', $itemId, (string)($before['Name'] ?? ''), $diff, $collection);
                }
                $res['applied'] += $done;
                $res['items']++;
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return $res;
}
