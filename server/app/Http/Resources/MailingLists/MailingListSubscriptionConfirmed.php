<?php

declare(strict_types=1);

namespace App\Http\Resources\MailingLists;

use App\Models\MailingLists\ListSubscription;
use App\Models\MailingLists\MailingList;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * A sign-up to a mailing list, confirmed by its address's owner (MSG-3, MSG-5): the list,
 * and when the address was subscribed to it.
 */
#[Example(['mailingListId' => 'Hn6bT2sW', 'name' => 'Newsletter', 'subscribedAt' => '2030-05-04T18:30:00Z'])]
final readonly class MailingListSubscriptionConfirmed
{
    /**
     * @param  PublicId  $mailingListId  The list.
     * @param  string  $name  The list's name.
     * @param  \DateTimeInterface  $subscribedAt  When the address was subscribed to it.
     */
    public function __construct(
        public PublicId $mailingListId,
        public string $name,
        public \DateTimeInterface $subscribedAt,
    ) {}

    /**
     * The answer for a subscription.
     *
     * @param  MailingList  $list  Its list.
     * @param  ListSubscription  $subscription  The subscription.
     */
    public static function of(MailingList $list, ListSubscription $subscription): self
    {
        return new self($list->publicId(), $list->name, $subscription->created_at);
    }
}
