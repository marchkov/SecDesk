<?php

declare(strict_types=1);

namespace SecDesk\Support;

/**
 * Donut segments for the severity counts already shown on the dashboard.
 * Zero counts are omitted. The last segment absorbs rounding so the ring closes.
 */
final class SeverityChart
{
    /**
     * @param array<string, int> $counts
     * @return list<array{severity:string,count:int,start:float,sweep:float}>
     */
    public static function segments(array $counts): array
    {
        $positive = [];
        foreach ($counts as $severity => $count) {
            if ($count > 0) {
                $positive[(string) $severity] = $count;
            }
        }
        $total = array_sum($positive);
        if ($total === 0) {
            return [];
        }
        $segments = [];
        $used = 0;
        $index = 0;
        $last = count($positive);
        $angle = 0;
        foreach ($positive as $severity => $count) {
            $index++;
            if ($index === $last) {
                $hundredths = 10000 - $used;
            } else {
                $hundredths = intdiv($count * 10000, $total);
                $used += $hundredths;
            }
            $sweep = $hundredths / 100;
            $segments[] = [
                'severity' => $severity,
                'count' => $count,
                'start' => $angle / 100,
                'sweep' => $sweep,
            ];
            $angle += $hundredths;
        }

        return $segments;
    }
}
