<?php

namespace App\Domain\Reporting;

use App\Domain\Ledger\Money;

final class ReportSnapshot
{
    /** Compute totals and hash for full filtered data, keeping only page or streaming into a spool. */
    public static function scan(array $report, int $page = 1, int $size = 20, $spool = null): array
    {
        $count = 0;
        $rows = [];
        $totals = $report['summary'];
        $byDirection = $report['report'] === 'aging';
        foreach ($report['sum'] as $field) {
            foreach ($byDirection ? ['AR', 'AP'] : [''] as $prefix) {
                $totals[trim($prefix.' '.$report['columns'][$field])] = Money::ZERO;
            }
        }
        $hash = hash_init('sha256');
        hash_update($hash, json_encode([$report['report'], $report['filters'], $report['columns'], $report['title'], $report['summary'], $report['company'], $report['currency'], $report['timezone']], JSON_THROW_ON_ERROR));
        foreach ($report['rows'] as $row) {
            $line = json_encode($row, JSON_THROW_ON_ERROR)."\n";
            hash_update($hash, $line);
            if ($spool !== null && fwrite($spool, $line) !== strlen($line)) {
                abort(503, 'Report spool unavailable.');
            }
            foreach ($report['sum'] as $field) {
                $key = trim(($byDirection ? $row['direction'] : '').' '.$report['columns'][$field]);
                $totals[$key] = bcadd($totals[$key], $row[$field], 2);
            }
            if ($count >= ($page - 1) * $size && count($rows) < $size) {
                $rows[] = $row;
            }
            $count++;
        }
        unset($report['rows'], $report['sum'], $report['summary']);

        return $report + ['data' => $rows, 'totals' => $totals, 'snapshot_hash' => hash_final($hash),
            'meta' => ['total' => $count, 'current_page' => $page, 'per_page' => $size, 'last_page' => max(1, (int) ceil($count / max(1, $size)))]];
    }

    public static function records($spool): iterable
    {
        rewind($spool);
        while (($line = fgets($spool)) !== false) {
            yield json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        }
    }
}
