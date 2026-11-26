<?php

declare(strict_types=1);

namespace App\Http\Resources\SignIn;

use App\Models\SignIn\SignInSession;
use App\Support\Api\Page;
use App\Support\Contract\MayBeLeftOut;
use Carbon\CarbonImmutable;

/**
 * One page of personal tokens (docs/design.md API-18, API-5): one person's, or every person's the caller
 * is shown.
 */
final readonly class PersonalTokenList
{
    /**
     * @param  list<PersonalToken>  $items  The tokens, the newest first.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     * @param  ?string  $previousCursor  The cursor of the page before; null on the first page.
     * @param  ?int  $totalSize  How many records the list holds for this caller under the filters sent, counted to 10,000; left out unless `returnTotalSize` is sent, and where the count was stopped for its time.
     * @param  ?bool  $totalSizeIsMore  Whether the count stopped at 10,000 and the list holds more; given with `totalSize`.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
        public ?string $previousCursor,
        #[MayBeLeftOut] public ?int $totalSize,
        #[MayBeLeftOut] public ?bool $totalSizeIsMore,
    ) {}

    /**
     * The answer for a page of tokens' sessions.
     *
     * @param  Page<SignInSession>  $page  The page, each token with its person loaded.
     * @param  array<int, CarbonImmutable>  $usedAt  When each was last used, by its row key; one never used left out.
     */
    public static function of(Page $page, array $usedAt): self
    {
        return new self(array_map(static fn (SignInSession $token): PersonalToken => PersonalToken::of($token, $usedAt[$token->id] ?? null), $page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
