<?php

declare(strict_types=1);

namespace App\Http\Resources\Hooks;

/**
 * One page of the log of incoming webhooks (docs/design.md OPS-13, API-5, PAY-55), with how many of the
 * calls the list is filtered to by plugin wait for a sender that could not be asked in its tries, and
 * since when: such a call is never refused for that, and waits to be asked again.
 */
final readonly class IncomingWebhookList
{
    /**
     * @param  list<IncomingWebhook>  $items  The calls, the newest first, without their bodies.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     * @param  int  $waitingForSender  How many calls wait for a sender that could not be asked in its tries.
     * @param  ?\DateTimeInterface  $waitingForSenderSince  When the first of them arrived; null when none waits.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
        public int $waitingForSender,
        public ?\DateTimeInterface $waitingForSenderSince,
    ) {}
}
