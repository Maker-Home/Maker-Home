<?php

declare(strict_types=1);

namespace App\Services\MailingLists;

use App\Http\Resources\Documents\DocumentAudience;
use App\Http\Resources\MailingLists\MailingListView;
use App\Models\MailingLists\MailingList;

/**
 * The answer of a mailing list to an admin (docs/design.md MSG-3): the list with its size now, which is
 * worked out when asked.
 */
final readonly class MailingListAnswers
{
    /**
     * @param  MailingListRecipients  $recipients  The size of each list.
     */
    public function __construct(private MailingListRecipients $recipients) {}

    /**
     * The answer for a list.
     *
     * @param  MailingList  $list  The list.
     */
    public function view(MailingList $list): MailingListView
    {
        return new MailingListView(
            $list->publicId(),
            $list->name,
            $list->description,
            $list->type,
            DocumentAudience::of($list->peopleSet()),
            $list->open_to_public,
            $list->in_charge,
            $this->recipients->size($list),
            $list->created_at,
            $list->retired_at,
        );
    }
}
