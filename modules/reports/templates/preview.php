<?php
/**
 * POST {_csrf, definition_json, kind, show_id} → JSON {ok, html, source, notice} | {ok:false, error}.
 * Renders the editor preview server-side with document_render() so it matches print and PDF exactly.
 */
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_documents.php';
header('Cache-Control: private, no-store');
if (!is_post()) {
    header('Allow: POST');
    json_response(['ok' => false, 'error' => 'Use POST.'], 405);
}
if (!csrf_valid()) {
    json_response(['ok' => false, 'error' => 'Your session expired. Reload the page to keep editing.'], 419);
}
if (!can('reports.view') || !can('reports.templates')) {
    json_response(['ok' => false, 'error' => 'You do not have permission to edit templates.'], 403);
}
try {
    json_response(['ok' => true] + document_preview_payload(input('definition_json'), input('kind'), max(0, (int) int_in('show_id', 0))));
} catch (InvalidArgumentException $ex) {
    json_response(['ok' => false, 'error' => $ex->getMessage()], 422);
} catch (HttpException $ex) {
    json_response(['ok' => false, 'error' => $ex->status === 403 ? 'You do not have access to show data.' : 'Preview unavailable.'], $ex->status);
}
