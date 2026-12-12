<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Household;

use App\ApiClient\ApiPool;
use App\ApiClient\Person;
use App\ApiClient\PersonInclude;
use App\ApiClient\RecurringItem;
use App\ApiClient\RecurringItemState;
use App\ApiClient\Refusal;
use App\ApiClient\Registration;
use App\ApiClient\RegistrationList;
use App\ApiClient\RegistrationState;
use App\Http\Controllers\Public\Events\MemberSides;
use App\Http\Controllers\Public\Events\TermsWords;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\PortalResponses;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /portal/household/people/{personId}`: one person on the signed-in person's family account, as an
 * adult on it sees them (docs/design.md PRM-15, D142): their standing, plan and last paid day from their
 * record (`readPerson`), read with two includes (API-25): what recurs for them now, the first page of
 * `listPersonRecurringItems`, and their registrations, the first page of `listPersonEventRegistrations`, from
 * which the registrations they have coming are drawn. The page is offered only for a person the
 * signed-in person's own record names on their household; anyone else is refused as the API refuses a
 * person not reached, and the API is not asked (SEC-10). Whether the caller may see the person is the API's alone: a person under 18 on
 * the account is refused to anyone but themselves, and the page is that refusal.
 *
 * A registration is coming while it is not canceled and its event's first meeting has not started, or the
 * event has none yet: a registration names no later meeting, so a class of several meetings that is under
 * way is not shown. Every page of the registrations is read, newest first, up to {@see self::MOST_PAGES}: the
 * first from the record's include, and the others from the list, from the include's cursor.
 *
 * A registration the signed-in person made for this person (`registeredBy`) offers Cancel while the server
 * says it may be canceled (`mayCancel`) and it is not waiting for its payment (docs/design.md EVT-7,
 * PRM-15): behind a box that says what is given back, from the event's terms, which its read gives
 * (`readEvent`, once for each such event). Whether the cancel goes through is the server's
 * ({@see CancelHouseholdRegistration}); where the event cannot be read, no Cancel is offered.
 */
final readonly class ShowHouseholdPerson
{
    /** The page's title where the person is not known. */
    public const string TITLE = 'Family account';

    /** How many registrations a page of them after the first holds: the largest page. */
    public const int REGISTRATIONS_PAGE = 200;

    /** The most pages of registrations read for one page. */
    public const int MOST_PAGES = 5;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalPerson  $person  Who is signed in, and the household their record names.
     * @param  PortalResponses  $responses  The page when the person is not on the account or the API refuses.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  ClockInterface  $clock  Now, against which a registration is coming.
     * @param  Factory  $views  Blade.
     * @param  IdempotencyKeys  $keys  The key each cancel box carries.
     * @param  Session  $session  What the last press left.
     * @param  OrganizationTime  $organization  The time zone the day a materials fee is kept from is said in.
     */
    public function __construct(
        private ApiPool $pool,
        private PortalPerson $person,
        private PortalResponses $responses,
        private RefusalsForPeople $refusals,
        private ClockInterface $clock,
        private Factory $views,
        private IdempotencyKeys $keys,
        private Session $session,
        private OrganizationTime $organization,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The page's request, for the keys of the cancel boxes.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        $record = $this->person->record();
        if (! $record instanceof Person) {
            return $this->responses->refusedPage($record ?? PortalRefusals::unreadable(), 'readPerson', self::TITLE);
        }
        if (! self::onTheAccount($record, $personId)) {
            return $this->responses->refusedPage(PortalRefusals::notOnTheAccount(), 'readPerson', self::TITLE);
        }
        $shown = $this->pool->readPerson($personId, PersonInclude::RecurringItems->value.','.PersonInclude::EventRegistrations->value)->answer();
        if ($shown instanceof Refusal) {
            return $this->responses->refusedPage($shown, 'readPerson', self::TITLE);
        }
        $holdings = $shown->included->recurringItems ?? PortalRefusals::unreadable();
        $registrations = $this->coming($personId, $shown->included?->eventRegistrations);
        $cancels = is_array($registrations) ? $this->cancels($request, $registrations, $record->id, $personId === $record->id ? null : $shown->displayName) : [];

        return new Response($this->views->make('portal.household.person', [
            'shown' => $shown,
            'holdings' => $holdings instanceof Refusal ? [] : array_values(array_filter($holdings->items, self::recurs(...))),
            'holdingsRefused' => $holdings instanceof Refusal ? $this->refusals->forPerson($holdings, 'listPersonRecurringItems') : null,
            'registrations' => is_array($registrations) ? $registrations : [],
            'registrationsRefused' => $registrations instanceof ShownRefusal ? $registrations : null,
            'cancels' => $cancels,
            'faults' => FormFaults::fromSession($this->session),
        ])->render());
    }

    /**
     * The Cancel each registration offers: one the signed-in person registered, that the server says may
     * be canceled now and that is not waiting for its payment, with what canceling now gives back from its
     * event's terms and the key its box carries. Each event is read once.
     *
     * @param  Request  $request  The page's request.
     * @param  list<Registration>  $registrations  The registrations drawn.
     * @param  string  $ownId  The signed-in person.
     * @param  ?string  $whose  The name of the person whose page it is; null where it is the signed-in person's own.
     * @return array<string, array{givenBack: string, key: string}> By the registration's id.
     */
    private function cancels(Request $request, array $registrations, string $ownId, ?string $whose): array
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $events = [];
        $cancels = [];
        foreach ($registrations as $registration) {
            if (! $registration->mayCancel || $registration->state === RegistrationState::AwaitingPayment || ($registration->registeredBy->id ?? null) !== $ownId) {
                continue;
            }
            $event = $events[$registration->event->id] ??= $this->pool->readEvent($registration->event->id)->answer();
            if ($event instanceof Refusal || $event->terms === null) {
                continue;
            }
            $cancels[$registration->id] = [
                'givenBack' => TermsWords::withFee(TermsWords::givenBack(TermsWords::forRegistration($event->terms, $registration->fullRefundUntil), $now, MemberSides::paid($event), $whose), TermsWords::feeKept($registration, $event, $now, $this->organization->zone())),
                'key' => $this->keys->forForm($request, CancelHouseholdRegistration::form($registration->id)),
            ];
        }

        return $cancels;
    }

    /**
     * Whether the person's own record names this person on their household.
     *
     * @param  Person  $record  The signed-in person's own record.
     * @param  string  $personId  The person named in the path.
     */
    private static function onTheAccount(Person $record, string $personId): bool
    {
        foreach ($record->household->people ?? [] as $person) {
            if ($person->id === $personId) {
                return true;
            }
        }

        return false;
    }

    /**
     * The person's registrations that are coming, the soonest first and those with no meeting yet last.
     *
     * @param  string  $personId  The person.
     * @param  ?RegistrationList  $first  The first page, as the person's read gave it; null where it was not given.
     * @return list<Registration>|ShownRefusal
     */
    private function coming(string $personId, ?RegistrationList $first): array|ShownRefusal
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $coming = [];
        $cursor = null;
        for ($page = 0; $page < self::MOST_PAGES; $page++) {
            $list = $page === 0 ? ($first ?? PortalRefusals::unreadable()) : $this->pool->listPersonEventRegistrations($personId, cursor: $cursor, limit: self::REGISTRATIONS_PAGE)->answer();
            if ($list instanceof Refusal) {
                return $this->refusals->forPerson($list, 'listPersonEventRegistrations');
            }
            foreach ($list->items as $registration) {
                if ($registration->state !== RegistrationState::Canceled && ($registration->mayCancelUntil === null || $registration->mayCancelUntil > $now)) {
                    $coming[] = $registration;
                }
            }
            $cursor = $list->nextCursor;
            if ($cursor === null) {
                break;
            }
        }
        usort($coming, static fn (Registration $one, Registration $other): int => [$one->mayCancelUntil === null, $one->mayCancelUntil] <=> [$other->mayCancelUntil === null, $other->mayCancelUntil]);

        return $coming;
    }

    /**
     * Whether a holding is one that recurs for the person now: it has not ended.
     *
     * @param  RecurringItem  $holding  The holding.
     */
    private static function recurs(RecurringItem $holding): bool
    {
        return $holding->state !== RecurringItemState::Ended;
    }
}
