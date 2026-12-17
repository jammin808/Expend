<?php

namespace App\Domain\Mail;

use Closure;

/**
 * One message in the forwarding mailbox, as MailboxFetcher takes it in: its raw email (read when it's taken in), who
 * it's from, its subject and Message-ID, and how to mark it as read.
 */
final class MailboxMessage
{
    /**
     * @param  Closure():string  $raw
     * @param  Closure():void  $seen
     */
    public function __construct(
        private Closure $raw,
        public string $from,
        public string $subject,
        public ?string $messageId,
        private Closure $seen,
    ) {}

    public function raw(): string
    {
        return ($this->raw)();
    }

    public function markSeen(): void
    {
        ($this->seen)();
    }
}
