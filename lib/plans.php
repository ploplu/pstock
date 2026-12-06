<?php
declare(strict_types=1);

/*
 * Floor plans: a location (e.g. a floor or a room) can have a plan image with pins of other locations on it,
 * at positions in % of the image size. The plan is shown on the location page (pins link to the locations), and a
 * location that is pinned on an ancestor's plan shows that plan with its pin highlighted ("Where is it?").
 * Administrators upload plans and place pins, like they manage the locations.
 */

// Only locations of this type (location_types.key) have a floor plan card; null = every location
const PLAN_LOCATION_TYPE = 'floor';

function plan_get(int $locationId): ?array
{
    return q('SELECT * FROM location_plans WHERE location_id = ?', [$locationId])->fetch() ?: null;
}

/** URL of the plan image (with a version, so a replaced image is not cached). */
function plan_image_url(array $plan): string
{
    return url('image', ['id' => (int)$plan['location_id'], 'plan' => 1, 'v' => substr(md5($plan['file']), 0, 8)]);
}

/** Pins of a plan with their locations: [['location_id', 'x', 'y', 'name', 'icon'], ...] (deleted locations left out). */
function plan_pins(int $planId): array
{
    $all = locations_all();
    $out = [];
    foreach (q('SELECT location_id, x, y FROM location_plan_pins WHERE plan_id = ?', [$planId])->fetchAll() as $p) {
        $l = $all[(int)$p['location_id']] ?? null;
        if ($l) {
            $out[] = ['location_id' => (int)$p['location_id'], 'x' => (float)$p['x'], 'y' => (float)$p['y'], 'name' => $l['name'], 'icon' => location_icon($l)];
        }
    }
    return $out;
}

/** Save an uploaded plan image for a location (replacing an older one). Returns an error or null. */
function plan_upload(int $locationId, array $upload): ?string
{
    [$ext, $err] = image_check($upload);
    if ($err !== null || $ext === null) {
        return $err ?? 'Choose an image of the plan (JPG, PNG, GIF or WebP).';
    }
    $old = plan_get($locationId);
    $file = image_save($upload, $ext);
    q('INSERT INTO location_plans (location_id, file) VALUES (?, ?) ON CONFLICT(location_id) DO UPDATE SET file = excluded.file, created_at = datetime(\'now\', \'localtime\')',
        [$locationId, $file]);
    if ($old) {
        image_delete_file($old['file']);
    }
    return null;
}

function plan_delete(int $locationId): void
{
    if ($plan = plan_get($locationId)) {
        q('DELETE FROM location_plans WHERE location_id = ?', [$locationId]); // pins go by cascade
        image_delete_file($plan['file']);
    }
}

/** Replace all pins of a plan from [['location_id', 'x', 'y'], ...]; positions are clamped to 0–100 %. Returns the count. */
function plan_save_pins(int $planId, array $pins): int
{
    $all = locations_all();
    q('DELETE FROM location_plan_pins WHERE plan_id = ?', [$planId]);
    $n = 0;
    $seen = [];
    foreach ($pins as $p) {
        $lid = (int)($p['location_id'] ?? 0);
        if (!isset($all[$lid]) || $lid === $planId || isset($seen[$lid]) || !is_numeric($p['x'] ?? null) || !is_numeric($p['y'] ?? null)) {
            continue;
        }
        $seen[$lid] = true;
        q('INSERT INTO location_plan_pins (plan_id, location_id, x, y) VALUES (?, ?, ?, ?)',
            [$planId, $lid, round(max(0, min(100, (float)$p['x'])), 2), round(max(0, min(100, (float)$p['y'])), 2)]);
        $n++;
    }
    return $n;
}

/**
 * Where a location is on a plan further up: the nearest ancestor with a plan on which this location — or the closest
 * location between them — is pinned. Returns ['plan' => plan row, 'pin' => pinned location id] or null.
 */
function plan_where(int $locationId): ?array
{
    $path = location_path_ids($locationId); // from the top down to this location
    for ($i = count($path) - 2; $i >= 0; $i--) {
        $plan = plan_get((int)$path[$i]);
        if (!$plan) {
            continue;
        }
        $pinned = array_flip(array_map('intval', q('SELECT location_id FROM location_plan_pins WHERE plan_id = ?', [(int)$path[$i]])->fetchAll(PDO::FETCH_COLUMN)));
        for ($j = count($path) - 1; $j > $i; $j--) { // this location first, then its parents
            if (isset($pinned[(int)$path[$j]])) {
                return ['plan' => $plan, 'pin' => (int)$path[$j]];
            }
        }
    }
    return null;
}

/** The plan with its pins (links to the locations); $highlight marks one pin. */
function plan_html(array $plan, ?int $highlight = null, bool $editable = false): string
{
    $pins = plan_pins((int)$plan['location_id']);
    // The box gets the image's proportions and is at most as wide as the page and 80 % of the screen high,
    // so the whole plan is visible and the pins (in % of the box) sit exactly on the image
    $size = @getimagesize(image_dir() . '/' . basename($plan['file']));
    [$w, $hgt] = $size ? [(int)$size[0], (int)$size[1]] : [4, 3];
    $out = '<div class="plan' . ($editable ? ' plan-editable' : '') . '" data-plan="' . (int)$plan['location_id'] . '" style="--plan-ratio: ' . $w . ' / ' . $hgt . '; --plan-w: ' . $w . '; --plan-h: ' . $hgt . '">'
        . '<img src="' . h(plan_image_url($plan)) . '" alt="Plan of ' . h(locations_all()[(int)$plan['location_id']]['name'] ?? '') . '" draggable="false">';
    foreach ($pins as $p) {
        $out .= '<a class="plan-pin' . ($highlight === $p['location_id'] ? ' plan-pin-here' : '') . '" href="' . h(url('locations', ['id' => $p['location_id']])) . '"'
            . ' style="left:' . $p['x'] . '%;top:' . $p['y'] . '%" data-location="' . $p['location_id'] . '" title="' . h($p['name']) . '">'
            . '<span class="plan-pin-dot">' . h($p['icon']) . '</span><span class="plan-pin-label">' . h($p['name']) . '</span></a>';
    }
    return $out . '</div>';
}
