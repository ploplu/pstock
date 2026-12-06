<?php
declare(strict_types=1);

/**
 * Configuration: config.php holds the defaults (part of the program, replaced by updates),
 * config.local.php the settings of this installation (never in git, never touched by the updater).
 * Missing paths default to the data/ folder of the installation.
 */
function load_config(string $appDir): array
{
    $config = require $appDir . '/config.php';
    $local = $appDir . '/config.local.php';
    if (is_file($local)) {
        $config = array_replace_recursive($config, (array)require $local);
    }
    $config['data_dir'] = rtrim(str_replace('\\', '/', (string)($config['data_dir'] ?? '') ?: $appDir . '/data'), '/');
    $config['db_path'] = (string)($config['db_path'] ?? '') ?: $config['data_dir'] . '/stock.sqlite';
    return $config;
}

/** Program version (VERSION file), e.g. "1.0.0". */
function app_version(): string
{
    static $v = null;
    $v ??= trim((string)@file_get_contents(dirname(__DIR__) . '/VERSION')) ?: 'dev';
    return $v;
}
