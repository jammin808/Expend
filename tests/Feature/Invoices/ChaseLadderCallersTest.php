<?php

namespace Tests\Feature\Invoices;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Stage T1 test 17 (Law 4): a reminder is only ever made when you press for one. ChaseLadder::make is called from
 * "Make a reminder" on the invoice (InvoiceController::reminder) and the to-do list's and Telegram's button
 * (TodoActions::chase), and from nowhere else: not a schedule, a job, a tick of late-payment charges or the Bank Rate
 * check. A source scan of app/ and routes/.
 */
class ChaseLadderCallersTest extends TestCase
{
    public function test_make_is_only_called_on_a_press(): void
    {
        $callers = [];
        foreach ([app_path(), base_path('routes')] as $dir) {
            foreach (File::allFiles($dir) as $file) {
                if ($file->getExtension() !== 'php' || $file->getFilename() === 'ChaseLadder.php') {
                    continue;
                }
                $source = $file->getContents();
                if (! str_contains($source, 'ChaseLadder')) {
                    continue;
                }
                // Every ->make( in a file that uses ChaseLadder, by the method it's in (a container's app()->make aside).
                preg_match_all('/(?<!app\(\))->make\(/', $source, $calls, PREG_OFFSET_CAPTURE);
                foreach ($calls[0] as [, $at]) {
                    preg_match_all('/function\s+(\w+)\s*\(/', substr($source, 0, $at), $fns);
                    $callers[] = $file->getFilenameWithoutExtension().'::'.(end($fns[1]) ?: '?');
                }
            }
        }
        sort($callers);

        $this->assertSame(['InvoiceController::reminder', 'TodoActions::chase'], $callers);
    }
}
