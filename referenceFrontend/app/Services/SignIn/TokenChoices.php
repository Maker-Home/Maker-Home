<?php

declare(strict_types=1);

namespace App\Services\SignIn;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Support\SignIn\TokenChoiceWords;

/**
 * The server's list of what a person may choose for a personal token (docs/design.md API-18,
 * `listPersonalTokenScopes`), read for the form that makes one and for the words of what each token can do.
 */
final readonly class TokenChoices
{
    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     */
    public function __construct(private ApiPool $pool) {}

    /**
     * The choices of a person, which the form draws, whether each can be used now.
     *
     * @param  string  $personId  The person the token would be for.
     */
    public function of(string $personId): TokenChoiceWords|Refusal
    {
        $list = $this->pool->listPersonalTokenScopes($personId)->answer();

        return $list instanceof Refusal ? $list : new TokenChoiceWords($list->items);
    }

    /**
     * The words for tokens' scopes, read from the list only where some token is narrowed: a list of
     * tokens that all do everything asks nothing. Where the list is refused, each value is named by itself.
     *
     * @param  string  $personId  The person reading, whose list gives the words.
     * @param  list<array<array-key, \BackedEnum|string>>  $scopeLists  Each token's scopes, as the API answers them.
     */
    public function wordsFor(string $personId, array $scopeLists): TokenChoiceWords
    {
        foreach ($scopeLists as $scopes) {
            if (TokenChoiceWords::narrowed($scopes)) {
                $words = $this->of($personId);

                return $words instanceof Refusal ? new TokenChoiceWords([]) : $words;
            }
        }

        return new TokenChoiceWords([]);
    }
}
