<?php

namespace App\Domain\Reporting;

use Dompdf\Dompdf;
use Dompdf\Options;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Options as XlsxOptions;
use OpenSpout\Writer\XLSX\Writer;
use setasign\Fpdi\Fpdi;
use setasign\Fpdi\PdfParser\StreamReader;

final class ReportExport
{
    public const MIME = ['pdf' => 'application/pdf', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'csv' => 'text/csv; charset=UTF-8', 'html' => 'text/html; charset=UTF-8'];

    public static function directory(): string
    {
        $dir = storage_path('app/private/report-exports');
        if (! is_dir($dir) && ! mkdir($dir, 0700, true) && ! is_dir($dir)) {
            abort(503);
        }

        return $dir;
    }

    public static function path(string $id, string $format): string
    {
        return self::directory().'/'.$id.'.'.$format;
    }

    private static function rows(array $s, $spool): iterable
    {
        yield [$s['title'], $s['company']];
        yield ['From', $s['filters']['from'] ?? 'As of', 'To', $s['filters']['to'], 'Currency', $s['currency']];
        yield ['Timezone', $s['timezone'], 'Generated', $s['generated'], 'Rows', (string) $s['meta']['total']];
        foreach ($s['filters'] as $field => $value) {
            if (! in_array($field, ['from', 'to'], true)) {
                yield [ucfirst(str_replace('_', ' ', $field)), (string) $value];
            }
        }
        yield ['Definition', $s['note']];
        foreach ($s['totals'] as $label => $value) {
            yield [$label, $value];
        }
        yield array_values($s['columns']);
        foreach (ReportSnapshot::records($spool) as $row) {
            yield array_map(fn ($key) => (string) ($row[$key] ?? ''), array_keys($s['columns']));
        }
    }

    public static function write(array $s, $spool, string $path, string $format): void
    {
        if ($format === 'xlsx') {
            $writer = new Writer(new XlsxOptions(DEFAULT_COLUMN_WIDTH: 22, SHOULD_USE_INLINE_STRINGS: true));
            $writer->openToFile($path);
            try {
                foreach (self::rows($s, $spool) as $row) {
                    // String cells preserve decimal precision and never interpret formula or hyperlink text.
                    $writer->addRow(new Row(array_map(fn ($value) => new StringCell((string) $value), $row)));
                }
            } finally {
                $writer->close();
            }
        } elseif ($format === 'pdf') {
            self::pdf($s, $spool, $path);
        } else {
            $file = fopen($path, 'wb');
            if ($file === false) {
                abort(503);
            }
            try {
                foreach (self::rows($s, $spool) as $row) {
                    // Quote leading controls, ASCII and common Unicode formula prefixes.
                    $safe = array_map(fn ($v) => preg_match('/^(?:[\t\r\n]|[\s\x{FEFF}]*[=+@\-＝＋＠－])/u', (string) $v) ? "'".$v : (string) $v, $row);
                    if (fputcsv($file, $safe, escape: '') === false) {
                        abort(503);
                    }
                }
            } finally {
                fclose($file);
            }
        }
        chmod($path, 0600);
    }

    private static function pdf(array $s, $spool, string $path): void
    {
        // Dompdf maintains a full HTML DOM and table cell map. Render limited
        // row groups and import their pages, so large tables don't exhaust FPM.
        $pdf = new class extends Fpdi
        {
            public function Footer(): void
            {
                $this->SetY(-8);
                $this->SetFont('Helvetica', '', 8);
                $this->Cell(0, 4, 'Page '.$this->PageNo().' of {nb}', 0, 0, 'C');
            }
        };
        $pdf->AliasNbPages();
        $pdf->SetAutoPageBreak(false);
        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setDefaultFont('DejaVu Sans');
        $options->setDefaultMediaType('print');
        $chunk = [];
        $done = 0;
        $render = static function (array $rows) use ($s, $options, $pdf, &$done): void {
            $engine = new Dompdf($options);
            $engine->setPaper('A4', 'landscape');
            $range = $rows === [] ? 'No matching rows' : 'Rows '.($done + 1).'–'.($done + count($rows)).' of '.$s['meta']['total'];
            $engine->loadHtml(view('reports.generic', ['s' => $s, 'rows' => $rows, 'range' => $range])->render(), 'UTF-8');
            $engine->render();
            $source = StreamReader::createByString($engine->output());
            unset($engine);
            gc_collect_cycles();
            $pages = $pdf->setSourceFile($source);
            for ($i = 1; $i <= $pages; $i++) {
                $template = $pdf->importPage($i);
                $pdf->AddPage('L', 'A4');
                $pdf->useTemplate($template, 0, 0, 297, 210);
            }
            $done += count($rows);
        };
        foreach (ReportSnapshot::records($spool) as $row) {
            $chunk[] = $row;
            if (count($chunk) === 50) {
                $render($chunk);
                $chunk = [];
            }
        }
        if ($chunk !== [] || $done === 0) {
            $render($chunk);
        }
        $pdf->Output('F', $path);
    }
}
