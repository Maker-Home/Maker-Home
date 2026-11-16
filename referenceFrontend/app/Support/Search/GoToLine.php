<?php

declare(strict_types=1);

namespace App\Support\Search;

/**
 * One line of the group "Go to": an entry of the area's own menu that the person is offered and that
 * the words typed match, with the heading of the menu's group it stands under, where it has one.
 */
final readonly class GoToLine
{
    /**
     * @param  string  $label  The entry's words, as the menu shows them.
     * @param  string  $address  The page it opens.
     * @param  ?string  $heading  The heading of its group in the menu, or null.
     */
    public function __construct(
        public string $label,
        public string $address,
        public ?string $heading,
    ) {}

    /**
     * Whether words typed match an entry's words: each word typed is the start of one of the entry's
     * words, ignoring case, so "plans" offers "Plans" and "mem pl" offers "Membership plans".
     *
     * @param  string  $words  The words typed.
     * @param  string  $label  The entry's words.
     */
    public static function matches(string $words, string $label): bool
    {
        $typed = preg_split('/\s+/u', mb_strtolower(trim($words), 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY);
        $named = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($label, 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY);
        if ($typed === false || $named === false || $typed === []) {
            return false;
        }
        foreach ($typed as $word) {
            if (! array_any($named, static fn (string $name): bool => str_starts_with($name, $word))) {
                return false;
            }
        }

        return true;
    }
}
