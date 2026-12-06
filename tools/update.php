<?php
// CLI only: update PolStock from GitHub (see lib/updater.php, settings: 'updater' in config.php / config.local.php).
//   php tools/update.php            install the newest version
//   php tools/update.php check      show installed and newest version
//   php tools/update.php --dry-run  show which files would change
//   php tools/update.php --force    install even if the commit is the same
//   php tools/update.php rollback   restore the files replaced by the last update
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
define('APP_DIR', dirname(__DIR__));
require APP_DIR . '/lib/config.php';
$GLOBALS['config'] = load_config(APP_DIR);
function cfg(string $key)
{
    return $GLOBALS['config'][$key] ?? null;
}
function data_dir(): string
{
    return $GLOBALS['config']['data_dir'];
}
require APP_DIR . '/lib/updater.php';

$args = array_slice($argv, 1);
$cmd = 'update';
foreach ($args as $a) {
    if ($a === 'check' || $a === 'rollback') {
        $cmd = $a;
    } elseif (!in_array($a, ['--dry-run', '--force'], true)) {
        fwrite(STDERR, "Unknown argument: $a\n");
        exit(2);
    }
}
$short = fn(?string $sha) => $sha ? substr($sha, 0, 7) : '-';
try {
    $up = Updater::fromConfig(fn(string $m) => print($m . "\n"));
    if ($cmd === 'check') {
        $r = $up->check();
        $i = $r['installed'];
        echo "Installed: {$i['version']} ({$short($i['sha'])}, {$i['mode']})\n";
        echo "Newest:    " . ($r['latest']['version'] ?? '?') . " ({$short($r['latest']['sha'])}, {$r['latest']['ref']}) on {$up->repo()}\n";
        echo $r['available'] ? "An update is available.\n" : "Up to date.\n";
        foreach ($r['commits'] as $c) {
            echo "  {$short($c['sha'])} {$c['message']}\n";
        }
        exit(0);
    }
    if ($cmd === 'rollback') {
        $r = $up->rollback();
        echo count($r['restored']) . ' file(s) restored, ' . count($r['removed']) . " removed.\n";
        foreach ($r['failed'] as $f) {
            echo "NOT restored: $f\n";
        }
        exit($r['failed'] ? 1 : 0);
    }
    $r = $up->update(in_array('--dry-run', $args, true), in_array('--force', $args, true));
    if ($r['up_to_date']) {
        echo "Already up to date.\n";
        exit(0);
    }
    if ($r['mode'] === 'git') {
        foreach ($r['commits'] as $c) {
            echo "  $c\n";
        }
        echo $r['dry_run'] ? count($r['commits']) . " commit(s) would be pulled.\n" : "Pulled {$short($r['from'])} → {$short($r['to'])}.\n";
        exit(0);
    }
    foreach (['added' => '+', 'changed' => '~', 'deleted' => '-', 'kept' => '!'] as $k => $sign) {
        foreach ($r[$k] as $f) {
            echo "$sign $f" . ($k === 'kept' ? '  (locally changed: kept, new version written as ' . $f . '.new)' : '') . "\n";
        }
    }
    echo ($r['dry_run'] ? 'Would install ' : 'Installed ') . ($r['version'] ?: $short($r['to']))
        . ' (' . (count($r['added']) + count($r['changed']) + count($r['deleted'])) . " file(s))\n";
    if ($r['backup']) {
        echo "Backup of the replaced files: {$r['backup']}\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    exit(1);
}
