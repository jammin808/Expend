<?php

namespace App\Domain\Telegram;

/**
 * Addresses written out in a message ("…open it in the Inbox. https://…/inbox"), taken out of its words for Telegram,
 * where a bare link is long and ugly on a phone and can be cut mid-sentence: each becomes a button with words ("Open
 * the Inbox"). The server's messages keep their addresses (it's how the web's toaster and Telegram both know where to
 * point); this is the Telegram half of resources/js/lib/todo.ts withoutLinks() and openWords(), which the web uses.
 *
 * Only links to this site, or to your Gmail, are taken out (as Telegram::buttons() only makes buttons for those): a link
 * to anywhere else (GOV.UK in an assistant's answer) stays in the words as it is.
 */
final class Links
{
    /**
     * Where a link goes, in a few words, by its path in this app (with its ?query and #part): the first that matches.
     * The same patterns, words and order as OPEN_WORDS in resources/js/lib/todo.ts (Tests\Feature\Telegram\LinksTest
     * checks they agree): each pattern is written as the JavaScript one is between its slashes.
     */
    public const WORDS = [
        '^\/invoices\/\d+#payments' => 'Link a payment',
        '^\/invoices\/\d+' => 'Open the invoice',
        '^\/invoices' => 'Open Invoices',
        '^\/jobs\/finder' => 'Open Possible jobs',
        '^\/jobs\/calendar' => 'Open the calendar',
        '^\/jobs\/\d+#cancel' => 'Give the fee',
        '^\/jobs\/\d+#days' => 'Add days',
        '^\/jobs\/\d+' => 'Open the job',
        '^\/opportunities\/\d+' => 'Open the enquiry or offer',
        '^\/opportunities' => 'Open Enquiries & offers',
        '^\/documents\/\d+' => 'Open the document',
        '^\/documents' => 'Open Documents',
        '^\/clients\/\d+' => 'Open the client',
        '^\/(?:go\?to=\/)?quick\/entries\/\d+' => 'Open the expense',
        '^\/inbox' => 'Open the Inbox',
        '^\/transactions' => 'Open Transactions',
        '^\/mileage' => 'Open Mileage',
        '^\/travel' => 'Open Stays & travel',
        '^\/todo\/history' => 'Open the findings history',
        '^\/todo' => 'Open the to-do list',
        '^\/intel\/runs' => 'Open the run log',
        '^\/intel' => 'Open the overnight report',
        '^\/years\/' => 'Open the tax year',
        '^\/accounts' => 'Open Accounts',
        '^\/imports\/statements\/\d+' => 'Open the statement',
        '^\/imports' => 'Open Import',
        '^\/connections' => 'Open Connections',
        '^\/assistant' => 'Open the Assistant',
        '^\/settings\/integrations#gmail' => 'Open Gmail settings',
        '^\/settings\/integrations#sending' => 'Open email settings',
        '^\/settings\/integrations' => 'Open Integrations',
        '^\/settings\/rules' => 'Open Rules',
        '^\/settings\/ledger' => 'Open Ledger settings',
    ];

    /** The words for a link to a page of this site that no pattern knows (the web's own says "Open it"). */
    public const ANY = 'Open in Expend';

    /** The words for a link to your Gmail. */
    public const GMAIL = 'Open in Gmail';

    /**
     * An address: up to a space, a closing bracket, an angle bracket, a quote or a backslash, as the assistant's own
     * check reads one (Assistant::URL_PATTERN), and a curly quote. A full stop or the like at its end is the sentence's
     * (trimmed()).
     */
    private const ADDRESS = 'https?:\/\/[^\s)\]>"\'<\\\\“”‘’«»]+';

    /** A link with what goes before it (": " or a space, or the line break above it) and a bracket, quote or bold mark round it. */
    private const LINK = '/(?<lead>:\s*|\s+)?(?<open>\*\*|[*(\["\'“‘<«])?(?<url>'.self::ADDRESS.')/u';

    /** What closes each bracket, quote or mark that can go round a link. */
    private const CLOSE = ['(' => ')', '[' => ']', '"' => '"', "'" => "'", '“' => '”', '‘' => '’', '<' => '>', '«' => '»', '**' => '**', '*' => '*'];

    /** The longest name of a list item on its button ("Open Arena load-in"), in characters. */
    private const NAME = 28;

