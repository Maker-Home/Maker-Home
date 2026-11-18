<?php

declare(strict_types=1);

namespace App\Http\Resources\MailingLists;

use App\Enums\MailingLists\MailingListCharge;
use App\Enums\MailingLists\MailingListType;
use App\Http\Resources\Documents\DocumentAudience;
use App\Support\PublicId;

/**
 * A mailing list as an admin sees it (docs/design.md MSG-3, MIG-25): what it is, the set of people a
 * computed list is, whether the public may ask to join it, who is in charge of it, and its size now.
 */
final readonly class MailingListView
{
    /**
     * @param  PublicId  $id  The list's id.
     * @param  string  $name  Its name.
     * @param  string  $description  What it is for; empty where nothing is said.
     * @param  MailingListType  $type  Its type.
     * @param  ?DocumentAudience  $peopleSet  The set of people a computed list is; null for a subscribed list.
     * @param  bool  $openToPublic  Whether the public may ask to join it.
     * @param  MailingListCharge  $inCharge  Which system is in charge of it; while it is the import source, the list is read-only here and nothing is sent to it.
     * @param  int  $size  How many addresses a message to it goes to now: unsubscribed addresses, and those on the do-not-send list, are not counted. Worked out when asked.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  ?\DateTimeInterface  $retiredAt  When it was retired; null while it is in use.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public string $description,
        public MailingListType $type,
        public ?DocumentAudience $peopleSet,
        public bool $openToPublic,
        public MailingListCharge $inCharge,
        public int $size,
        public \DateTimeInterface $createdAt,
        public ?\DateTimeInterface $retiredAt,
    ) {}
}
