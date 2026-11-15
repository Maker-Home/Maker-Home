<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\MailingLists;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\MailingLists\MailingListMember;
use App\Models\MailingLists\MailingList;
use App\Services\MailingLists\MailingListRecipients;
use App\Services\Permissions\HoldingNames;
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
 * who may be given that person, with the person's id; for any other caller it is left out, as though it
 * were not there. Paged by the address it stopped at, sealed as every cursor is.
 */
final readonly class ListMailingListMembers
{
    /**
     * @param  MailingListRecipients  $recipients  Who the list is sent to.
     * @param  HoldingNames  $names  Whether the caller may be given a person.
     * @param  CursorPager  $pager  Seals and opens the cursor.
     */
    public function __construct(
        private MailingListRecipients $recipients,
        private HoldingNames $names,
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
        $shown = $this->names->shownTo(Caller::of($request));
        $members = array_values(array_filter(
            $this->recipients->of([$mailingListId]),
            static fn (ListRecipient $recipient): bool => ($recipient->person === null || $shown($recipient->person)) && ($after === null || strcmp($recipient->address, $after) > 0),
        ));
        usort($members, static fn (ListRecipient $one, ListRecipient $other): int => strcmp($one->address, $other->address));
        $items = array_slice($members, 0, $page->limit);
        $last = end($items);
        $nextCursor = count($members) > $page->limit && $last instanceof ListRecipient ? $this->pager->seal(new Cursor(['address' => $last->address])) : null;

        return new Page(array_map(static fn (ListRecipient $recipient): MailingListMember => new MailingListMember($recipient->address, $recipient->person?->publicId()), $items), $nextCursor);
    }
}
