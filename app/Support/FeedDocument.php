<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;

/**
 * What a post of the feed says, as the editor makes it: paragraphs, headings, lists, quotes, code,
 * links and the people it names. Unlike a chat message the server can read it, so it is made safe
 * here before it is kept: only what is on these lists stays, and everything else is dropped.
 */
final class FeedDocument
{
    /** Each of these holds others. */
    private const BLOCKS = ['paragraph', 'heading', 'bulletList', 'orderedList', 'listItem', 'blockquote', 'codeBlock'];

    private const MARKS = ['bold', 'italic', 'underline', 'strike', 'code'];

    /** Nothing a person types by hand is deeper or larger than this. */
    private const DEPTH = 12;

    private const NODES = 3000;

    /** The people a document names, by what the editor says. They are checked before `clean` is told who is real. */
    public static function named(array $document): array
    {
        $ids = [];
        array_walk_recursive($document, function ($value, $key) use (&$ids) {
            if ($key === 'id' && is_numeric($value)) {
                $ids[] = (int) $value;
            }
        });

        return array_values(array_unique($ids));
    }

    /**
     * The document with nothing in it but what a post may have, or null when it says nothing.
     *
     * @param  array<int, string>  $people  who it may name: id => their name as it is now
     * @return array{document: array<string, mixed>|null, mentions: list<array{id: int, name: string}>}
     */
    public static function clean(array $document, array $people, int $most): array
    {
        if (($document['type'] ?? null) !== 'doc' || ! is_array($document['content'] ?? null)) {
            throw ValidationException::withMessages(['document' => 'That post is not in a form the feed can keep.']);
        }

        $count = 0;
        $named = [];
        $content = self::children($document['content'], $people, 1, $count, $named);
        // The editor leaves an empty line after the last one that was written.
        while ($content !== [] && self::isEmptyParagraph(end($content))) {
            array_pop($content);
        }
        $clean = ['type' => 'doc', 'content' => $content];
        $text = trim(RichText::plain($clean));

        if (mb_strlen($text) > $most) {
            throw ValidationException::withMessages(['document' => 'A post is limited to '.number_format($most).' characters.']);
        }

        return [
            'document' => $text === '' ? null : $clean,
            'mentions' => array_map(fn (int $id) => ['id' => $id, 'name' => $people[$id]], array_keys($named)),
        ];
    }

    /** A post from before it had an editor, or a plain line of text, as a document. */
    public static function read(?string $stored): ?array
    {
        if (blank($stored)) {
            return null;
        }

        $document = json_decode($stored, true);

        return is_array($document) && ($document['type'] ?? null) === 'doc' ? $document : RichText::paragraph($stored);
    }

    /** @param  array<string, mixed>  $node */
    private static function isEmptyParagraph(array $node): bool
    {
        return $node['type'] === 'paragraph' && trim(RichText::plain($node)) === '';
    }

    /**
     * @param  array<int, mixed>  $nodes
     * @param  array<int, string>  $people
     * @param  array<int, true>  $named
     * @return list<array<string, mixed>>
     */
    private static function children(array $nodes, array $people, int $depth, int &$count, array &$named): array
    {
        if ($depth > self::DEPTH) {
            throw ValidationException::withMessages(['document' => 'That post is nested too deeply.']);
        }

        $clean = [];

        foreach ($nodes as $node) {
            if (! is_array($node) || ++$count > self::NODES) {
                continue;
            }

            $type = $node['type'] ?? null;
            $inner = is_array($node['content'] ?? null) ? self::children($node['content'], $people, $depth + 1, $count, $named) : [];

            if ($type === 'text') {
                $text = mb_scrub((string) ($node['text'] ?? ''));
                if ($text !== '') {
                    $clean[] = array_filter(['type' => 'text', 'text' => $text, 'marks' => self::marks($node['marks'] ?? [])]);
                }
            } elseif ($type === 'mention') {
                $id = (int) ($node['attrs']['id'] ?? 0);
                if (isset($people[$id])) {
                    $named[$id] = true;
                    $clean[] = ['type' => 'mention', 'attrs' => ['id' => $id, 'label' => $people[$id]]];
                } else {
                    // Someone who is not here: the name stays as words, and nobody is told.
                    $clean[] = ['type' => 'text', 'text' => '@'.mb_substr(mb_scrub((string) ($node['attrs']['label'] ?? 'someone')), 0, 120)];
                }
            } elseif ($type === 'hardBreak' || $type === 'horizontalRule') {
                $clean[] = ['type' => $type];
            } elseif ($type === 'heading') {
                $clean[] = ['type' => 'heading', 'attrs' => ['level' => max(2, min(3, (int) ($node['attrs']['level'] ?? 2)))], 'content' => $inner];
            } elseif (in_array($type, self::BLOCKS, true)) {
                $clean[] = ['type' => $type, 'content' => $inner];
            } else {
                // A kind the feed does not know: what is in it stays, the kind does not.
                array_push($clean, ...$inner);
            }
        }

        return $clean;
    }

    /**
     * @param  mixed  $marks
     * @return list<array<string, mixed>>
     */
    private static function marks($marks): array
    {
        $clean = [];

        foreach (is_array($marks) ? $marks : [] as $mark) {
            $type = is_array($mark) ? ($mark['type'] ?? null) : null;

            if (in_array($type, self::MARKS, true)) {
                $clean[] = ['type' => $type];
            } elseif ($type === 'link') {
                $href = (string) ($mark['attrs']['href'] ?? '');
                // Only an address of the web or of mail: nothing that runs when it is pressed.
                if (preg_match('/^(https?:\/\/|mailto:)/i', $href) && strlen($href) <= 2000) {
                    $clean[] = ['type' => 'link', 'attrs' => ['href' => $href]];
                }
            }
        }

        return $clean;
    }
}
