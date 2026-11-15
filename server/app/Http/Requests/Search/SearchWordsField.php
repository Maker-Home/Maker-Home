<?php

declare(strict_types=1);

namespace App\Http\Requests\Search;

/**
 * The words of a search, as both its operations take them (docs/design.md ADM-13, SEC-48): `search`, 2 to
 * 100 characters, of one to eight words with spaces between, so one search costs what its limits allow.
 * A form request of search adds {@see searchRules()} to its own rules and reads the words with
 * {@see words()}.
 */
trait SearchWordsField
{
    /** The fewest characters the words have. */
    public const int WORDS_MIN_LENGTH = 2;

    /** The most characters the words have. */
    public const int WORDS_MAX_LENGTH = 100;

    /** The most words. */
    public const int MOST_WORDS = 8;

    /**
     * The rules of the words: needed, of one to eight words.
     *
     * @return array<string, list<string>>
     */
    protected function searchRules(): array
    {
        return [
            'search' => ['required', 'string', 'min:'.self::WORDS_MIN_LENGTH, 'max:'.self::WORDS_MAX_LENGTH, 'regex:/^\s*\S+(?:\s+\S+){0,'.(self::MOST_WORDS - 1).'}\s*$/'],
        ];
    }

    /**
     * The words, as given.
     */
    public function words(): string
    {
        return (string) $this->validated('search');
    }
}