    /**
     * The words without their links to this site (or Gmail), and those links with words for their buttons, in the order
     * they came, each address once. As the web's withoutLinks() (resources/js/lib/todo.ts, which LinksTest runs on the
     * same messages): a ": " or space before a link goes with it, and so does a bracket, quote or bold mark round it
     * ("(https://…)", "“https://…”"); a full stop, comma, ! or ? after it stays; a comma or "and" that brought it in
     * goes when the sentence ends with it ("…you mean, https://…?" reads "…you mean?"), and "…is https://…." reads "…is
     * below."; links listed with commas or "and" go with what's between them; "…open it here: https://…" reads "…open
     * it below" (the button is under the words); and a sentence the link ended gets a full stop. Unlike it, the lines are kept (a message's paragraphs stay as they are),
     * a link on a line of its own takes its line with it, and words with no link in them come back exactly as they
     * were. Two different addresses that would get the same words are named by their list items when each is one
     * ("• Arena load-in, Mon: https://…/jobs/5" is "Open Arena load-in"), else numbered in the order they came ("Open
     * the job (1)", "Open the job (2)").
     *
     * @return array{text: string, links: list<array{url: string, text: string}>}
     */
    public static function split(string $text): array
    {
        if (! preg_match_all(self::LINK, $text, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL)) {
            return ['text' => $text, 'links' => []];
        }
        $out = '';
        $pos = 0; // how far the words are copied
        $listAt = null; // where the last link's comma (or nothing) is in $out, while a list of links may go on
        $urls = []; // address => ['name' => its list item's name, or null; 'line' => its line in $out, or null]
        $perLine = [];
        foreach ($found as $m) {
            [$all, $at] = $m[0];
            [$url, $trail] = self::trimmed($m['url'][0]);
            if ($at < $pos || ! self::ours($url)) {
                continue;
            }
            $lead = $m['lead'][0] ?? '';
            $open = $m['open'][0] ?? '';
            $end = $at + strlen($all);
            $paired = $open === '';
            if (! $paired) {
                $close = self::CLOSE[$open];
                if (str_starts_with($trail, $close)) {
                    $trail = substr($trail, strlen($close));
                    $paired = true;
                } elseif (substr($text, $end, strlen($close)) === $close) {
                    $end += strlen($close);
                    $paired = true;
                }
            }
            $between = substr($text, $pos, $at - $pos);
            $pos = $end;
            $ownLine = str_contains($lead, "\n");
            // A list of links ("…this week: https://…, https://… and https://…."): the commas and "and" go with them.
            if ($listAt !== null && ! $ownLine && preg_match('/^[ \t]*(?:(?:and|or|&)[ \t]*)?$/iu', $between) === 1) {
                $out = substr($out, 0, $listAt);
                $between = '';
            }
            $out .= $between;
            $listAt = null;
            $urls[$url] ??= ['name' => null, 'line' => null];
            if (! $paired) {
                // A bracket or quote that nothing closes stays, with the words after it.
                $out .= $lead.$open.$trail;
                $pos += strspn($text, " \t", $pos);

                continue;
            }
            $endsLine = preg_match('/^[ \t]*(?:\n|$)/', substr($text, $pos)) === 1;
            $tail = str_replace('*', '', $trail);
            if (! $ownLine) {
                // The button is under the words: "…open it here" reads "…open it below".
                $out = (string) preg_replace('/(\s)here$/u', '$1below', $out);
                // When the sentence ends with the link (its full stop may come after a closing quote or bracket): a
                // comma, colon or "and" that brought it in goes, and "…is" says where it is ("The job is below.").
                if ($tail !== '' ? preg_match('/^[.!?…]/u', $tail) === 1 : $endsLine || preg_match('/^[.!?…]/u', substr($text, $pos)) === 1) {
                    $out = (string) preg_replace('/(?:[ \t]*[,;:]|[ \t]+(?:and|or|&))[ \t]*$/iu', '', $out);
                    $out = (string) preg_replace('/(\s)(is|are)$/u', '$1$2 below', $out);
                }
            }
            $nl = strrpos($out, "\n");
            $before = rtrim($nl === false ? $out : substr($out, $nl + 1));
            if (! $ownLine) {
                $line = substr_count($out, "\n");
                $perLine[$line] = ($perLine[$line] ?? 0) + 1;
                if ($urls[$url]['line'] === null) {
                    $urls[$url] = ['name' => self::name($before), 'line' => $line];
                }
            }
            // A sentence the link ended ("…press Issue: https://…") gets a full stop: only when the link stood on the
            // same line as the words before it, and nothing but spaces follow it on that line.
            $stop = $tail === '' && $endsLine && ! $ownLine && $before !== '' && preg_match('/[.!?…)]$/u', $before) !== 1 ? '.' : '';
            $out .= $tail.$stop;
            $listAt = $stop === '' && in_array($tail, ['', ',', ';'], true) ? strlen($out) - strlen($tail) : null;
        }
        if ($urls === []) {
            return ['text' => $text, 'links' => []];
        }
        $out .= substr($text, $pos);
        $out = (string) preg_replace('/[ \t]{2,}/', ' ', $out);
        $out = trim(implode("\n", array_map('rtrim', explode("\n", $out))));

        $links = [];
        foreach ($urls as $url => $at) {
            // Named only when it's the one link on its line (a list item), not one of several in a sentence.
            $name = $at['line'] !== null && $perLine[$at['line']] === 1 ? $at['name'] : null;
            $links[] = ['url' => (string) $url, 'text' => self::words((string) $url), 'name' => $name];
        }
        $same = [];
        foreach ($links as $i => $l) {
            $same[$l['text']][] = $i;
        }
        foreach ($same as $words => $is) {
            if (count($is) < 2) {
                continue;
            }
            $names = array_map(fn (int $i) => $links[$i]['name'], $is);
            $named = ! in_array(null, $names, true) && count(array_unique($names)) === count($names);
            foreach ($is as $n => $i) {
                $links[$i]['text'] = $named ? (str_starts_with((string) $words, 'Open ') ? 'Open '.$names[$n] : $words.': '.$names[$n]) : $words.' ('.($n + 1).')';
            }
        }

        return ['text' => $out, 'links' => array_map(fn (array $l) => ['url' => $l['url'], 'text' => $l['text']], $links)];
    }

