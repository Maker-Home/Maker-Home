<?php

declare(strict_types=1);

namespace App\Support\MailingLists;

use App\Enums\MailingLists\MailingListType;
use App\Support\PeopleSets\PeopleSetChoice;

/**
 * A new mailing list as it is asked for (docs/design.md MSG-3): its name, what it is for, its type, the set
 * of people a computed list is, and whether the public may ask to join a subscribed one.
 */
final readonly class MailingListWriting
{
    /**
     * @param  string  $name  Its name.
     * @param  string  $description  What it is for; empty for nothing said.
     * @param  MailingListType  $type  Its type.
     * @param  ?PeopleSetChoice  $set  The set a computed list is; null for a subscribed list.
     * @param  bool  $openToPublic  Whether the public may ask to join it; false for a computed list.
     *
     * @throws \InvalidArgumentException When the set does not fit the type, or a computed list is open to the public.
     */
    public function __construct(
        public string $name,
        public string $description,
        public MailingListType $type,
        public ?PeopleSetChoice $set,
        public bool $openToPublic,
    ) {
        if (($type === MailingListType::Computed) !== ($set !== null) || ($openToPublic && $type !== MailingListType::Subscribed)) {
            throw new \InvalidArgumentException('A computed list names a set and is not joined by the public; a subscribed list names none.');
        }
    }
}
