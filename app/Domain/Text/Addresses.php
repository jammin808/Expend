<?php

namespace App\Domain\Text;

/**
 * The one email address masker. Every address, with its mailto: and its angle brackets, becomes "[email]", except the
 * ones you keep. Used where text goes to the AI and the people in it shouldn't (an invitation's guests), the same way
 * MorningReport::clean() keeps addresses out of Telegram.
 */
final class Addresses
{
    public const WORD = '[email]';

    private const ADDRESS = '[A-Z0-9._%+\-]+@[A-Z0-9\-]+(?:\.[A-Z0-9\-]+)*\.[A-Z]{2,}';

    /**
     * @param  list<string>  $keep  addresses left as they are (any capitals)
     */
    public static function mask(string $text, array $keep = []): string
    {
        $kept = [];
        foreach ($keep as $address) {
            $kept[mb_strtolower(trim((string) $address))] = true;
        }

        return (string) preg_replace_callback(
            '/<\s*(?:mailto:)?('.self::ADDRESS.')\s*>|(?:mailto:)?('.self::ADDRESS.')/i',
            function (array $m) use ($kept): string {
                $address = mb_strtolower($m[1] !== '' ? $m[1] : ($m[2] ?? ''));

                return isset($kept[$address]) ? $m[0] : self::WORD;
            },
            $text,
        );
    }
}
