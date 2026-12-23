<?php

namespace App\Domain\Reporting;

use Dompdf\Dompdf;
use Dompdf\Options;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\StringValueBinder;
use Symfony\Component\HttpFoundation\Response;

final class StatementExport
{
    public const LABELS = ['ar' => 'Receivable', 'ap' => 'Payable', 'customer_advance' => 'Customer advance', 'supplier_advance' => 'Supplier advance', 'cash' => 'Cash / bank'];

    public static function download(array $snapshot, string $name, string $format): Response
    {
        $headers = ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];
        $buckets = $snapshot['bucket'] ? [$snapshot['bucket']] : array_keys($snapshot['balances']);
        if ($format === 'csv') {
            $stream = $snapshot['stream'];

            return response()->streamDownload(static function () use ($stream): void {
                fpassthru($stream);
                fclose($stream);
            }, $name.'.csv', $headers + ['Content-Type' => 'text/csv; charset=UTF-8']);
        }
        if ($format === 'pdf') {
            $options = new Options;
            $options->setIsRemoteEnabled(false);
            $options->setIsPhpEnabled(false);
            $options->setIsJavascriptEnabled(false);
            $options->setDefaultFont('DejaVu Sans');
            $engine = new Dompdf($options);
            $engine->setPaper('A4', 'landscape');
            $engine->loadHtml(view('reports.statement', ['s' => $snapshot, 'buckets' => $buckets, 'labels' => self::LABELS])->render(), 'UTF-8');
            $engine->render();
            $engine->getCanvas()->page_text(36, 572, 'Page {PAGE_NUM} of {PAGE_COUNT}', $engine->getFontMetrics()->getFont('DejaVu Sans'), 8);
            $body = $engine->output();
            $type = 'application/pdf';
        } else {
            $rows = iterator_to_array(self::rows($snapshot, $snapshot['data']), false);
            // Keep DECIMAL strings exact beyond Excel's 15-digit numeric precision;
            // string binding also prevents formulas or external links from executing.
            $export = new class($rows) extends StringValueBinder implements FromArray, WithColumnWidths, WithCustomValueBinder
            {
                public function __construct(private readonly array $rows) {}

                public function array(): array
                {
                    return $this->rows;
                }

                public function columnWidths(): array
                {
                    return ['A' => 20, 'B' => 25, 'C' => 25, 'D' => 55, 'E' => 25, 'F' => 24, 'G' => 24, 'H' => 24];
                }
            };
            $body = Excel::raw($export, \Maatwebsite\Excel\Excel::XLSX);
            $type = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

        }

        return response($body, 200, $headers + ['Content-Type' => $type, 'Content-Disposition' => 'attachment; filename="'.$name.'.'.$format.'"']);
    }

    private static function rows(array $snapshot, iterable $data): iterable
    {
        yield ['Ledger statement', $snapshot['name']];
        yield ['Company', $snapshot['company']];
        yield ['From', $snapshot['from'] ?? 'All history', 'To', $snapshot['as_of'], 'Currency', $snapshot['currency']];
        yield ['Timezone', $snapshot['timezone'], 'Generated', $snapshot['generated']];
        yield ['Balance type', 'Opening', 'Debit', 'Credit', 'Closing'];
        foreach ($snapshot['bucket'] ? [$snapshot['bucket']] : array_keys($snapshot['balances']) as $bucket) {
            yield [self::LABELS[$bucket], $snapshot['opening'][$bucket], $snapshot['debits'][$bucket], $snapshot['credits'][$bucket], $snapshot['balances'][$bucket]];
        }
        yield ['Business date', 'Journal', 'Reference', 'Description', 'Balance type', 'Debit '.$snapshot['currency'], 'Credit '.$snapshot['currency'], 'Running '.$snapshot['currency']];
        foreach ($data as $row) {
            if (($snapshot['from'] !== null && $row['date'] < $snapshot['from']) || ($snapshot['bucket'] !== null && $row['bucket'] !== $snapshot['bucket'])) {
                continue;
            }
            yield [$row['date'], $row['number'], $row['reference'] ?? '', $row['description'], self::LABELS[$row['bucket']], $row['debit'], $row['credit'], $row['running']];
        }
    }

    public static function csv(array $snapshot, iterable $data)
    {
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            abort(503);
        }
        try {
            foreach (self::rows($snapshot, $data) as $row) {
                fputcsv($stream, array_map(static fn ($v) => preg_match('/^(?:[\t\r\n]|[\s\x{FEFF}]*[=+@\-＝＋＠－])/u', $v) ? "'".$v : $v, $row), escape: '');
            }
            rewind($stream);

            return $stream;
        } catch (\Throwable $error) {
            fclose($stream);
            throw $error;
        }
    }
}
