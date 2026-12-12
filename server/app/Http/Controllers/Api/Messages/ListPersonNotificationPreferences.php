<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Messages;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Messages\NotificationPreference;
use App\Http\Resources\Messages\NotificationPreferenceList;
use App\Models\People\Person;
use App\Services\Notifications\NotificationPreferenceRepository;
use App\Services\Notifications\PersonalNotificationListing;
use App\Support\Notifications\NotificationEntry;
use App\Support\Refusal;

/**
 * List what a person chose for each type of notification (docs/design.md NTF-3, NTF-9, POR-9): for every
 * notification that tells people one by one, in key order, the group a person finds it under, the channels
 * it may go on, whether it can be switched off, whether it goes everywhere whatever was chosen, and the
 * person's choice, or the notification's own where they made none. A notice to a role is listed only while
 * the person holds one of the roles it tells, or is a system admin, whom every such notice can reach. A
 * person reads their own; who else may is the permission function's. The member's Notifications page reads
 * it whole and draws it in its groups.
 */
final readonly class ListPersonNotificationPreferences
{
    /**
     * @param  PersonalNotificationListing  $listing  The notifications, paged.
     * @param  NotificationPreferenceRepository  $repository  The person's choices.
     */
    public function __construct(
        private PersonalNotificationListing $listing,
        private NotificationPreferenceRepository $repository,
    ) {}

    /**
     * One page of the person's choices.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Person  $personId  The person the path named.
     * @return NotificationPreferenceList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Person $personId): NotificationPreferenceList|Refusal
    {
        $page = $this->listing->page($personId, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }
        $choices = $this->repository->choicesOf($personId);
        $owner = $personId->publicId();

        return new NotificationPreferenceList(
            array_map(static fn (NotificationEntry $entry): NotificationPreference => NotificationPreference::of($owner, $entry, $choices[$entry->key] ?? null), $page->items),
            $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore,
        );
    }
}
