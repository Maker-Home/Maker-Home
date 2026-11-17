<?php

declare(strict_types=1);

namespace App\Http\Resources\MailingLists;

use App\Models\MailingLists\MailingList;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * Enough of a mailing list to name it (docs/design.md MSG-3, MSG-4): its id and its name.
 */
#[Example(['id' => 'Lm4QwX9sTr2VbN7kPz5HdY', 'name' => 'Newsletter'])]
final readonly class MailingListSummary
{
    /**
     * @param  PublicId  $id  The list's id.
     * @param  string  $name  Its name.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
    ) {}

    /**
     * The answer for a list.
     *
     * @param  MailingList  $list  The list.
     */
    public static function of(MailingList $list): self
    {
        return new self($list->publicId(), $list->name);
    }
}
