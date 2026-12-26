<?php

namespace App\Support;

/**
 * Text without what nobody can see. Unicode has characters that take no room, or turn the direction of
 * the ones after them. With those a text can carry a message its sender never saw, or read differently
 * from what it is. For anything a person agrees to by looking at it.
 */
final class VisibleText
{
    private const INVISIBLE = '/[\x{00}-\x{08}\x{0B}-\x{1F}\x{7F}-\x{9F}\x{AD}\x{34F}\x{61C}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{200B}\x{200E}\x{200F}\x{2028}-\x{202E}\x{2060}-\x{206F}\x{2800}\x{3164}\x{FE00}-\x{FE0E}\x{FEFF}\x{FFA0}\x{FFF0}-\x{FFFB}\x{1BCA0}-\x{1BCA3}\x{1D173}-\x{1D17A}\x{E0000}-\x{E0FFF}]/u';

    /** Emoji are joined with this one. Anywhere else it is only hidden. */
    private const LONE_JOINER = '/(?<![\p{So}\p{Sk}\x{FE0F}])\x{200D}|\x{200D}(?![\p{So}\x{2640}\x{2642}])/u';

    /** Persian and the scripts of India need this one between letters. */
    private const LONE_NON_JOINER = '/(?<![\p{Arabic}\p{Devanagari}\p{Bengali}\p{Gujarati}\p{Gurmukhi}\p{Kannada}\p{Malayalam}\p{Oriya}\p{Tamil}\p{Telugu}\p{Sinhala}])\x{200C}|\x{200C}(?=\x{200C})/u';

    /** Makes a sign an emoji. Once is enough. */
    private const LONE_VARIANT = '/(?<![\p{So}\p{Sm}\p{Po}\p{Nd}])\x{FE0F}/u';

    public static function of(string $text): string
    {
        $text = mb_scrub(str_replace(["\r\n", "\r"], "\n", $text), 'UTF-8');

        return preg_replace([self::INVISIBLE, self::LONE_JOINER, self::LONE_NON_JOINER, self::LONE_VARIANT], '', $text) ?? '';
    }

    /**
     * Every text in a list, however deep.
     *
     * @template T
     *
     * @param  T  $value
     * @return T
     */
    public static function in(mixed $value): mixed
    {
        return match (true) {
            is_string($value) => self::of($value),
            is_array($value) => array_map(self::in(...), $value),
            default => $value,
        };
    }
}
