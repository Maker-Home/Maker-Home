<?php

declare(strict_types=1);

namespace App\Http\Resources\Hooks;

use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;

/**
 * One page of the log of incoming webhooks (OPS-13, API-5, PAY-55), with how many of the calls the list
 * is filtered to by plugin wait for a sender that could not be asked in its tries, and since when: such a
 * call is never refused for that, and waits to be asked again.
 */
#[Example(['waitingForSender' => 0, 'waitingForSenderSince' => null])]
final readonly class IncomingWebhookList
{
    /**
     * @param  list<IncomingWebhook>  $items  The calls, the newest first, without their bodies.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     * @param  ?string  $previousCursor  The cursor of the page before; null on the first page.
     * @param  ?int  $totalSize  How many records the list holds for this caller under the filters sent, counted to 10,000; left out unless `returnTotalSize` is sent, and where the count was stopped for its time.
     * @param  ?bool  $totalSizeIsMore  Whether the count stopped at 10,000 and the list holds more; given with `totalSize`.
     * @param  int  $waitingForSender  How many calls wait for a sender that could not be asked in its tries.
     * @param  ?\DateTimeInterface  $waitingForSenderSince  When the first of them arrived; null when none waits.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
        public ?string $previousCursor,
        #[MayBeLeftOut] public ?int $totalSize,
        #[MayBeLeftOut] public ?bool $totalSizeIsMore,
        public int $waitingForSender,
        public ?\DateTimeInterface $waitingForSenderSince,
    ) {}
}
