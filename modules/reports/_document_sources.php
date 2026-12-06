<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/_lib.php';

/** Source identifiers are application metadata, never SQL or paths. */
function document_report_sources(): array
{
    if (!can('reports.view') || !can('reports.templates')) {
        abort(403);
    }
    $sources = [];
    foreach (reports_visible() as $slug => $report) {
        $sources['standard:' . $slug] = $report['title'];
    }
    require_once __DIR__ . '/_custom.php';
    try {
        $custom = DB::all('SELECT id,name,definition_json FROM custom_reports WHERE created_by=? ORDER BY name,id LIMIT 200', [auth_id()]);
    } catch (PDOException) {
        $custom = []; // Custom-report migrations may not yet be installed.
    }
    foreach ($custom as $report) {
        try {
            custom_report_query(custom_report_definition(json_decode($report['definition_json'], true)));
            $sources['custom:' . $report['id']] = 'Custom · ' . $report['name'];
        } catch (InvalidArgumentException) {
            // Restricted datasets or predicates must not be offered as runnable sources.
        }
    }
    return $sources;
}

function document_report_preview_filters(mixed $raw): array
{
    if (!is_string($raw) || strlen($raw) > 10000) {
        throw new InvalidArgumentException('Report preview filters are too large or invalid.');
    }
    $filters = json_decode($raw, true, 8);
    if (!is_array($filters) || count($filters) > 100 || json_last_error() !== JSON_ERROR_NONE) {
        throw new InvalidArgumentException('Invalid report preview filters.');
    }
    return $filters;
}

/** Use the same execution and authorization path as the real report, with bounded preview rows. */
function document_report_preview_data(mixed $source, mixed $rawFilters = '{}'): array
{
    if (!can('reports.view') || !can('reports.templates')) {
        abort(403);
    }
    if (!is_string($source) || strlen($source) > 90) {
        throw new InvalidArgumentException('Choose a supported report source.');
    }
    $query = document_report_preview_filters($rawFilters);
    if (preg_match('/^standard:([a-z0-9][a-z0-9-]{1,60})$/D', $source, $match)) {
        $report = report_get($match[1]) ?? abort(404);
        if (!report_can_run($report)) {
            abort(403);
        }
        $savedQuery = $_GET;
        try {
            $_GET = $query;
            $filters = report_filter_values($report);
            $result = report_run($report, $filters);
            [$rows] = report_sort($result);
            $result['rows'] = array_slice($rows, 0, 100);
            $summary = report_filter_summary($report, $filters);
        } finally {
            $_GET = $savedQuery;
        }
        $data = ['mode' => 'report', 'show' => $report['title'], 'business' => setting('business.name', 'RMS'),
            'business_address' => setting('business.address', ''), 'reference' => 'Report preview · first 100 rows',
            'filters' => $summary, 'report_money_authorized' => true] + $result;
    } elseif (preg_match('/^custom:([1-9][0-9]{0,9})$/D', $source, $match)) {
        require_once __DIR__ . '/_custom.php';
        $report = custom_report_get((int) $match[1]); // Owner-scoped, including for administrators.
        $definition = $report['definition'];
        if (!can(custom_report_datasets()[$definition['dataset']]['permission'])) {
            abort(403);
        }
        $definition['limit'] = min(100, $definition['limit']);
        $data = custom_report_document(custom_report_run($definition), $report['name']);
    } else {
        throw new InvalidArgumentException('Choose a supported report source.');
    }
    return $data;
}
