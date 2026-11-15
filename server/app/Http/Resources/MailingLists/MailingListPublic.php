<?php

declare(strict_types=1);

namespace App\Http\Resources\MailingLists;

use App\Models\MailingLists\MailingList;
use App\Support\PublicId;

/**
 * A mailing list the public may ask to join, as the API gives it to anyone (docs/design.md MSG-3): its id,
 * its name and what it is for, and nothing about who is on it.
 */
final readonly class MailingListPublic
{
    /**
     * @param  PublicId  $id  The list's id.
     * @param  string  $name  Its name.
     * @param  string  $description  What it is for; empty where nothing is said.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public string $description,
    ) {}

    /**
     * The answer for a list.
     *
     * @param  MailingList  $list  The list.
     */
    public static function of(MailingList $list): self
    {
        return new self($list->publicId(), $list->name, $list->description);
    }
}
