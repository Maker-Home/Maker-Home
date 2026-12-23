<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Store;

use App\ApiClient\ApiPool;
use App\ApiClient\CurrentToken;
use App\ApiClient\Item;
use App\ApiClient\ItemWaitlistEntry;
use App\ApiClient\ItemWaitlistEntryList;
use App\ApiClient\PendingCall;
use App\ApiClient\Program;
use App\ApiClient\Refusal;
use App\ApiClient\Session;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\PortalRecurring;
use App\Services\Portal\PortalResponses;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use App\Support\Ids;
use App\Support\Portal\PortalRefusals;
use App\Support\Portal\StoreWords;
use Illuminate\Contracts\Session\Session as SessionStore;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/store`: the member's Store, laid out as a shop (SVC-1, SVC-10, SVC-13, POR-20).
 *
 * Under Items and Donations, a grid of tiles for the items offered that a member buys themselves or that
 * anyone may, each a link to the item's page; a heading with nothing under it is not drawn. Above them the
 * card Offered to you, a row for each waitlist entry the server says holds a unit offered to the person, with
 * Buy it and No thanks ({@see LeaveItemWaitlist}), not drawn where nothing is offered; under them the card
 * Recurring ({@see PortalRecurring}). Kept to a program (EVT-45), the page is the items that program lists,
 * those the whole Store does not show among them, with a line that names the program and a link back, and
 * neither card; no control draws the filter, which arrives in the address. The whole Store leaves out an
 * item it does not show, which the list still gives an admin who manages items.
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

    /** The field of the address that keeps the page to a program's items, which each session of it lists. */
    public const string PROGRAM = 'programId';

    /** How many of the person's waitlist entries are read: one page, the most the API gives. */
    public const int ENTRIES_LIMIT = 200;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalPerson  $person  Whose Store it is.
     * @param  PortalRecurring  $recurring  What of the person's recurs, which the card Recurring draws.
     * @param  PortalResponses  $responses  The page when the API refuses who is calling.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  IdempotencyKeys  $keys  The key of each form of the card Offered to you.
     * @param  SessionStore  $sessionStore  What the last form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private PortalPerson $person,
        private PortalRecurring $recurring,
        private PortalResponses $responses,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private SessionStore $sessionStore,
        private Factory $views,
    ) {}

    /** The page. */
    public function __invoke(Request $request): Response
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->responses->refusedPage($token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::TITLE);
        }
        $programId = $this->idFrom($request, self::PROGRAM);
        $kept = $programId !== null;
        // The items, the person's waitlist entries and their recurring items, together with the organization.
        $askedItems = $this->pool->listItems(programId: $programId, limit: self::LIST_LIMIT);
        $askedEntries = $kept ? null : $this->pool->listPersonItemWaitlistEntries($token->person->id, limit: self::ENTRIES_LIMIT);
        if (! $kept) {
            $this->recurring->items();
        }
        $items = $askedItems->answer();
        // The whole Store leaves out what it does not show, which the list still gives an admin who manages items.
        $offered = $items instanceof Refusal ? [] : array_values(array_filter($items->items, static fn (Item $item): bool => StoreWords::offered($item) && ($kept || $item->shownInStore)));
        $faults = FormFaults::fromSession($this->sessionStore);

        return new Response($this->views->make('portal.store.show', [
            'items' => array_values(array_filter($offered, static fn (Item $item): bool => ! $item->donation)),
            'donations' => array_values(array_filter($offered, static fn (Item $item): bool => $item->donation)),
            'itemsRefused' => $items instanceof Refusal ? $this->refusals->forPerson($items, 'listItems') : null,
            'faults' => $faults,
            'offers' => $askedEntries === null ? null : $this->offers($request, $askedEntries, $faults),
            'keptTo' => $kept ? $this->keptTo($programId, $items instanceof Refusal) : null,
        ])->render());
    }

    /** The id the address gives in a field, or null where it gives none or one that is not an id. */
    private function idFrom(Request $request, string $field): ?string
    {
        $id = $request->query($field);

        return is_string($id) && preg_match(Ids::REGEX, $id) === 1 ? $id : null;
    }

    /**
     * The name of the program the page is kept to, from its read: '' where it could not be read, or where
     * the list was refused, which says why in its own words.
     */
    private function keptTo(?string $programId, bool $refused): string
    {
        if ($refused || $programId === null) {
            return '';
        }
        $program = $this->pool->readProgram($programId)->answer();

        return $program instanceof Program ? $program->name : '';
    }

    /**
     * What the card Offered to you draws: each entry the server says holds a unit offered to the person,
     * the key of each row's form, and the refusal of the last No thanks
     * with the entry it was about.
     *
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
