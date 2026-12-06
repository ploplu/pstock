<?php
// CLI only: draws the app icons (a box on the brand blue) into assets/icons/, used by the web app manifest.
// Run it again only to change the icons:  php tools/make_icons.php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
if (!function_exists('imagecreatetruecolor')) {
    fwrite(STDERR, "The GD extension is needed.\n");
    exit(1);
}

$dir = dirname(__DIR__) . '/assets/icons';
if (!is_dir($dir)) {
    mkdir($dir, 0775, true);
}

/**
 * $size px icon. $rounded: transparent rounded corners (normal icon) or full bleed (maskable / Apple, which round it themselves).
 * $scale: size of the box (maskable icons keep it inside the central safe zone).
 */
function draw_icon(int $size, bool $rounded, float $scale): GdImage
{
    $ss = 4; // drawn 4× larger, then scaled down = smooth edges
    $s = $size * $ss;
    $im = imagecreatetruecolor($s, $s);
    imagealphablending($im, false);
    imagesavealpha($im, true);
    imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
    imagealphablending($im, true);

    $blue = imagecolorallocate($im, 0x25, 0x63, 0xeb);
    if ($rounded) {
        $r = (int)($s * 0.22);
        imagefilledrectangle($im, $r, 0, $s - 1 - $r, $s - 1, $blue);
        imagefilledrectangle($im, 0, $r, $s - 1, $s - 1 - $r, $blue);
        foreach ([[$r, $r], [$s - 1 - $r, $r], [$r, $s - 1 - $r], [$s - 1 - $r, $s - 1 - $r]] as [$cx, $cy]) {
            imagefilledellipse($im, $cx, $cy, 2 * $r, 2 * $r, $blue);
        }
    } else {
        imagefilledrectangle($im, 0, 0, $s - 1, $s - 1, $blue);
    }

    // An open-looking cardboard box in three shades, seen from above
    $p = fn(float $x, float $y): array => [(int)round(($s / 2) + ($x - 0.5) * $scale * $s), (int)round(($s / 2) + ($y - 0.53) * $scale * $s)];
    $poly = function (array $pts, int $color) use ($im, $p): void {
        $flat = [];
        foreach ($pts as [$x, $y]) {
            array_push($flat, ...$p($x, $y));
        }
        imagefilledpolygon($im, $flat, $color);
    };
    $top = imagecolorallocate($im, 0xdb, 0xea, 0xfe);
    $left = imagecolorallocate($im, 0xff, 0xff, 0xff);
    $right = imagecolorallocate($im, 0xbf, 0xdb, 0xfe);
    $tape = imagecolorallocate($im, 0x93, 0xc5, 0xfd);
    $poly([[0.5, 0.20], [0.82, 0.36], [0.5, 0.52], [0.18, 0.36]], $top);     // lid
    $poly([[0.18, 0.36], [0.5, 0.52], [0.5, 0.88], [0.18, 0.72]], $left);    // front left
    $poly([[0.5, 0.52], [0.82, 0.36], [0.82, 0.72], [0.5, 0.88]], $right);   // front right
    $poly([[0.30, 0.30], [0.38, 0.26], [0.70, 0.42], [0.62, 0.46]], $tape);  // tape across the lid

    $out = imagecreatetruecolor($size, $size);
    imagealphablending($out, false);
    imagesavealpha($out, true);
    imagecopyresampled($out, $im, 0, 0, 0, 0, $size, $size, $s, $s);
    return $out;
}

$icons = [
    'icon-192.png'          => [192, true, 0.78],
    'icon-512.png'          => [512, true, 0.78],
    'icon-maskable-512.png' => [512, false, 0.58],
    'apple-touch-icon.png'  => [180, false, 0.70],
];
foreach ($icons as $file => [$size, $rounded, $scale]) {
    imagepng(draw_icon($size, $rounded, $scale), "$dir/$file", 9);
    echo "assets/icons/$file\n";
}
