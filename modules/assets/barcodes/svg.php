<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/_render.php';
if (is_post()) { abort(405); }
$barcode = DB::one(
    'SELECT b.* FROM asset_barcodes b LEFT JOIN assets a ON a.id = b.asset_id
     WHERE b.id = ? AND (b.asset_id IS NULL OR a.deleted_at IS NULL)', [route_id()]
) ?? abort(404);
try {
    $svg = assets_barcode_svg($barcode['value'], $barcode['type']);
} catch (DomainException $ex) { abort(422, $ex->getMessage()); }
page(['layout' => false]);
header('Content-Type: image/svg+xml; charset=utf-8');
header('Content-Security-Policy: default-src \'none\'; sandbox');
header('Cache-Control: private, no-store');
header('Content-Disposition: inline; filename="barcode-' . (int) $barcode['id'] . '.svg"');
echo $svg;
