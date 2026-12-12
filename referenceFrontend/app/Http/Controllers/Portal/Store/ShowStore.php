<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Store;

use App\ApiClient\ApiPool;
use App\ApiClient\CalendarEvent;
use App\ApiClient\Course;
use App\ApiClient\CurrentToken;
use App\ApiClient\Item;
use App\ApiClient\ItemWaitlistEntry;
use App\ApiClient\ItemWaitlistEntryList;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\PortalRecurring;
use App\Services\Portal\PortalResponses;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use App\Support\Portal\PortalRefusals;
use App\Support\Portal\StoreWords;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/store`: the member's Store, laid out as a shop (docs/design.md POR-20, PAY-18, SVC-1, SVC-2,
 * SVC-4, W-20): under the headings Items and Donations, a grid of tiles (`<x-item-tile>`), one for each
 * item offered that a member buys themselves or that anyone may, from one `listItems`: its first picture,
 * its name, one line of price and, for a numbered item, how many units are free or that it is sold out,
 * each a link to the item's page ({@see ShowStoreItem}), where it is bought or given. A heading with
 * nothing under it is not drawn. Under the grids, the card Recurring, everything of theirs that recurs
 * ({@see PortalRecurring}), each with End, or Stop for a donation. Two calls beside the shell's; the
 * pictures are fetched by the browser. A list the API refuses says so where the grids would stand, and
 * the rest is drawn. End and Stop act in place (public/assets/parts.js) and redraw the card
 * ({@see self::RECURRING}).
 *
 * First of all, above the grids, the card Offered to you (docs/design.md SVC-10), from one more read, the
 * person's waitlist entries (`listPersonItemWaitlistEntries`, one page): a row for each that the server
 * says holds a unit offered to them, until when, with Buy it, a link to the item's page, where its
 * prices lead to the page that buys it, and No thanks behind an "are you sure" ({@see LeaveItemWaitlist}),
 * which acts in place and redraws the card ({@see self::OFFERS}), its refusal drawn in its row. With no
 * offer, or the read refused, the card is not drawn.
 *
 * Kept to an event, `?eventId=`, or to a course, `?courseId=`, the page is the Store's items that go with that
 * event, class or course (docs/design.md EVT-45, SVC-13, W-135), from `listItems` with the same filter, in the
 * order listed, those the whole Store does not show among them, with a line that names the event, from its read
 * (`readEvent`), or the course, from its (`readCourse`), and a link back to the whole Store; neither card is drawn
 * there. No control draws either filter: it arrives in the address, from a registration's Store items or a link
 * an admin shares. A filter that names what the caller cannot read draws the list's refusal in the grids' place.
 * Given both, the list is kept to both and the line names the event. The whole Store leaves out an item it does
 * not show, which an admin who manages items is still given by the list. An address whose id is not one is the
 * whole Store.
 */
final readonly class ShowStore
{
    /** The page's title. */
    public const string TITLE = 'Store';

    /** The parts End and Stop redraw: the card Recurring, with its refusal. */
    public const string RECURRING = RecurringPage::PART;

    /** The part No thanks redraws: the card Offered to you, drawn empty where nothing is offered. */
    public const string OFFERS = 'storeOffers';

    /** The name of the page's forms, for a refusal shown at the top. */
    public const string FORM = 'store';

    /** How many tiles stand in the first row at the widest: those after it fetch their picture lazily. */
    public const int FIRST_ROW = 4;

    /** How many items are read: one page, more than are offered. */
    public const int LIST_LIMIT = 50;

    /** The part that holds everything under the page's head, which the link back to the whole Store redraws. */
    public const string BODY = 'storeBody';

    /** The field of the address that keeps the page to an event's items. */
    public const string EVENT = 'eventId';

    /** The field of the address that keeps the page to a course's items. */
    public const string COURSE = 'courseId';

    /** How many of the person's waitlist entries are read: one page, the most the API gives. */
    public const int ENTRIES_LIMIT = 200;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalPerson  $person  Whose Store it is.
     * @param  PortalRecurring  $recurring  What of the person's recurs, which the card Recurring draws.
     * @param  PortalResponses  $responses  The page when the API refuses who is calling.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  IdempotencyKeys  $keys  The key of each form of the card Offered to you.
     * @param  Session  $session  What the last form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private PortalPerson $person,
        private PortalRecurring $recurring,
        private PortalResponses $responses,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last form left.
     */
    public function __invoke(Request $request): Response
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->responses->refusedPage($token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::TITLE);
        }
        $eventId = $this->idFrom($request, self::EVENT);
        $courseId = $this->idFrom($request, self::COURSE);
        $kept = $eventId !== null || $courseId !== null;
        // The items, the person's waitlist entries and their recurring items, together with the organization.
        $askedItems = $this->pool->listItems(courseId: $courseId, eventId: $eventId, limit: self::LIST_LIMIT);
        $askedEntries = $kept ? null : $this->pool->listPersonItemWaitlistEntries($token->person->id, limit: self::ENTRIES_LIMIT);
        if (! $kept) {
            $this->recurring->items();
        }
        $items = $askedItems->answer();
        // The whole Store leaves out what it does not show, which the list still gives an admin who manages items.
        $offered = $items instanceof Refusal ? [] : array_values(array_filter($items->items, static fn (Item $item): bool => StoreWords::offered($item) && ($kept || $item->shownInStore)));
        $faults = FormFaults::fromSession($this->session);

        return new Response($this->views->make('portal.store.show', [
            'items' => array_values(array_filter($offered, static fn (Item $item): bool => ! $item->donation)),
            'donations' => array_values(array_filter($offered, static fn (Item $item): bool => $item->donation)),
            'itemsRefused' => $items instanceof Refusal ? $this->refusals->forPerson($items, 'listItems') : null,
            'faults' => $faults,
            'offers' => $askedEntries === null ? null : $this->offers($request, $askedEntries, $faults),
            'keptTo' => $kept ? $this->keptTo($eventId, $courseId, $items instanceof Refusal) : null,
            'keptToCourse' => $eventId === null && $courseId !== null,
        ])->render());
    }

    /**
     * The id the address gives in a field, or null where it gives none or one that is not an id.
     *
     * @param  Request  $request  The request.
     * @param  string  $field  The field of the address.
     */
    private function idFrom(Request $request, string $field): ?string
    {
        $id = $request->query($field);

        return is_string($id) && preg_match('/^[A-Za-z0-9]{22,64}$/', $id) === 1 ? $id : null;
    }

    /**
     * The name of the event or course the page is kept to, from its read: '' where it could not be read, or
     * where the list was refused, which says why in its own words.
     *
     * @param  ?string  $eventId  The event the page is kept to, which is named before a course.
     * @param  ?string  $courseId  The course the page is kept to.
     * @param  bool  $refused  Whether the list was refused.
     */
    private function keptTo(?string $eventId, ?string $courseId, bool $refused): string
    {
        if ($refused) {
            return '';
        }
        if ($eventId !== null) {
            $event = $this->pool->readEvent($eventId)->answer();

            return $event instanceof CalendarEvent ? $event->title : '';
        }
        $course = $courseId === null ? null : $this->pool->readCourse($courseId)->answer();

        return $course instanceof Course ? $course->name : '';
    }

    /**
     * What the card Offered to you draws: each entry the server says holds a unit offered to the person,
     * the key of each row's form, and the refusal of the last No thanks
     * with the entry it was about.
     *
     * @param  Request  $request  The request, with what the last form left.
     * @param  PendingCall<ItemWaitlistEntryList>  $asked  The person's waitlist entries, asked.
     * @param  FormFaults  $faults  What the last form left.
     * @return array{entries: list<ItemWaitlistEntry>, keys: array<string, string>, refused: ?ShownRefusal, refusedFor: ?string}
     */
    private function offers(Request $request, PendingCall $asked, FormFaults $faults): array
    {
        $read = $asked->answer();
        $entries = $read instanceof Refusal ? [] : array_values(array_filter($read->items, StoreWords::isOffered(...)));
        $refusedFor = $request->old(LeaveItemWaitlist::ENTRY);
        $refusedFor = is_string($refusedFor) ? $refusedFor : null;
        $keys = [];
        foreach ($entries as $entry) {
            $keys[$entry->id] = $this->keys->forForm($request, $entry->id === $refusedFor ? LeaveItemWaitlist::FORM : LeaveItemWaitlist::FORM.'.'.$entry->id);
        }

        return [
            'entries' => $entries,
            'keys' => $keys,
            'refused' => $faults->refusalFor(LeaveItemWaitlist::FORM),
            'refusedFor' => $refusedFor,
        ];
    }
}
