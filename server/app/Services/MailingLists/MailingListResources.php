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
 * The answer of a mailing list (docs/design.md MSG-3, API-25): for a caller who reads every list, the list
 * whole, with its size now, which is worked out when asked, and the record its set names by its name, read for
 * a whole page in a fixed number of statements; for anyone else what it is called, what it is for and whether
 * it takes a sign-up, with nothing else worked out.
 */
final readonly class MailingListResources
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
     * The answer for a list, whole: its read and its writes are called only by a caller who views or manages
     * the lists.
     *
     * @param  MailingList  $list  The list.
     */
    public function view(MailingList $list): MailingListView
    {
        return $this->views([$list], true)[0];
    }

    /**
     * The answers for some lists, in their order.
     *
     * @param  list<MailingList>  $lists  The lists.
     * @param  bool  $whole  Whether the caller reads every list, so is given each whole; otherwise only what
     *                       every caller is given is worked out.
     * @return list<MailingListView>
     */
    public function views(array $lists, bool $whole): array
    {
        if (! $whole) {
            return array_map(static fn (MailingList $list): MailingListView => new MailingListView(
                $list->publicId(), $list->name, $list->description, MailingListRepository::takesSignUps($list), null, null, null, null, null, null, null,
            ), $lists);
        }
        $sets = array_values(array_filter(array_map(static fn (MailingList $list): ?PeopleSetChoice => $list->peopleSet(), $lists)));
        $names = $this->sets->recordNames($sets);
        $sizes = $this->recipients->sizes($lists);

        return array_map(static function (MailingList $list) use ($names, $sizes): MailingListView {
            $set = $list->peopleSet();

            return new MailingListView(
                $list->publicId(),
                $list->name,
                $list->description,
                MailingListRepository::takesSignUps($list),
                $list->type,
                $set === null ? null : new MailingListSet($set->key, PeopleSetRecord::of($set, $names)),
                $list->open_to_public,
                $list->in_charge,
                $sizes[$list->id],
                $list->created_at,
                $list->retired_at,
            );
        }, $lists);
    }
}
