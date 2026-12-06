<?php
defined('APP_ROOT') || exit;

/**
 * Shared business rules used by several modules (projects, assets, reports).
 * Keep calculations here so every screen and report agrees.
 */

/** Number of hire days for a date range (inclusive of part days, minimum 1). */
function hire_days(?string $start, ?string $end): int
{
    if (!$start || !$end) {
        return 1;
    }
    $s = strtotime(substr($start, 0, 10));
    $e = strtotime(substr($end, 0, 10));
    if ($s === false || $e === false || $e < $s) {
        return 1;
    }
    return (int) floor(($e - $s) / 86400) + 1;
}

/**
 * Hire price for one asset over $days: full weeks at the week rate plus the
 * remaining days at the day rate (capped at the week rate), then discount.
 * A custom price overrides the calculation (discount still applies).
 */
function hire_price(float $dayRate, float $weekRate, int $days, ?float $customPrice = null, float $discountPct = 0.0): float
{
    if ($customPrice !== null) {
        $price = $customPrice;
    } else {
        $weeks = intdiv(max(1, $days), 7);
        $rem = max(1, $days) % 7;
        $remPrice = $rem * $dayRate;
        if ($weekRate > 0 && $remPrice > $weekRate) {
            $remPrice = $weekRate;
        }
        $price = $weeks * ($weekRate > 0 ? $weekRate : $dayRate * 7) + $remPrice;
    }
    $discountPct = max(0.0, min(100.0, $discountPct));
    return round($price * (1 - $discountPct / 100), 2);
}

/**
 * SQL snippet returning effective asset rates/value (asset override, else type default).
 * Use with "FROM assets a JOIN asset_types t ON t.id = a.asset_type_id".
 */
function asset_rate_sql(): string
{
    return 'COALESCE(a.day_rate, t.day_rate) AS eff_day_rate, COALESCE(a.week_rate, t.week_rate) AS eff_week_rate, '
        . 'COALESCE(a.value, t.value) AS eff_value, COALESCE(a.mass_kg, t.mass_kg) AS eff_mass_kg';
}

/**
 * All assets on a project with their computed line price.
 * Returns rows with: pa.*, asset tag/type/category, eff_* rates, line_price.
 */
function project_asset_lines(array $project): array
{
    $rows = DB::all(
        'SELECT pa.*, a.tag, a.serial, a.asset_type_id, t.name AS type_name, t.category_id, c.name AS category_name, c.color AS category_color, c.icon AS category_icon,
                s.name AS assignment_status, s.color AS assignment_color, ' . asset_rate_sql() . '
           FROM project_assets pa
           JOIN assets a ON a.id = pa.asset_id
           JOIN asset_types t ON t.id = a.asset_type_id
      LEFT JOIN asset_categories c ON c.id = t.category_id
      LEFT JOIN assignment_statuses s ON s.id = pa.assignment_status_id
          WHERE pa.project_id = ?
       ORDER BY c.sort_order, t.name, a.tag',
        [$project['id']]
    );
    $days = hire_days($project['start_at'] ?? null, $project['end_at'] ?? null);
    foreach ($rows as &$r) {
        $r['line_price'] = hire_price(
            (float) $r['eff_day_rate'],
            (float) $r['eff_week_rate'],
            $days,
            $r['custom_price'] !== null ? (float) $r['custom_price'] : null,
            (float) $r['discount_pct']
        ) * (int) ($r['quantity'] ?? 1);
    }
    unset($r);
    return $rows;
}

/**
 * Finance summary for a project:
 *   hire (asset lines), sales, subhire, staff, total (charges), received, outstanding.
 */
function project_finance(array $project): array
{
    $orderVersion = (int) DB::value('SELECT version FROM project_orders WHERE project_id = ?', [$project['id']]);
    $hire = $orderVersion > 0
        ? (float) DB::value('SELECT COALESCE(SUM((required_quantity + spare_quantity) * rental_price), 0) FROM project_order_lines WHERE project_id = ?', [$project['id']])
        : 0.0;
    if ($orderVersion === 0) {
        foreach (project_asset_lines($project) as $l) {
            $hire += $l['line_price'];
        }
    }
    $sums = ['received' => 0.0, 'sale' => 0.0, 'subhire' => 0.0, 'staff' => 0.0];
    foreach (DB::all('SELECT type, SUM(amount * quantity) AS total FROM project_payments WHERE project_id = ? GROUP BY type', [$project['id']]) as $r) {
        $sums[$r['type']] = (float) $r['total'];
    }
    $total = round($hire + $sums['sale'] + $sums['subhire'] + $sums['staff'], 2);
    return [
        'hire'        => round($hire, 2),
        'sales'       => $sums['sale'],
        'subhire'     => $sums['subhire'],
        'staff'       => $sums['staff'],
        'total'       => $total,
        'received'    => $sums['received'],
        'outstanding' => round($total - $sums['received'], 2),
    ];
}

/**
 * Projects (other than $excludeProjectId) that already hold $assetId in an
 * overlapping date range and whose status has not released the assets.
 */
function asset_clashes(int $assetId, ?string $start, ?string $end, int $excludeProjectId = 0): array
{
    if (!$start || !$end) {
        return [];
    }
    return DB::all(
        'SELECT p.id, p.name, p.start_at, p.end_at
           FROM project_assets pa
           JOIN projects p ON p.id = pa.project_id
      LEFT JOIN project_statuses s ON s.id = p.status_id
          WHERE pa.asset_id = :asset AND p.id <> :exclude AND p.deleted_at IS NULL
            AND COALESCE(s.assets_released, 0) = 0
            AND pa.quantity > pa.returned_quantity
            AND p.start_at <= :end AND p.end_at >= :start',
        ['asset' => $assetId, 'exclude' => $excludeProjectId, 'start' => $start, 'end' => $end]
    );
}

/** Open maintenance jobs flagging/blocking an asset. */
function asset_open_jobs(int $assetId): array
{
    return DB::all(
        'SELECT j.id, j.title, j.block_assets, j.flag_assets, s.name AS status, s.color AS status_color
           FROM maintenance_job_assets ja
           JOIN maintenance_jobs j ON j.id = ja.job_id
      LEFT JOIN maintenance_statuses s ON s.id = j.status_id
          WHERE ja.asset_id = ? AND j.deleted_at IS NULL AND COALESCE(s.is_closed, 0) = 0',
        [$assetId]
    );
}

/** Next free asset tag using the configured prefix + zero padding (e.g. A-0042). */
function next_asset_tag(): string
{
    $prefix = (string) setting('assets.tag_prefix', 'A-');
    $pad = max(1, min(10, (int) setting('assets.tag_padding', 4)));
    $n = (int) DB::value('SELECT COUNT(*) FROM assets') + 1;
    do {
        $tag = $prefix . str_pad((string) $n, $pad, '0', STR_PAD_LEFT);
        $n++;
    } while (DB::value('SELECT 1 FROM assets WHERE tag = ?', [$tag]));
    return $tag;
}
