<?php

namespace Tests\Support;

use App\Domain\Documents\DocumentIntake;
use App\Models\Account;
use App\Models\Document;
use Carbon\CarbonImmutable;
use Dompdf\Dompdf;
use Illuminate\Support\Facades\Storage;

/** Made-up bank statements (Acme Bank, Alex Smith, sort code 01-02-03, account 87654321) for the PDF import tests. */
trait MakesStatements
{
    /** April 2024: a balance on every line but one, a description over two lines, and a page break. */
    protected function aprilText(): string
    {
        return implode("\n", [
            '[page 1]',
            'Acme Bank',
            'Business Current Account statement',
            'Alex Smith',
            '1 High Street, Exampletown',
            'Sort code 01-02-03 Account number 87654321',
            'Statement period 1 April 2024 to 30 April 2024',
            'Opening balance £1,000.00',
            'Closing balance £1,265.80',
            'Date Description Paid out Paid in Balance',
            '02 Apr 2024 TESCO STORES 3021 12.50 987.50',
            '03 Apr 2024 FASTER PAYMENT FROM',
            'ACME EVENTS LTD INV 1042 500.00 1,487.50',
            '04 Apr 2024 COFFEE CO 3.20 1,484.30',
            '05 Apr 2024 TRAINLINE.COM 221.50 1,262.80',
            'Page 1 of 2',
            '',
            '[page 2]',
            'Acme Bank',
            'Date Description Paid out Paid in Balance',
            'Balance brought forward 1,262.80',
            '06 Apr 2024 REFUND HOSTING EXAMPLE 3.00 1,265.80',
            'Balance carried forward 1,265.80',
            'Page 2 of 2',
        ]);
    }

    /** A statement for another month of the same account, $lines as [day, words, out/in pence (signed), balance]. */
    protected function monthText(int $year, int $month, int $opening, array $lines): string
    {
        $first = sprintf('%04d-%02d-01', $year, $month);
        $start = CarbonImmutable::parse($first);
        $out = ['[page 1]', 'Acme Bank', 'Business Current Account statement', 'Alex Smith', 'Sort code 01-02-03 Account number 87654321',
            'Statement period '.$start->format('j F Y').' to '.$start->endOfMonth()->format('j F Y'),
            'Opening balance £'.number_format($opening / 100, 2)];
        $running = $opening;
        $body = [];
        foreach ($lines as [$day, $words, $amount]) {
            $running += $amount;
            $body[] = sprintf('%02d %s %s %s %s', $day, $start->format('M Y'), $words, number_format(abs($amount) / 100, 2), number_format($running / 100, 2));
        }
        $out[] = 'Closing balance £'.number_format($running / 100, 2);
        $out[] = 'Date Description Paid out Paid in Balance';

        return implode("\n", array_merge($out, $body));
    }

    /** A document as the 12 on live are: a PDF filed as "other", already read, its text extracted. */
    protected function statementDoc(string $text, string $name = 'monthly-statement-2024-04.pdf', string $kind = 'other', string $source = 'telegram'): Document
    {
        $path = 'documents/'.sha1($name.$text).'.pdf';
        Storage::disk('local')->put($path, '%PDF-1.4 made-up statement '.$name);

        return Document::query()->create([
            'source' => $source, 'original_name' => $name, 'mime' => 'application/pdf', 'size' => 1000, 'sha256' => hash('sha256', $name.$text),
            'stored_path' => $path, 'received_at' => now(), 'kind' => $kind, 'status' => 'extracted', 'text' => $text, 'text_status' => 'extracted',
        ]);
    }

    protected function bank(array $attrs = []): Account
    {
        return Account::query()->create($attrs + ['name' => 'Acme Business', 'kind' => 'bank', 'provider' => 'other', 'is_active' => true]);
    }

    /** A real PDF of the text, one line to a paragraph, for the end-to-end read through TextExtractor. */
    protected function pdfOf(string $text): string
    {
        $pages = preg_split('/\[page \d+\]/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [$text];
        $html = '<html><body style="font-family: DejaVu Sans; font-size: 10pt">';
        foreach (array_values($pages) as $i => $page) {
            $html .= ($i > 0 ? '<div style="page-break-before: always"></div>' : '');
            foreach (explode("\n", trim($page)) as $line) {
                $html .= '<div>'.htmlspecialchars($line).'</div>';
            }
        }
        $pdf = new Dompdf;
        $pdf->loadHtml($html.'</body></html>');
        $pdf->render();

        return (string) $pdf->output();
    }

    protected function intake(): DocumentIntake
    {
        return app(DocumentIntake::class);
    }
}
