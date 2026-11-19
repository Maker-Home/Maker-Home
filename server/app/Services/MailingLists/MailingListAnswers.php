<?php

declare(strict_types=1);

namespace App\Services\MailingLists;

use App\Http\Resources\MailingLists\MailingListSet;
use App\Http\Resources\MailingLists\MailingListView;
use App\Http\Resources\PeopleSets\PeopleSetRecord;
use App\Models\MailingLists\MailingList;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\PeopleSets\PeopleSets;

/**
 * The answer of a mailing list to an admin (docs/design.md MSG-3): the list with its size now, which is
 * worked out when asked, and the record its set names by its name, read for a whole page in a fixed
 * number of statements.
 */
final readonly class MailingListAnswers
{
    /**
     * @param  MailingListRecipients  $recipients  The size of each list.
     * @param  PeopleSets  $sets  The name of the record each set names.
     */
    public function __construct(
        private MailingListRecipients $recipients,
        private PeopleSets $sets,
    ) {}

    /**
     * The answer for a list.
     *
     * @param  MailingList  $list  The list.
     */
    public function view(MailingList $list): MailingListView
    {
        return $this->views([$list])[0];
    }

    /**
     * The answers for some lists, in their order.
     *
     * @param  list<MailingList>  $lists  The lists.
     * @return list<MailingListView>
     */
    public function views(array $lists): array
    {
        $sets = array_values(array_filter(array_map(static fn (MailingList $list): ?PeopleSetChoice => $list->peopleSet(), $lists)));
        $names = $this->sets->recordNames($sets);

        return array_map(function (MailingList $list) use ($names): MailingListView {
            $set = $list->peopleSet();

            return new MailingListView(
                $list->publicId(),
                $list->name,
                $list->description,
                $list->type,
                $set === null ? null : new MailingListSet($set->key, PeopleSetRecord::of($set, $names)),
                $list->open_to_public,
                $list->in_charge,
                $this->recipients->size($list),
                $list->created_at,
                $list->retired_at,
            );
        }, $lists);
    }
}
