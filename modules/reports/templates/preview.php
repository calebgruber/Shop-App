<?php
/**
 * POST {_csrf, definition_json, kind, show_id, report_source, report_filters_json} → JSON preview.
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
    json_response(['ok' => true] + document_preview_payload(input('definition_json'), input('kind'), max(0, (int) int_in('show_id', 0)),
        input('report_source', ''), input('report_filters_json', '{}')));
} catch (InvalidArgumentException $ex) {
    json_response(['ok' => false, 'error' => $ex->getMessage()], 422);
} catch (HttpException $ex) {
    json_response(['ok' => false, 'error' => $ex->status === 403 ? 'You do not have access to this preview source.' : 'Preview unavailable.'], $ex->status);
} catch (Throwable $ex) {
    error_log('Document preview failed: ' . $ex->getMessage());
    json_response(['ok' => false, 'error' => 'This preview source could not be run. The last valid preview is retained.'], 503);
}
