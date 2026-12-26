<?php

declare(strict_types=1);

namespace App\Http\Resources\Hooks;

use App\Enums\Catalogue\HookName;
use App\Enums\Hooks\WebhookDeliveryState;
use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Hooks\WebhookDeliveryRecord;
use App\Support\PublicId;
use App\Support\Refusal;

/**
 * One delivery of a hook to an outgoing webhook's address, with its retries (INT-8): what was sent where
 * one delivery is read, and without it in a list.
 */
#[Example(['id' => 'Bs5kD8tL', 'webhookSubscriptionId' => 'Pm3xR7cV', 'hookId' => 'Lt4wQ9zN', 'hookName' => 'person.created', 'state' => 'delivered', 'attempts' => 1, 'lastAttemptAt' => '2030-05-04T18:30:02Z', 'nextAttemptAt' => null, 'lastStatus' => 200])]
final readonly class WebhookDelivery
{
    /**
     * @param  PublicId  $webhookSubscriptionId  The subscription it was made for.
     * @param  PublicId  $hookId  The hook's id, the same on every delivery of it.
     * @param  int  $attempts  How many times it has been sent.
     * @param  ?\DateTimeInterface  $lastAttemptAt  When it was last sent; null before the first try.
     * @param  ?\DateTimeInterface  $nextAttemptAt  When it is next to be sent; null when it is not.
     * @param  ?int  $lastStatus  The HTTP status the address last answered with; null for no answer.
     * @param  ?HookDelivery  $body  What was sent. Present where one delivery is read, absent in a list
     *                               and where what was kept does not read as a hook's body, as one kept
     *                               under a hook's earlier name may not; such a delivery is never sent.
     */
    public function __construct(
        public PublicId $id,
        public PublicId $webhookSubscriptionId,
        public PublicId $hookId,
        public HookName $hookName,
        public WebhookDeliveryState $state,
        public int $attempts,
        public ?\DateTimeInterface $lastAttemptAt,
        public ?\DateTimeInterface $nextAttemptAt,
        public ?int $lastStatus,
        #[MayBeLeftOut] public ?HookDelivery $body,
    ) {}

    /**
     * The answer for a delivery.
     *
     * @param  bool  $withBody  Whether to carry what was sent, where it still reads.
     *
     * @throws \LogicException When a stored id is not a public id, which only a broken row can be.
     */
    public static function of(WebhookDeliveryRecord $delivery, bool $withBody): self
    {
        return new self(
            self::publicId($delivery->publicId),
            self::publicId($delivery->subscriptionId),
            self::publicId($delivery->hookId),
            $delivery->hookName,
            $delivery->state,
            $delivery->attempts,
            $delivery->lastAttemptAt,
            $delivery->nextAttemptAt,
            $delivery->lastStatus,
            $withBody ? HookDelivery::readBody($delivery->body) : null,
        );
    }

    /**
     * A list's answer for a delivery: without what was sent.
     *
     * @throws \LogicException When a stored id is not a public id.
     */
    public static function inList(WebhookDeliveryRecord $delivery): self
    {
        return self::of($delivery, false);
    }

    /**
     * A public id from its stored text.
     *
     * @throws \LogicException When it is not one.
     */
    private static function publicId(string $text): PublicId
    {
        $id = PublicId::fromText($text);
        if ($id instanceof Refusal) {
            throw new \LogicException('A delivery names its records by their public ids.');
        }

        return $id;
    }
}
