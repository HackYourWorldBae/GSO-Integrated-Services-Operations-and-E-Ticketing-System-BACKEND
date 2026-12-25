<?php

namespace App\Libraries;

/**
 * DateRangeHelper
 *
 * Converts period filters (year, quarter, month, day) into half-open timestamp
 * ranges [start, end) so SQL predicates stay sargable and can use B-tree indexes
 * instead of wrapping indexed columns in YEAR()/QUARTER()/MONTH()/DATE().
 */
class DateRangeHelper
{
    /**
     * Build a half-open [start, end) range for a period filter.
     * Returns null for 'all' or unrecognized periods.
     *
     * @return array{start: string, end: string}|null
     */
    public static function buildPeriodBounds(
        string $period,
        ?int $year = null,
        ?int $quarter = null,
        ?int $month = null,
        ?string $date = null
    ): ?array {
        $p = strtolower(trim($period));
        if ($p === 'daily') {
            $p = 'day';
        }

        $y = $year ?: (int) date('Y');

        if ($p === 'year') {
            return [
                'start' => sprintf('%04d-01-01 00:00:00', $y),
                'end'   => sprintf('%04d-01-01 00:00:00', $y + 1),
            ];
        }

        if ($p === 'quarter') {
            $q = max(1, min(4, $quarter ?: (int) ceil((int) date('n') / 3)));
            $startMonth = (($q - 1) * 3) + 1;
            $endYear = $q === 4 ? $y + 1 : $y;
            $endMonth = $q === 4 ? 1 : $startMonth + 3;

            return [
                'start' => sprintf('%04d-%02d-01 00:00:00', $y, $startMonth),
                'end'   => sprintf('%04d-%02d-01 00:00:00', $endYear, $endMonth),
            ];
        }

        if ($p === 'month') {
            $m = max(1, min(12, $month ?: (int) date('n')));
            $endYear = $m === 12 ? $y + 1 : $y;
            $endMonth = $m === 12 ? 1 : $m + 1;

            return [
                'start' => sprintf('%04d-%02d-01 00:00:00', $y, $m),
                'end'   => sprintf('%04d-%02d-01 00:00:00', $endYear, $endMonth),
            ];
        }

        if ($p === 'day') {
            $d = ($date && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) ? $date : date('Y-m-d');
            $next = date('Y-m-d', strtotime($d . ' +1 day'));

            return [
                'start' => $d . ' 00:00:00',
                'end'   => $next . ' 00:00:00',
            ];
        }

        return null;
    }

    /**
     * Build a sargable half-open range condition for a single timestamp column.
     *
     * @param list<mixed> $binds
     */
    public static function singleColumnRange(string $column, array $bounds, array &$binds): string
    {
        $binds[] = $bounds['start'];
        $binds[] = $bounds['end'];

        return "({$column} >= ? AND {$column} < ?)";
    }

    /**
     * Build a sargable condition semantically identical to:
     *   COALESCE(c1, c2, ...) >= start AND COALESCE(c1, c2, ...) < end
     *
     * @param list<string> $columns Ordered fallback columns (first non-null wins).
     * @param list<mixed>  $binds
     */
    public static function coalesceRange(array $columns, array $bounds, array &$binds): string
    {
        if (count($columns) === 1) {
            return self::singleColumnRange($columns[0], $bounds, $binds);
        }

        $branches = [];
        $nullChecks = [];
        foreach ($columns as $col) {
            $prefix = !empty($nullChecks) ? implode(' AND ', $nullChecks) . ' AND ' : '';
            $branches[] = "({$prefix}{$col} >= ? AND {$col} < ?)";
            $binds[] = $bounds['start'];
            $binds[] = $bounds['end'];
            $nullChecks[] = "{$col} IS NULL";
        }

        return '(' . implode(' OR ', $branches) . ')';
    }
}
