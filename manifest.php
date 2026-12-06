<?php
// Web app manifest (/manifest): lets phones install PolStock as an app (home-screen icon, full screen, shortcuts).
// Public, because browsers fetch it without the login cookie; it only reveals the site name.
const PUBLIC_PAGE = true;
require __DIR__ . '/lib/bootstrap.php';

$name = cfg('app_name');
$icon = fn(string $file, int $size, string $purpose = 'any') => [
    'src' => ROOT . 'assets/icons/' . $file . '?v=' . (int)@filemtime(__DIR__ . '/assets/icons/' . $file),
    'sizes' => "{$size}x{$size}", 'type' => 'image/png', 'purpose' => $purpose,
];
$shortcut = fn(string $label, string $page) => ['name' => $label, 'short_name' => $label, 'url' => ROOT . $page,
    'icons' => [$icon('icon-192.png', 192)]];

header('Content-Type: application/manifest+json; charset=utf-8');
header('Cache-Control: no-cache'); // a renamed site shows up on the next install
echo json_encode([
    'id'               => ROOT,
    'name'             => $name,
    'short_name'       => mb_strimwidth($name, 0, 12, ''),
    'description'      => 'Inventory: items, locations, labels' . (shopping_enabled() ? ' and the shopping list.' : '.'),
    'start_url'        => ROOT,
    'scope'            => ROOT,
    'display'          => 'standalone',
    'orientation'      => 'any',
    'background_color' => '#f5f6f8', // --bg in assets/style.css
    'theme_color'      => '#ffffff', // the white top bar
    'icons'            => [
        $icon('icon-192.png', 192),
        $icon('icon-512.png', 512),
        $icon('icon-maskable-512.png', 512, 'maskable'),
    ],
    'shortcuts'        => [
        $shortcut('Scan', 'scan'),
        $shortcut('New item', 'item_edit'),
        ...(shopping_enabled() ? [$shortcut('Shopping list', 'shopping')] : []),
    ],
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
