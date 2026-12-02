<?php
defined('APP_ROOT') || exit;

/** Strict inclusive calendar dates; use UTC so DST cannot change the day count. */
function assets_availability_dates(mixed $start, mixed $end, ?string $today = null): array
{
    $parse = static function (mixed $value, string $label): ?DateTimeImmutable {
        if (!is_string($value)) {
            throw new InvalidArgumentException("$label must be a date in YYYY-MM-DD format.");
        }
        if ($value === '') {
            return null;
        }
        if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $value)) {
            throw new InvalidArgumentException("$label must be a valid date in YYYY-MM-DD format.");
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        if (!$date || $date->format('Y-m-d') !== $value || $date->format('Y') === '0000') {
            throw new InvalidArgumentException("$label must be a valid date in YYYY-MM-DD format.");
        }
        return $date;
    };
    $first = $parse($start, 'Start date');
    $last = $parse($end, 'End date');
    if (!$first && $last) {
        throw new InvalidArgumentException('Choose a start date when using an end date.');
    }
    if (!$first) {
        $first = $parse($today ?? date('Y-m-d'), 'Today');
        $last = $first->modify('+89 days');
    }
    $last ??= $first;
    if ($last < $first) {
        throw new InvalidArgumentException('End date must be on or after start date.');
    }
    $count = (int) $first->diff($last)->days + 1;
    if ($count > 366 || strlen($last->format('Y-m-d')) !== 10) {
        throw new InvalidArgumentException('Choose a range of at most 366 days, including both dates.');
    }
    $days = [];
    for ($day = $first; $day <= $last; $day = $day->modify('+1 day')) {
        $days[] = $day->format('Y-m-d');
    }
    return ['start' => $first->format('Y-m-d'), 'end' => $last->format('Y-m-d'), 'days' => $days];
}
