<?php

declare(strict_types=1);

namespace App\Http\Resources\MailingLists;

use App\Enums\Catalogue\Permission;
use App\Enums\MailingLists\MailingListCharge;
use App\Enums\MailingLists\MailingListType;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * A mailing list, as the API gives it (MSG-3, MIG-25, API-25): one shape for its list, its read
 * and every write to it. Every caller is given what it is called, what it is for and whether it takes a sign-up
 * from the public. What it is, the set of people a computed list is, whether the public may ask to join it, who
 * is in charge of it, its size now and when it was made and retired are given only to a caller who holds the
 * permission to view the lists or to manage them.
 */
#[Example(['id' => 'Bs5kD8tL', 'name' => 'Newsletter', 'description' => 'News of the shop, once a month.', 'takesSignUps' => true, 'type' => 'subscribed', 'openToPublic' => true, 'inCharge' => 'system', 'size' => 412, 'createdAt' => '2030-01-15T14:05:00Z'])]
final readonly class MailingListView
{
    /**
     * @param  PublicId  $id  The list's id.
     * @param  string  $name  Its name.
     * @param  string  $description  What it is for; empty where nothing is said.
     * @param  bool  $takesSignUps  Whether it takes a sign-up from the public: a subscribed list, open to the
     *                              public, in use, and in this system's charge.
     * @param  ?MailingListType  $type  Its type. Given only to a caller who views or manages the lists.
     * @param  ?MailingListSet  $peopleSet  The set of people a computed list is, with the record it names; left
     *                                      out for a subscribed list. Given only to a caller who views or
     *                                      manages the lists.
     * @param  ?bool  $openToPublic  Whether the public may ask to join it. Given only to a caller who views or
     *                               manages the lists.
     * @param  ?MailingListCharge  $inCharge  Which system is in charge of it; while it is the import source, the
     *                                        list is read-only here and nothing is sent to it. Given only to a
     *                                        caller who views or manages the lists.
     * @param  ?int  $size  How many addresses a message to it goes to now: unsubscribed addresses, and those on
     *                      the do-not-send list, are not counted. Worked out when asked, and only for a caller
     *                      who views or manages the lists. Derived.
     * @param  ?\DateTimeInterface  $createdAt  When it was made. Given only to a caller who views or manages the
     *                                          lists.
     * @param  ?\DateTimeInterface  $retiredAt  When it was retired; left out while it is in use. Given only to a
     *                                          caller who views or manages the lists.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public string $description,
        public bool $takesSignUps,
        #[ShownWith(Permission::MessagesMailingListView, Permission::MessagesMailingListEdit)] #[MayBeLeftOut] public ?MailingListType $type,
        #[ShownWith(Permission::MessagesMailingListView, Permission::MessagesMailingListEdit)] #[MayBeLeftOut] public ?MailingListSet $peopleSet,
        #[ShownWith(Permission::MessagesMailingListView, Permission::MessagesMailingListEdit)] #[MayBeLeftOut] public ?bool $openToPublic,
        #[ShownWith(Permission::MessagesMailingListView, Permission::MessagesMailingListEdit)] #[MayBeLeftOut] public ?MailingListCharge $inCharge,
        #[ShownWith(Permission::MessagesMailingListView, Permission::MessagesMailingListEdit)] #[MayBeLeftOut] #[Derived] public ?int $size,
        #[ShownWith(Permission::MessagesMailingListView, Permission::MessagesMailingListEdit)] #[MayBeLeftOut] public ?\DateTimeInterface $createdAt,
        #[ShownWith(Permission::MessagesMailingListView, Permission::MessagesMailingListEdit)] #[MayBeLeftOut] public ?\DateTimeInterface $retiredAt,
    ) {}
}
