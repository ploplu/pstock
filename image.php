<?php
require __DIR__ . '/lib/bootstrap.php';

// Serves item images (stored outside the web root, in data/uploads/items) to users who may see the item,
// and location images (?loc=1, same folder) to every logged-in user, like the locations themselves.
// ?plan=1: the floor plan of the location with this id (lib/plans.php), also for every logged-in user
// ?lib=1: an image of the picture library (Admin → Picture library), also for every logged-in user
$imgId = (int)($_GET['id'] ?? 0);
$isLocation = !empty($_GET['loc']) || !empty($_GET['plan']) || !empty($_GET['lib']); // no collection check
$img = match (true) {
    !empty($_GET['plan']) => q('SELECT file FROM location_plans WHERE location_id = ?', [$imgId])->fetch(),
    !empty($_GET['lib'])  => q('SELECT file FROM library_images WHERE id = ?', [$imgId])->fetch(),
    !empty($_GET['loc'])  => q('SELECT file FROM location_images WHERE id = ?', [$imgId])->fetch(),
    default               => q('SELECT im.file, i.collection_id FROM item_images im JOIN items i ON i.id = im.item_id WHERE im.id = ?', [$imgId])->fetch(),
};
$path = $img ? image_dir() . '/' . basename($img['file']) : '';

if (!$img || !is_file($path)) {
    http_response_code(404);
    exit;
}
if (!$isLocation && !can_view_collection($img['collection_id'] !== null ? (int)$img['collection_id'] : null)) {
    http_response_code(403);
    exit;
}
// ?t=1: the thumbnail (falls back to the photo itself when no thumbnail can be made, e.g. without GD)
if (!empty($_GET['t']) && ($thumb = image_thumb_path($img['file']))) {
    $path = $thumb;
}
$mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
if (!isset(IMAGE_MIMES[$mime])) {
    http_response_code(404);
    exit;
}
header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($path));
header('Cache-Control: private, max-age=31536000'); // URLs carry a version parameter
header('X-Content-Type-Options: nosniff');
readfile($path);
