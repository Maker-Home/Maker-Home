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
use App\Support\Api\StandardRefusals;
use App\Support\MailingLists\ListRecipient;
use App\Support\Refusal;
use Illuminate\Pagination\Cursor;

/**
 * List who a mailing list is sent to now (docs/design.md MSG-3, SEC-10): each address, in the order of the
 * addresses, worked out when asked, with no address unsubscribed from it or on the do-not-send list. An
 * address a subscription gave names no person, since a subscription is kept by its address alone. An
 * address a computed list's set gave is the address of a person on record, and is listed only to a caller
 * who may see that person's name, with the person; for any other caller it is left out, as though it
 * were not there. Whose names the caller may see is asked once for every person the list gives, so a page
 * costs a fixed number of statements. Paged by the address it stopped at, sealed as every cursor is.
 */
final readonly class ListMailingListMembers
{
    /**
     * @param  MailingListRecipients  $recipients  Who the list is sent to.
     * @param  VisibleClassesOfMany  $visible  Whose names the caller may see, asked for every person at once.
     * @param  CursorPager  $pager  Seals and opens the cursor.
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
        $after = null;
        if ($page->cursor !== null) {
            $after = $this->pager->open($page->cursor)?->parameter('address');
            if (! is_string($after)) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave.']);
            }
        }
        $recipients = $this->recipients->of([$mailingListId]);
        $people = array_values(array_filter(array_map(static fn (ListRecipient $recipient): ?Person => $recipient->person, $recipients)));
        $seen = $people === [] ? [] : $this->visible->visibleClassesOfMany(Caller::of($request), $people);
        $shown = static fn (Person $person): bool => in_array(VisibilityClass::Name, $seen[$person->public_id] ?? [], true);
        // The whole list as this caller is given it, in order, then the cursor, then the page.
        $members = array_values(array_filter($recipients, static fn (ListRecipient $recipient): bool => $recipient->person === null || $shown($recipient->person)));
        usort($members, static fn (ListRecipient $one, ListRecipient $other): int => strcmp($one->address, $other->address));
        $ahead = $after === null ? $members : array_values(array_filter($members, static fn (ListRecipient $recipient): bool => strcmp($recipient->address, $after) > 0));
        $items = array_slice($ahead, 0, $page->limit);
        $last = end($items);
        $nextCursor = count($ahead) > $page->limit && $last instanceof ListRecipient ? $this->pager->seal(new Cursor(['address' => $last->address])) : null;

        return Page::counted(array_map(static fn (ListRecipient $recipient): MailingListMember => new MailingListMember($recipient->address, $recipient->person === null ? null : PersonSummary::of($recipient->person, $seen[$recipient->person->public_id] ?? [])), $items), $nextCursor, $page, count($members));
    }
}
