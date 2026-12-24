<?php

namespace Tests\Support;

use App\Domain\Documents\DocumentIntake;
use App\Models\Account;
use App\Models\Document;
use Carbon\CarbonImmutable;
use Dompdf\Dompdf;
use Illuminate\Support\Facades\Storage;

/**
 * Made-up bank statements (Acme Bank, Alex Smith, sort code 01-02-03, account 87654321) and card statements (made-up
 * layouts like American Express, Barclaycard and Capital One print, for Alex Smith) for the PDF import tests.
 */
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

    /**
     * An American Express-like card statement, April 2024: two dates a line (made, went through), credits marked CR, a
     * line made in March that went through on 1 April, a foreign amount before the sterling one, and a page break.
     * Previous balance £512.30, new balance £591.10 (purchases £300.30, payments and credits £221.50).
     */
    protected function amexText(): string
    {
        return implode("\n", [
            '[page 1]',
            'American Express',
            'Business Gold Card statement',
            'Alex Smith',
            '1 High Street, Exampletown',
            'Card number xxxx-xxxxxx-x1005',
            'Statement period 1 April 2024 to 30 April 2024',
            'Previous balance £512.30',
            'Payments and credits -£221.50',
            'New transactions £300.30',
            'New balance £591.10',
            'Minimum payment £25.00',
            'Payment due date 25 May 2024',
            'Credit limit £5,000.00',
            'Transaction date Process date Description Amount',
            '29 Mar 01 Apr AMAZON MARKETPLACE 45.99',
            '02 Apr 03 Apr TESCO STORES 3021 LONDON 12.50',
            '04 Apr 05 Apr TRAINLINE.COM 221.50',
            '05 Apr 05 Apr PAYMENT RECEIVED - THANK YOU 200.00 CR',
            'Page 1 of 2',
            '',
            '[page 2]',
            'American Express',
            'Transaction date Process date Description Amount',
            '20 Apr 21 Apr REFUND TRAINLINE.COM 21.50 CR',
            '28 Apr 29 Apr AMAZON.COM SEATTLE USD 25.00 20.31',
            'Page 2 of 2',
        ]);
    }

    /**
     * A Barclaycard-like card statement, April 2024: one date a line and a credits column the text has lost (nothing
     * marks a credit). Previous balance £300.00, new balance £111.19.
     */
    protected function barclaycardText(): string
    {
        return implode("\n", [
            'Barclaycard',
            'Credit card statement',
            'Alex Smith',
            'Card ending 4242',
            'Statement period 1 April 2024 to 30 April 2024',
            'Previous balance £300.00',
            'New balance £111.19',
            'Credit limit £3,000.00',
            'Minimum payment £5.00',
            'Date Description Debits Credits',
            '03/04/2024 AMAZON.CO.UK 45.99',
            '10/04/2024 PAYMENT RECEIVED THANK YOU 300.00',
            '12/04/2024 REFUND AMAZON.CO.UK 10.00',
            '15/04/2024 SHELL FUEL EXAMPLETOWN 60.00',
            '22/04/2024 LATE PAYMENT FEE 12.00',
            '25/04/2024 COFFEE CO 3.20',
        ]);
    }

    /**
     * A Capital One-like card statement: credits with a minus, dates with the year, and a new balance in credit.
     * Previous balance £150.00, new balance −£12.50 (£12.50 in credit).
     */
    protected function capitalOneText(): string
    {
        return implode("\n", [
            'Capital One',
            'Your credit card statement',
            'Alex Smith',
            'Account number ending in 7788',
            'Statement period 31 March 2024 to 29 April 2024',
            'Previous balance £150.00',
            'New balance -£12.50',
            'Credit limit £1,250.00',
            'Available credit £1,262.50',
            'Minimum payment £0.00',
            'Date Transaction details Amount',
            '02 APR 2024 TESCO STORES 3021 23.40',
            '08 APR 2024 PAYMENT THANK YOU -200.00',
            '14 APR 2024 NETFLIX.COM 10.99',
            '20 APR 2024 REFUND EXAMPLE SHOP -15.00',
            '27 APR 2024 INTEREST 18.11',
        ]);
    }

    protected function card(array $attrs = []): Account
    {
        return Account::query()->create($attrs + ['name' => 'Acme Card', 'kind' => 'credit_card', 'provider' => 'other', 'is_active' => true]);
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
