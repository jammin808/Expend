<?php

namespace App\Domain\Mail;

use App\Domain\Documents\DocumentIntake;
use App\Domain\Intel\Cycle\MorningReport;
use App\Domain\Invoices\MailEvents;
use App\Models\Setting;
use Carbon\CarbonImmutable;
use RuntimeException;
use Throwable;
use Webklex\PHPIMAP\ClientManager;

/**
 * Reads the forwarding mailbox (for example ledger@rohleder.tech) over IMAP. Mail from your own addresses
 * that passes the receiving server's sender checks is taken in; anything else is held for your approval.
 *
 * It's a work-only mailbox, so what's taken in is read with AI on its own (within the monthly cap and the hourly
 * allowance, Gmail\AutoReads) and listed in the read log (reason forwarded, or held). Each message is taken in on its
 * own: one that can't be kept is reported, left unread for the next fetch and counted (mailbox_failures); after its
 * third failure it's marked as read, so one bad message is never tried for ever or stops the others, and the read log
 * says it was given up on.
 */
final class MailboxFetcher
{
    /** Tries before a message that can't be kept is marked as read and given up on. */
    public const TRIES = 3;

    /** Failures are forgotten after this many days. */
    public const FAILURES_DAYS = 30;

    public function __construct(private DocumentIntake $intake) {}

    public static function configured(): bool
    {
        return (bool) (Setting::get('imap_host') && Setting::get('imap_username') && Setting::get('imap_password'));
    }

    /** @return array{taken:int, held:int} */
    public function fetch(int $limit = 25): array
    {
        if (! self::configured()) {
            throw new RuntimeException('Add the forwarding mailbox details in Settings › Integrations first.');
        }

        $client = (new ClientManager)->make([
            'host' => Setting::get('imap_host'),
            'port' => (int) (Setting::get('imap_port') ?? 993),
            'encryption' => 'ssl',
            'validate_cert' => true,
            'username' => Setting::get('imap_username'),
            'password' => Setting::get('imap_password'),
            'protocol' => 'imap',
        ]);
        $client->connect();

        $list = [];
        foreach ($client->getFolder('INBOX')->query()->whereUnseen()->limit($limit)->get() as $message) {
            try {
                $list[] = new MailboxMessage(
                    fn () => rtrim($message->getHeader()->raw)."\r\n\r\n".$message->getRawBody(),
                    strtolower((string) ($message->getFrom()[0]->mail ?? '')),
                    (string) $message->getSubject(),
                    ($id = trim((string) ($message->getMessageId()?->first() ?? ''), '<> ')) !== '' ? $id : null,
                    fn () => $message->setFlag('Seen'),
                );
            } catch (Throwable $e) {
                report($e); // its headers can't be read: the others are still taken in
            }
        }
        $result = $this->takeIn($list);
        $client->disconnect();

        return ['taken' => $result['taken'], 'held' => $result['held']];
    }

