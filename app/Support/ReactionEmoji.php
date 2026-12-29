<?php

namespace App\Support;

/** What a reaction may be, on a message and on a post of the feed. */
final class ReactionEmoji
{
    /**
     * No words: someone who may only react must not be able to write with it. ℹ counts as a letter.
     *
     * @return list<string>
     */
    public static function rules(): array
    {
        return ['required', 'string', 'max:16', 'not_regex:/(?!ℹ)\p{L}|\s/u'];
    }
}
