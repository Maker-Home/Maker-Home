<?php

declare(strict_types=1);

namespace App\Http\Resources\MailingLists;

use App\Enums\MailingLists\MailingListType;
use App\Support\Contract\Example;
use App\Support\MailingLists\MailingListChoice;
use App\Support\PublicId;

/**
 * One mailing list as an address's owner sees it (MSG-5, MIG-25): the list, whether the
 * address is sent it now, and whether it may be changed here.
 */
#[Example(['mailingListId' => 'Hn6bT2sW', 'name' => 'Newsletter', 'description' => 'News of the shop, once a month.', 'type' => 'subscribed', 'subscribed' => true, 'changeable' => true])]
final readonly class MailingListOption
{
    /**
     * @param  PublicId  $mailingListId  The list.
     * @param  string  $name  Its name.
     * @param  string  $description  What it is for; empty where nothing is said.
     * @param  MailingListType  $type  Its type: a computed list is sent to its set unless the address left it.
     * @param  bool  $subscribed  Whether the address is sent it now.
     * @param  bool  $changeable  Whether that may be changed here; false while the import source is in charge of the list.
     */
    public function __construct(
        public PublicId $mailingListId,
        public string $name,
        public string $description,
        public MailingListType $type,
        public bool $subscribed,
        public bool $changeable,
    ) {}

    /**
     * The answer for one list as shown.
     *
     * @param  MailingListChoice  $choice  The list as shown.
     */
    public static function of(MailingListChoice $choice): self
    {
        return new self($choice->list->publicId(), $choice->list->name, $choice->list->description, $choice->list->type, $choice->subscribed, $choice->changeable);
    }

    /**
     * The answers for lists as shown.
     *
     * @param  list<MailingListChoice>  $choices  The lists.
     * @return list<self>
     */
    public static function ofEach(array $choices): array
    {
        return array_map(self::of(...), $choices);
    }
}
