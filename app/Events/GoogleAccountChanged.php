<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * The Google sign-in finished with a different account from the one before (Google\GoogleAuth::complete). What Expend
 * kept about the old account's mail (its place in the change log, label ids, labels it put on) means nothing in the
 * new one, so each part resets its own (Listeners\ResetGmailCursors; Stage C's calendar listener).
 */
final class GoogleAccountChanged
{
    use Dispatchable;

    public function __construct(public readonly string $old, public readonly string $new) {}
}
