<?php

declare(strict_types=1);

namespace App\Http\Resources\DirectorySyncs;

use App\Http\Resources\Reference;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\References;

/**
 * One page of the channels the chat plugins can keep the members of (SLK-4, API-5), with the chat plugins
 * that could not be asked now, as a list that cannot reach everything says what it left out.
 */
final readonly class ChatChannelList
{
    /**
     * @param  list<ChatChannel>  $items  The channels of the page.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     * @param  ?string  $previousCursor  The cursor of the page before; null on the first page.
     * @param  ?int  $totalSize  How many channels the list holds of the chat services that answered; left out unless `returnTotalSize` is sent.
     * @param  ?bool  $totalSizeIsMore  Whether a chat service had more channels than one call reads; given with `totalSize`.
     * @param  list<Reference>  $unreachable  The chat plugins in use that could not be asked now, whose channels are not listed; empty where every one answered. On every page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
        public ?string $previousCursor,
        #[MayBeLeftOut] public ?int $totalSize,
        #[MayBeLeftOut] public ?bool $totalSizeIsMore,
        #[References('plugin')] public array $unreachable,
    ) {}
}
