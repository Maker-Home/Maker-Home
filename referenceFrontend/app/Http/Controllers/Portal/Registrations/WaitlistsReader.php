<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Registrations;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\CurrentToken;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\ApiClient\Session;
use App\ApiClient\WaitlistEntry;
use App\ApiClient\WaitlistEntryList;
use App\Http\Controllers\Public\Sessions\MemberSides;
use App\Http\Controllers\Public\Sessions\SessionPaymentChoice;
use App\Http\Controllers\Public\Sessions\WaitlistWords;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Checkout\CheckoutStarts;
use App\Services\Checkout\PaymentChoice;
use App\Services\Portal\PortalPerson;
use App\Support\Addresses\Addresses;
use App\Support\Api\ShownRefusal;
use App\Support\Portal\PortalRefusals;
use Psr\Clock\ClockInterface;

/**
 * The waiting lists the person signed in stands on (docs/design.md EVT-31, POR-8), for the part "Waiting
 * lists" of their page of registrations: their places that are waiting or have a seat offered, from the
 * first page of their places (`listPersonSessionWaitlistEntries`), newest first as the server lists them,
 * each with its session's day as readSession answers it, and their place in line or the seat offered and
 * until when. A place's session that cannot be read is listed with no day. A place with a seat offered that
 * costs the person something draws the ways to pay offered for the seat's checkout as its session says it
 * asks ({@see SessionPaymentChoice}), each use read once for the page.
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
     * @param  Addresses  $addresses  The pages of a program and of a session.
     * @param  CheckoutStarts  $starts  The ways to pay a seat offered is paid through.
     */
    public function __construct(
        private ApiPool $pool,
        private ApiClient $api,
        private PortalPerson $person,
        private OrganizationTime $organization,
        private ClockInterface $clock,
        private RefusalsForPeople $refusals,
        private Addresses $addresses,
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

        return $token instanceof CurrentToken ? $this->pool->listPersonSessionWaitlistEntries($token->person->id, null, null, self::MOST) : null;
    }

    /**
     * The places the person stands in.
     *
     * @param  ?PendingCall<WaitlistEntryList>  $asked  The person's entries, asked ({@see askStanding()}); null to read them here.
     * @return list<array{entryId: string, entryTag: string, sessionId: string, title: string, href: string, when: string, words: string, offered: bool, payChoice: PaymentChoice}>|ShownRefusal
     */
    public function standing(?PendingCall $asked = null): array|ShownRefusal
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->refusals->forPerson($token ?? PortalRefusals::unreadable(), 'readCurrentToken');
        }
        $list = ($asked ?? $this->pool->listPersonSessionWaitlistEntries($token->person->id, null, null, self::MOST))->answer();
        if ($list instanceof Refusal) {
            return $this->refusals->forPerson($list, 'listPersonSessionWaitlistEntries');
        }
        $zone = $this->organization->zone();
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $offers = $this->starts->offered($this->api);
        $rows = [];
        $standing = array_filter($list->items, static fn (WaitlistEntry $entry): bool => WaitlistWords::standing($entry));
        // Each entry's session, asked together.
        $sessions = [];
        foreach ($standing as $entry) {
            $sessions[$entry->id] = $this->pool->readSession($entry->session->id);
        }
        foreach ($standing as $entry) {
            $session = $sessions[$entry->id]->answer();
            $offered = WaitlistWords::offered($entry);
            $rows[] = [
                'entryId' => $entry->id,
                'entryTag' => $entry->etag,
                'sessionId' => $entry->session->id,
                'title' => $entry->session->name,
                'href' => $session instanceof Session ? $this->addresses->session($session) : $this->addresses->sessionById($entry->session->id),
                'when' => $session instanceof Session ? RegistrationsReader::when($session, $zone) : '',
                'words' => WaitlistWords::place($entry, $zone, $now),
                'offered' => $offered,
                'payChoice' => $offered && $session instanceof Session && MemberSides::paid($session) ? SessionPaymentChoice::of($offers, $session) : PaymentChoice::none(),
            ];
        }

        return $rows;
    }
}
