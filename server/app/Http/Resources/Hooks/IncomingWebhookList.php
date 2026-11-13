<?php

declare(strict_types=1);

namespace App\Http\Resources\Hooks;

/**
 * One page of the log of incoming webhooks (docs/design.md OPS-13, API-5).
 */
final readonly class IncomingWebhookList
{
    /**
     * @param  list<IncomingWebhook>  $items  The calls, the newest first, without their bodies.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
