<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Registrations;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\CalendarEvent;
use App\ApiClient\CurrentToken;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\ApiClient\WaitlistEntry;
use App\ApiClient\WaitlistEntryList;
use App\Http\Controllers\Public\Events\EventPaymentChoice;
use App\Http\Controllers\Public\Events\MemberSides;
use App\Http\Controllers\Public\Events\WaitlistWords;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Checkout\CheckoutStarts;
use App\Services\Checkout\PaymentChoice;
use App\Services\Portal\PortalPerson;
use App\Support\Api\ShownRefusal;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Psr\Clock\ClockInterface;

/**
 * The waiting lists the person signed in stands on (docs/design.md EVT-31, POR-8), for the part "Waiting
 * lists" of their page of registrations: their places that are waiting or have a seat offered, from the
 * first page of their places (`listPersonEventWaitlistEntries`), newest first as the server lists them,
 * each with its event's day as readEvent answers it, and their place in line or the seat offered and
 * until when. A place's event that cannot be read is listed with no day. A place with a seat offered that
 * costs the person something draws the ways to pay offered for the seat's checkout as its event says it
 * asks ({@see EventPaymentChoice}), each use read once for the page.
 */
final readonly class WaitlistsReader
{
    /**
     * The part "Waiting lists" of the page of registrations (public/assets/parts.js), always drawn, which
     * "Leave the waiting list" pressed there redraws.
     */
    public const string PART = 'registrationWaitlists';

    /** How many places are read. */
    public const int MOST = 50;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Who is signed in.
     * @param  OrganizationTime  $organization  The time zone every time is shown in.
     * @param  ClockInterface  $clock  Now.
     * @param  RefusalsForPeople  $refusals  A refusal as the page shows it.
     * @param  UrlGenerator  $urls  Each event's page.
     * @param  CheckoutStarts  $starts  The ways to pay a seat offered is paid through.
     */
    public function __construct(
        private ApiPool $pool,
        private ApiClient $api,
        private PortalPerson $person,
        private OrganizationTime $organization,
        private ClockInterface $clock,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
        private CheckoutStarts $starts,
    ) {}

    /**
     * The person's entries, added to the request's pool, as {@see standing()} reads them; null for nobody signed in.
     *
     * @return ?PendingCall<WaitlistEntryList>
     */
    public function askStanding(): ?PendingCall
    {
        $token = $this->person->token();

        return $token instanceof CurrentToken ? $this->pool->listPersonEventWaitlistEntries($token->person->id, null, null, self::MOST) : null;
    }

    /**
     * The places the person stands in.
     *
     * @param  ?PendingCall<WaitlistEntryList>  $asked  The person's entries, asked ({@see askStanding()}); null to read them here.
     * @return list<array{entryId: string, entryTag: string, eventId: string, title: string, href: string, when: string, words: string, offered: bool, payChoice: PaymentChoice}>|ShownRefusal
     */
    public function standing(?PendingCall $asked = null): array|ShownRefusal
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->refusals->forPerson($token ?? PortalRefusals::unreadable(), 'readCurrentToken');
        }
        $list = ($asked ?? $this->pool->listPersonEventWaitlistEntries($token->person->id, null, null, self::MOST))->answer();
        if ($list instanceof Refusal) {
            return $this->refusals->forPerson($list, 'listPersonEventWaitlistEntries');
        }
        $zone = $this->organization->zone();
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $offers = $this->starts->offered($this->api);
        $rows = [];
        $standing = array_filter($list->items, static fn (WaitlistEntry $entry): bool => WaitlistWords::standing($entry));
        // Each entry's event, asked together.
        $events = [];
        foreach ($standing as $entry) {
            $events[$entry->id] = $this->pool->readEvent($entry->event->id);
        }
        foreach ($standing as $entry) {
            $event = $events[$entry->id]->answer();
            $offered = WaitlistWords::offered($entry);
            $rows[] = [
                'entryId' => $entry->id,
                'entryTag' => $entry->etag,
                'eventId' => $entry->event->id,
                'title' => $entry->event->name,
                'href' => $this->urls->route('events.event', ['eventId' => $entry->event->id]),
                'when' => $event instanceof CalendarEvent ? RegistrationsReader::when($event, $zone, $now) : '',
                'words' => WaitlistWords::place($entry, $zone, $now),
                'offered' => $offered,
                'payChoice' => $offered && $event instanceof CalendarEvent && MemberSides::paid($event) ? EventPaymentChoice::of($offers, $event) : PaymentChoice::none(),
            ];
        }

        return $rows;
    }
}