    /**
     * The address split() finds at the start of $text (a quote, bracket or the sentence's full stop after it left out),
     * or null when $text doesn't start with one: "https://…/jobs/99”." is "https://…/jobs/99".
     */
    public static function address(string $text): ?string
    {
        return preg_match('/^'.self::ADDRESS.'/u', $text, $m) === 1 ? self::trimmed($m[0])[0] : null;
    }

    /**
     * $text with each of these addresses to this site written as its path ("/jobs/99"), wherever it is (in brackets or
     * quotes too), so split() never makes it a button. Each address as address() reads it.
     *
     * @param  list<string>  $urls
     */
    public static function asPaths(string $text, array $urls): string
    {
        if ($urls === []) {
            return $text;
        }

        return preg_replace_callback('/'.self::ADDRESS.'/u', function (array $m) use ($urls): string {
            [$url, $trail] = self::trimmed($m[0]);

            return in_array($url, $urls, true) && ($path = self::path($url)) !== null ? $path.$trail : $m[0];
        }, $text) ?? $text;
    }

    /** An address as found, and the marks at its end that are the sentence's (". , ; : ! ? * …"), as [address, marks]. */
    private static function trimmed(string $found): array
    {
        $url = (string) preg_replace('/[.,;:!?*…]+$/u', '', $found);

        return [$url, substr($found, strlen($url))];
    }

    /**
     * A list item's name, from the words before its link ("• Arena load-in, Mon" is "Arena load-in"), cut to NAME
     * characters; null when the line isn't a list item (it starts with •, -, * or a number).
     */
    private static function name(string $line): ?string
    {
        if (preg_match('/^\s*(?:[•·▪◦‣*–-]|\d{1,2}[.)])\s+(.+)$/u', $line, $m) !== 1) {
            return null;
        }
        $name = trim(str_replace(['**', '__'], '', $m[1]));
        $name = trim((string) (preg_split('/,\s|;\s|:\s|\s[–—-]\s|\s\(|[,;:]$/u', $name, 2)[0] ?? ''));
        if ($name === '') {
            return null;
        }
        if (mb_strlen($name) > self::NAME) {
            $cut = mb_substr($name, 0, self::NAME - 1);
            $space = mb_strrpos($cut, ' ');
            $name = rtrim($space !== false && $space > 10 ? mb_substr($cut, 0, $space) : $cut, ' ,;:-–').'…';
        }

        return $name;
    }

    /** What a button for a link says: where it goes, in a few words (WORDS by its path; Gmail; else ANY). */
    public static function words(string $url): string
    {
        if (str_starts_with($url, Telegram::GMAIL)) {
            return self::GMAIL;
        }
        $path = self::path($url) ?? '';
        foreach (self::WORDS as $pattern => $words) {
            if (preg_match('~'.$pattern.'~', $path) === 1) {
                return $words;
            }
        }

        return self::ANY;
    }

    /** Whether a link may be a button: one to this site, or to your Gmail. */
    public static function ours(string $url): bool
    {
        return self::path($url) !== null || str_starts_with($url, Telegram::GMAIL);
    }

    /** A link to this site as a path in it ("/invoices/9#payments"), or null for a link anywhere else. */
    public static function path(string $url): ?string
    {
        $root = rtrim(url('/'), '/');
        $path = str_starts_with($url, $root) ? substr($url, strlen($root)) : null;
        // The site itself, or a page of it: not another site whose name only starts the same (https://…tech.example).
        if ($path === null || ($path !== '' && ! in_array($path[0], ['/', '?', '#'], true))) {
            return null;
        }

        return $path === '' || $path[0] !== '/' ? '/'.$path : $path;
    }
}
