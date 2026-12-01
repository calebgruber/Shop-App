<?php
declare(strict_types=1);
define('APP_ROOT', dirname(__DIR__));
require APP_ROOT . '/modules/assets/availability/_dates.php';
$checks = 0;
function verify(bool $condition, string $message): void
{
    global $checks;
    $checks++;
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
$default = assets_availability_dates('', '', '2026-12-01');
verify($default['start'] === '2026-12-01' && $default['end'] === '2027-02-28' && count($default['days']) === 90, 'Default includes 90 days across a year boundary.');
$single = assets_availability_dates('2028-02-29', '');
verify($single['days'] === ['2028-02-29'] && $single['end'] === '2028-02-29', 'Start alone queries a single leap day.');
verify(assets_availability_dates('2026-01-01', '2026-01-01')['days'] === ['2026-01-01'], 'Equal endpoints are one day.');
verify(count(assets_availability_dates('2028-01-01', '2028-12-31')['days']) === 366, 'A full leap year is allowed.');
verify(count(assets_availability_dates('2026-01-01', '2026-12-31')['days']) === 365, 'A full common year is allowed.');
foreach (['Europe/London', 'America/New_York', 'Pacific/Auckland'] as $zone) {
    date_default_timezone_set($zone);
    verify(count(assets_availability_dates('2026-03-01', '2026-11-01')['days']) === 246, 'DST must not affect inclusive day count.');
}
foreach ([
    ['2026-02-29', ''], ['2028-02-30', ''], ['2026-04-31', ''],
    ['2026-13-01', ''], ['2026-00-01', ''], ['0000-01-01', ''],
    ['2026-1-01', ''], ['2026-01-01 extra', ''], ["2026-01-01\0", ''],
    [' 2026-01-01', ''], ['today', ''], [[], ''], ['', []],
    ['', '2026-01-01'], ['2026-03-02', '2026-03-01'],
    ['2026-01-01', '2027-01-02'], ['2028-01-01', '2029-01-01'],
    ['2026-01-01', 'not-a-date'], ['10000-01-01', ''],
] as [$first, $last]) {
    try {
        assets_availability_dates($first, $last);
        throw new RuntimeException('Invalid date or range accepted: ' . json_encode([$first, $last]));
    } catch (InvalidArgumentException $expected) {
        verify($expected->getMessage() !== '', 'Validation must explain the problem.');
    }
}
verify(assets_availability_dates('9999-12-31', '')['end'] === '9999-12-31', 'Last supported day works.');
echo "Availability dates: $checks checks passed\n";
