<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Registrations;

use App\ApiClient\ApiClient;
use App\ApiClient\CalendarEvent;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\ApiClient\WaitlistEntry;
use App\Http\Controllers\Public\Events\WaitlistWords;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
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
 * until when. A place's event that cannot be read is listed with no day.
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
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Who is signed in.
     * @param  OrganizationTime  $organization  The time zone every time is shown in.
     * @param  ClockInterface  $clock  Now.
     * @param  RefusalsForPeople  $refusals  A refusal as the page shows it.
     * @param  UrlGenerator  $urls  Each event's page.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private OrganizationTime $organization,
        private ClockInterface $clock,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
    ) {}

    /**
     * The places the person stands in.
     *
     * @return list<array{entryId: string, eventId: string, title: string, href: string, when: string, words: string, offered: bool}>|ShownRefusal
     */
    public function standing(): array|ShownRefusal
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->refusals->forPerson($token ?? PortalRefusals::unreadable(), 'readCurrentToken');
        }
        $list = $this->api->listPersonEventWaitlistEntries($token->personId, null, null, self::MOST);
        if ($list instanceof Refusal) {
            return $this->refusals->forPerson($list, 'listPersonEventWaitlistEntries');
        }
        $zone = $this->organization->zone();
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $rows = [];
        foreach (array_filter($list->items, static fn (WaitlistEntry $entry): bool => WaitlistWords::standing($entry)) as $entry) {
            $event = $this->api->readEvent($entry->eventId);
            $rows[] = [
                'entryId' => $entry->id,
                'eventId' => $entry->eventId,
                'title' => $entry->eventTitle,
                'href' => $this->urls->route('events.event', ['eventId' => $entry->eventId]),
                'when' => $event instanceof CalendarEvent ? RegistrationsReader::when($event, $zone, $now) : '',
                'words' => WaitlistWords::place($entry, $zone, $now),
                'offered' => WaitlistWords::offered($entry),
            ];
        }

        return $rows;
    }
}
