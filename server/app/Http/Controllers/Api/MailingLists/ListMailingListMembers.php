<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\MailingLists;

use App\Contracts\Permissions\VisibleClassesOfMany;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\MailingLists\MailingListMember;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\MailingLists\MailingList;
use App\Models\People\Person;
use App\Services\MailingLists\MailingListRecipients;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\MailingLists\ListRecipient;
use App\Support\Refusal;

/**
 * List who a mailing list is sent to now (docs/design.md MSG-3, SEC-10): each address, in the order of the
 * addresses, worked out when asked, with no address unsubscribed from it or on the do-not-send list. An
 * address a subscription gave names no person, since a subscription is kept by its address alone. An
 * address a computed list's set gave is the address of a person on record, and is listed only to a caller
 * who may see that person's name, with the person; for any other caller it is left out, as though it
 * were not there. Whose names the caller may see is asked once for every person the list gives, so a page
 * costs a fixed number of statements. Held whole and paged by the shared pager.
 */
final readonly class ListMailingListMembers
{
    /**
     * @param  MailingListRecipients  $recipients  Who the list is sent to.
     * @param  VisibleClassesOfMany  $visible  Whose names the caller may see, asked for every person at once.
     * @param  CursorPager  $pager  Pages the list.
     */
    public function __construct(
        private MailingListRecipients $recipients,
        private VisibleClassesOfMany $visible,
        private CursorPager $pager,
    ) {}

    /**
     * One page of them.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  MailingList  $mailingListId  The list the path names.
     * @return Page<MailingListMember>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, MailingList $mailingListId): Page|Refusal
    {
        $page = $request->page();
        $recipients = $this->recipients->of([$mailingListId]);
        $people = array_values(array_filter(array_map(static fn (ListRecipient $recipient): ?Person => $recipient->person, $recipients)));
        $seen = $people === [] ? [] : $this->visible->visibleClassesOfMany(Caller::of($request), $people);
        $shown = static fn (Person $person): bool => in_array(VisibilityClass::Name, $seen[$person->public_id] ?? [], true);
        // The whole list as this caller is given it, in order, then the page.
        $members = array_values(array_filter($recipients, static fn (ListRecipient $recipient): bool => $recipient->person === null || $shown($recipient->person)));
        usort($members, static fn (ListRecipient $one, ListRecipient $other): int => strcmp($one->address, $other->address));
        $sliced = $this->pager->slice($members, $page, static fn (ListRecipient $recipient): string => $recipient->address, boundTo: 'mailingListMembers');
        if ($sliced instanceof Refusal) {
            return $sliced;
        }

        return $sliced->withItems(array_map(static fn (ListRecipient $recipient): MailingListMember => new MailingListMember($recipient->address, $recipient->person === null ? null : PersonSummary::of($recipient->person, $seen[$recipient->person->public_id] ?? [])), $sliced->items));
    }
}
