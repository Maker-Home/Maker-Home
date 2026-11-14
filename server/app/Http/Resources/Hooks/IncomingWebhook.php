<?php

declare(strict_types=1);

namespace App\Http\Resources\Hooks;

use App\Enums\IncomingWebhooks\IncomingWebhookState;
use App\Support\Contract\MayBeLeftOut;
use App\Support\IncomingWebhooks\IncomingWebhookRow;
use App\Support\PublicId;

/**
 * One call a plugin's outside system made, as it was stored, as the API gives it (docs/design.md INT-9,
 * OPS-13). What its receiver kept of its body is given only where one call is read: it can hold a payer's
 * address or a reference to a payment method, and of a card never more than a saved method's display
 * hints. A refused call keeps nothing of its body, and the purge clears what was kept of a call once it
 * is done with, which the answer says, since such a call cannot be replayed.
 */
final readonly class IncomingWebhook
{
    /**
     * @param  PublicId  $id  The call's id.
     * @param  PublicId  $pluginId  The plugin it was made to.
     * @param  \DateTimeInterface  $receivedAt  When it arrived.
     * @param  IncomingWebhookState  $state  Where its processing stands; a call that was not proven is refused.
     * @param  int  $attempts  How many times it was tried.
     * @param  ?string  $lastError  What its last try failed with, or why it was refused.
     * @param  ?\DateTimeInterface  $bodyClearedAt  When what was kept of its body was cleared, after which
     *                                              it cannot be replayed; null for a call never cleared.
     * @param  ?string  $body  What its receiver kept of the message, which is all of it only where the
     *                         receiver needs it whole; left out in a list, and null for a call of which
     *                         nothing is kept: one refused, or one cleared.
     */
    public function __construct(
        public PublicId $id,
        public PublicId $pluginId,
        public \DateTimeInterface $receivedAt,
        public IncomingWebhookState $state,
        public int $attempts,
        public ?string $lastError,
        public ?\DateTimeInterface $bodyClearedAt,
        #[MayBeLeftOut] public ?string $body = null,
    ) {}

    /**
     * The answer for a stored call.
     *
     * @param  IncomingWebhookRow  $row  The call.
     * @param  PublicId  $pluginId  Its plugin's id.
     * @param  bool  $withBody  Whether the body is given: where one call is read.
     */
    public static function of(IncomingWebhookRow $row, PublicId $pluginId, bool $withBody): self
    {
        return new self(
            $row->publicId,
            $pluginId,
            $row->receivedAt,
            $row->state,
            $row->attempts,
            $row->lastError,
            $row->bodyClearedAt,
            $withBody && $row->body !== null ? mb_scrub($row->body, 'UTF-8') : null,
        );
    }
}
