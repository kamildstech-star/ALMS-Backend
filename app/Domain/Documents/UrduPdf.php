<?php

namespace App\Domain\Documents;

use Symfony\Component\Process\Process;

final class UrduPdf
{
    /** Render only trusted escaped Blade output. No template HTML or URLs are accepted from visitors. */
    public static function render(string $html): string
    {
        abort_if(strlen($html) > 8 * 1024 * 1024, 422, 'The document exceeds the PDF size limit.');
        $process = new Process([
            (string) config('alms.urdu_pdf_python'),
            base_path('scripts/urdu_pdf.py'),
        ], base_path(), ['XDG_CACHE_HOME' => sys_get_temp_dir().'/alms-font-cache'], $html, 35);
        try {
            $process->run();
        } catch (\Throwable) {
            abort(503, 'The Urdu PDF renderer is unavailable.');
        }
        $output = $process->getOutput();
        abort_unless($process->isSuccessful() && str_starts_with($output, '%PDF-') && strlen($output) <= 20 * 1024 * 1024, 503, 'The Urdu PDF renderer is unavailable.');

        return $output;
    }
}
