<?php

declare(strict_types=1);

namespace App\Http\Resources\Hooks;

use App\Enums\IncomingWebhooks\IncomingWebhookState;
use App\Support\Contract\MayBeLeftOut;
use App\Support\IncomingWebhooks\IncomingWebhookRow;
use App\Support\PublicId;

/**
 * One call a provider's outside system made, as it was stored, as the API gives it (docs/design.md INT-9,
 * OPS-13). The body is given only where one call is read: it can hold a payer's address or a reference
 * to a payment method.
 */
final readonly class IncomingWebhook
{
    /**
     * @param  PublicId  $id  The call's id.
     * @param  PublicId  $providerId  The provider it was made to.
     * @param  \DateTimeInterface  $receivedAt  When it arrived.
     * @param  IncomingWebhookState  $state  Where its processing stands; a call that was not proven is refused.
     * @param  int  $attempts  How many times it was tried.
     * @param  ?string  $lastError  What its last try failed with, or why it was refused.
     * @param  ?string  $body  The stored message, as it arrived; left out in a list, and null for a refused
     *                         call whose body was too large to keep.
     */
    public function __construct(
        public PublicId $id,
        public PublicId $providerId,
        public \DateTimeInterface $receivedAt,
        public IncomingWebhookState $state,
        public int $attempts,
        public ?string $lastError,
        #[MayBeLeftOut] public ?string $body = null,
    ) {}

    /**
     * The answer for a stored call.
     *
     * @param  IncomingWebhookRow  $row  The call.
     * @param  PublicId  $providerId  Its provider's id.
     * @param  bool  $withBody  Whether the body is given: where one call is read.
     */
    public static function of(IncomingWebhookRow $row, PublicId $providerId, bool $withBody): self
    {
        return new self(
            $row->publicId,
            $providerId,
            $row->receivedAt,
            $row->state,
            $row->attempts,
            $row->lastError,
            $withBody && $row->body !== null ? mb_scrub($row->body, 'UTF-8') : null,
        );
    }
}