    /**
     * Take in each message on its own: kept (and marked as read), or reported and left for the next fetch, up to its
     * third failure, when it's marked as read and given up on (listed in the read log).
     *
     * @param  iterable<MailboxMessage>  $messages
     * @return array{taken:int, held:int, failed:int}
     */
    public function takeIn(iterable $messages): array
    {
        $taken = $held = $failed = 0;
        $failures = self::failures();
        foreach ($messages as $message) {
            $key = $message->messageId ?? null;
            try {
                $raw = $message->raw();
                $key ??= 'sha1:'.sha1($raw);
                $headers = strstr($raw, "\r\n\r\n", true) ?: (strstr($raw, "\n\n", true) ?: $raw);
                $reason = self::holdReason($message->from, $headers);

                $document = $this->intake->store($raw, trim($message->subject) ?: 'email', 'message/rfc822', 'email', [
                    'from' => $message->from, 'subject' => $message->subject, 'held' => $reason !== null, 'held_reason' => $reason,
                    'external_id' => $message->messageId, 'reason' => $reason !== null ? 'held' : 'forwarded', 'auto_read' => true,
                ]);
                // A client's reply to an unpaid invoice, or a remittance, you forwarded (Invoices\MailEvents): a to-do item.
                // Held mail never is. It never stops the email being taken in.
                if ($reason === null) {
                    try {
                        MailEvents::consider($document, null, 'forwarded', $raw);
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
                $message->markSeen();
                unset($failures[$key]);
                $reason ? $held++ : $taken++;
            } catch (Throwable $e) {
                report($e);
                $failed++;
                $key ??= 'sha1:'.sha1($message->subject.'|'.$message->from);
                $tries = (int) ($failures[$key]['tries'] ?? 0) + 1;
                $failures[$key] = [
                    'tries' => $tries, 'at' => now()->toIso8601String(), 'subject' => mb_substr(MorningReport::clean($message->subject), 0, 200),
                    'error' => mb_substr($e->getMessage(), 0, 300), 'given_up' => $tries >= self::TRIES,
                ];
                if ($tries >= self::TRIES) {
                    try {
                        $message->markSeen(); // never tried for ever: listed in the read log as given up on
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            }
        }
        Setting::put('mailbox_failures', $failures);

        return ['taken' => $taken, 'held' => $held, 'failed' => $failed];
    }

    /**
     * The messages that couldn't be kept, by Message-ID, in the last 30 days.
     *
     * @return array<string, array{tries:int, at:string, subject:string, error:string, given_up:bool}>
     */
    public static function failures(): array
    {
        $since = now()->subDays(self::FAILURES_DAYS);
        $out = [];
        foreach ((array) Setting::get('mailbox_failures') as $key => $row) {
            if (is_array($row) && isset($row['at']) && CarbonImmutable::parse((string) $row['at'])->greaterThanOrEqualTo($since)) {
                $out[(string) $key] = $row;
            }
        }

        return $out;
    }

    /** @return list<array{subject:string, at:string}> the forwarded emails given up on (for the read log), newest first */
    public static function givenUp(): array
    {
        $out = [];
        foreach (self::failures() as $row) {
            if ((int) ($row['tries'] ?? 0) >= self::TRIES) {
                $out[] = ['subject' => (string) ($row['subject'] ?? ''), 'at' => (string) $row['at']];
            }
        }
        usort($out, fn ($a, $b) => strcmp($b['at'], $a['at']));

        return $out;
    }

    /** Why a message should wait for approval, or null to take it in. */
    public static function holdReason(string $from, string $rawHeaders): ?string
    {
        // Long headers are folded over several lines; join them so a pass on a later line still counts.
        $headers = preg_replace('/\r?\n[ \t]+/', ' ', $rawHeaders);
        // The topmost Authentication-Results is the one the receiving server added.
        $auth = preg_match('/^Authentication-Results:(.*)$/mi', $headers, $m) ? $m[1] : null;
        $allowed = array_map(self::normalise(...), (array) Setting::get('allowed_senders'));

        if (in_array(self::normalise($from), $allowed, true)) {
            if ($auth !== null && ! self::passesFor($auth, substr(strrchr(strtolower($from), '@') ?: '', 1))) {
                return 'The receiving server couldn’t confirm the sender (no DMARC pass, and no SPF or DKIM pass for the sender’s own domain).';
            }

            return null;
        }

        $forwardedBy = self::autoForwardedBy($headers, $auth);
        if ($forwardedBy !== null && in_array($forwardedBy, $allowed, true)) {
            return null;
        }

        return "From {$from}, which isn’t one of your sending addresses.";
    }

    /** A check that belongs to the sender's own domain: DMARC passed, or SPF or DKIM passed for that domain. */
    private static function passesFor(string $auth, string $domain): bool
    {
        if (preg_match('/\bdmarc=pass\b/i', $auth)) {
            return true;
        }
        $d = '(?:[a-z0-9-]+\.)*'.preg_quote($domain, '/').'(?![a-z0-9.-])';

        return $domain !== '' && (preg_match('/\bdkim=pass\b[^;]*\bheader\.[di]=@?'.$d.'/i', $auth)
            || preg_match('/\bspf=pass\b[^;]*\bsmtp\.mailfrom=(?:[^\s;@]*@)?'.$d.'/i', $auth));
    }

    /**
     * Gmail's automatic forwarding (a filter with "Forward it to") keeps the original sender, such as the
     * client who sent the PO, but sends from you@gmail.com+caf_=…: the envelope sender becomes
     * you+caf_=ledger=example.com@gmail.com. That counts as yours only if the receiving server's SPF check
     * passed for that domain, which a stranger can't fake.
     *
     * The receiving server's verdict is the topmost Authentication-Results. Only a server that adds none is read
     * from its Received-SPF instead, and then only the topmost one: headers further down are the sender's own
     * (anyone can write "Received-SPF: pass" into a message), so they never count.
     */
    private static function autoForwardedBy(string $headers, ?string $auth): ?string
    {
        if (! preg_match('/^Return-Path:\s*<?([a-z0-9._-]+)\+caf_=[^\s<>@]*@([a-z0-9-]+(?:\.[a-z0-9-]+)+)>?/mi', $headers, $m)) {
            return null;
        }
        $domain = preg_quote(strtolower($m[2]), '/');
        $spfPassed = $auth !== null
            ? preg_match('/\bspf=pass\b[^;]*\bsmtp\.mailfrom=(?:[^\s;@]*@)?'.$domain.'(?![a-z0-9.-])/i', $auth)
            : preg_match('/^Received-SPF:(.*)$/mi', $headers, $spf) && preg_match('/^\s*pass\b.*@'.$domain.'(?![a-z0-9.-])/i', $spf[1]);

        return $spfPassed ? self::normalise($m[1].'@'.$m[2]) : null;
    }

    /** Lower case; Gmail ignores dots and anything after + in the local part. */
    private static function normalise(string $address): string
    {
        [$local, $domain] = array_pad(explode('@', strtolower(trim($address)), 2), 2, '');
        if (in_array($domain, ['gmail.com', 'googlemail.com'], true)) {
            return str_replace('.', '', explode('+', $local)[0]).'@gmail.com';
        }

        return $local.'@'.$domain;
    }
}
