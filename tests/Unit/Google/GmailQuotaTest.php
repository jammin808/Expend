<?php

namespace Tests\Unit\Google;

use App\Domain\Google\GmailQuota;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What each Gmail call Expend makes costs in Google's quota units (developers.google.com/workspace/gmail/api/reference/quota,
 * as of 1 May 2026): a whole email costs three times its headers, and the shares of the 6,000 a minute leave room for
 * a check and a PO search in the same minute.
 */
class GmailQuotaTest extends TestCase
{
    private const API = 'https://gmail.googleapis.com/gmail/v1/users/me/';

    /** @return array<string, array{0:string, 1:string, 2:array|string, 3:int}> */
    public static function calls(): array
    {
        return [
            'getProfile' => ['GET', 'profile', [], 1],
            'history.list' => ['GET', 'history', 'startHistoryId=5&historyTypes=messageAdded&historyTypes=messageDeleted', 2],
            'messages.list' => ['GET', 'messages', ['q' => 'newer_than:14d'], 5],
            'messages.get headers (metadata)' => ['GET', 'messages/g1', 'format=metadata&metadataHeaders=From&metadataHeaders=Subject', 20],
            'messages.get minimal' => ['GET', 'messages/g1', ['format' => 'minimal'], 20],
            'messages.get full with a fields mask is still full' => ['GET', 'messages/g1', ['format' => 'full', 'fields' => 'id,payload(parts)'], 60],
            'messages.get default (full)' => ['GET', 'messages/g1', [], 60],
            'messages.get raw' => ['GET', 'messages/g1', ['format' => 'raw'], 60],
            'attachments.get' => ['GET', 'messages/g1/attachments/a1', [], 20],
            'messages.modify' => ['POST', 'messages/g1/modify', [], 5],
            'messages.batchModify' => ['POST', 'messages/batchModify', [], 50],
            'messages.send' => ['POST', 'messages/send', [], 100],
            'threads.get metadata' => ['GET', 'threads/t1', ['format' => 'metadata'], 40],
            'threads.get full' => ['GET', 'threads/t1', [], 120],
            'threads.modify' => ['POST', 'threads/t1/modify', [], 10],
            'drafts.list' => ['GET', 'drafts', [], 5],
            'drafts.create' => ['POST', 'drafts', [], 10],
            'drafts.get raw' => ['GET', 'drafts/r1', ['format' => 'raw'], 60],
            'drafts.get metadata' => ['GET', 'drafts/r1', ['format' => 'metadata'], 20],
            'drafts.update' => ['PUT', 'drafts/r1', [], 15],
            'drafts.delete' => ['DELETE', 'drafts/r1', [], 10],
            'drafts.send' => ['POST', 'drafts/send', [], 100],
            'labels.list' => ['GET', 'labels', [], 1],
            'labels.create' => ['POST', 'labels', [], 5],
            'labels.update' => ['PATCH', 'labels/Label_1', [], 5],
        ];
    }

    #[DataProvider('calls')]
    public function test_each_call_costs_what_google_bills(string $method, string $path, array|string $query, int $units): void
    {
        $this->assertSame($units, GmailQuota::cost($method, self::API.$path, $query));
        // The query may come in the URL itself.
        $url = self::API.$path.($query === [] || $query === '' ? '' : '?'.(is_array($query) ? http_build_query($query) : $query));
        $this->assertSame($units, GmailQuota::cost($method, $url));
    }

    public function test_other_google_services_cost_nothing_here(): void
    {
        $this->assertSame(0, GmailQuota::cost('POST', 'https://oauth2.googleapis.com/token'));
        $this->assertSame(0, GmailQuota::cost('GET', 'https://www.googleapis.com/calendar/v3/calendars/primary/events'));
    }

    public function test_a_check_and_a_po_search_in_one_minute_keep_under_gmails_limit(): void
    {
        $this->assertLessThan(GmailQuota::PER_USER_PER_MINUTE, GmailQuota::CHECK_UNITS + GmailQuota::SEARCH_UNITS);
        $this->assertLessThan(GmailQuota::PER_USER_PER_MINUTE, 2 * GmailQuota::SEARCH_UNITS);
    }
}
