<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Home;

use App\ApiClient\ApiPool;
use App\ApiClient\MembershipStatus;
use App\ApiClient\PendingCall;
use App\ApiClient\Person;
use App\ApiClient\PersonAgreement;
use App\ApiClient\PersonAgreementList;
use App\ApiClient\PersonInclude;
use App\ApiClient\Refusal;
use App\ApiClient\Registration;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Announcements\HomeAnnouncements;
use App\Services\Api\RefusalsForPeople;
use App\Services\Calendar\CalendarFeed;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\TeachingSessions;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\MembershipChoices;
use App\Support\Portal\NoShowAppealWords;
use App\Support\Portal\PortalSlots;
use App\Support\Portal\StatusWords;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /portal`: the member's home, made for a phone first (POR-1, POR-6): the calendar at its centre, with
 * the cards beside it on a wide screen, and on a phone what is left to finish first, then the calendar,
 * then the rest.
 *
 * Each card shows what one operation answers. The standing, at the top, is a warning only where the
 * membership's standing asks something of the person or stops it counting (`readPerson`, which carries the
 * memberships not ended, and the standing of one that has ended): none ever, with "Become a member"; lapsed
 * or ended, with "Join again"; canceled, with the day it ends and "Keep membership" (`reactivateMembership`);
 * suspended; the membership's facts are on Billing (POR-19). Announcements, at the top, are the newest
 * current ones, read in one call ({@see HomeAnnouncements}), and not drawn where there is none (MSG-12).
 * The calendar is the sessions the server lists for the person, those for members among them, each with
 * the price the server says they pay (App\Services\Calendar\CalendarFeed). While a block from registering
 * for missed classes holds (`readPerson`'s `registrationBlockedUntil`), a warning at the top of the page
 * names the day it ends and says the classes held stay the person's (EVT-21). To finish holds, first, a
 * warning for a missed class the person has not acknowledged (`readPerson`'s `noShowWarning`), with the
 * way to acknowledge it (`acknowledgeNoShow`), and Appeal, which opens in the modal, while the registration
 * (`readRegistration`) says its last day to appeal has not passed and no appeal of it is on file, and once
 * one is, the appeal's status in its place (EVT-22); an address for messages the person has not confirmed,
 * with the way to send its link again (`sendEmailConfirmationLink`); a role held with no second factor,
 * which every admin signs in with (SEC-2); and an agreement the person is not current in
 * (`listPersonAgreements`), with the way to its signing page, which comes back here; it is not drawn when
 * nothing is left. What you owe is owed, overdue and in credit, as the person's record carries them
 * (`readPerson`), not drawn when all are nothing. Your children is each child the person is a guardian of,
 * leading to the child's page. The other cards are those other parts add through the portal's slots
 * (App\Support\Portal\PortalSlots). The home is the shell every other page is reached from, so it always
 * opens: what the API refused is told in the API's own words in the card it would have filled, and a figure
 * no operation gives is never worked out here. The page asks for its reads at once where they do not depend
 * on each other ({@see ApiPool}), before anything is drawn: the read of who is calling first, alone; then,
 * together, what needs the person's id or nothing, the organization and the payment problem's cases, which
 * the shell asks for every page of the portal (App\Http\Middleware\AskShellReads), the announcements, the
 * session categories and the person's record; then, together, what needs those answers, the calendar's
 * sessions (and the busy times where its view draws them), what the cards read ({@see PortalSlots::readers()}:
 * the card "Yours"' own list among them, for every person), the classes on today of a person who teaches,
 * for Utilities, and the registration of a missed class. What waits on those answers is read in turn as the
 * page is drawn: a list's next page, and the agreements where the record could not carry them. One refused
 * or failed read costs only its own card. Every press acts in place (public/assets/parts.js): Keep
 * membership redraws the standing's warning ({@see self::STANDING}), and Acknowledge, Send the link again,
 * and Appeal and the signing page, which open in the modal, redraw To finish ({@see self::TO_FINISH}), each
 * with its refusal inside it.
 */
final readonly class ShowHome
{
    /** The part Keep membership redraws: the standing's warning, or the refusal of the person's record in its place. */
    public const string STANDING = 'homeStanding';

    /** The part a press of To finish, and the signing page opened from it, redraws: the card, drawn empty where nothing is left to finish. */
    public const string TO_FINISH = 'homeToFinish';

    /** The name of the form that sends the confirming link again, as its refusal names it. */
    public const string EMAIL_LINK_FORM = 'emailLink';

    /** The name of the form that acknowledges the warning for a missed class, as its refusal names it. */
    public const string NO_SHOW_FORM = 'noShowAcknowledgment';

    /** How a day is said: "Friday, December 18", as the server says it. */
    private const string DAY = 'l, F j';

    /**
     * @param  ApiPool  $pool  The request's reads sent together: the task lists and the registration of a missed class among them.
     * @param  PortalPerson  $person  Who is signed in: their record, memberships and agreements.
     * @param  CurrentPerson  $access  Whether the API says the person holds a permission a role gives.
     * @param  RefusalsForPeople  $refusals  A refusal as the page shows it.
     * @param  IdempotencyKeys  $keys  The idempotency key of the form that sends the link again.
     * @param  Session  $session  What the last form left.
     * @param  Factory  $views  Blade.
     * @param  UrlGenerator  $urls  The page's own address.
     * @param  OrganizationTime  $moments  The organization's time zone, in which the day a block ends is told.
     * @param  ClockInterface  $clock  Now, against the last day to appeal a missed class.
     * @param  HomeAnnouncements  $announcements  The Announcements card.
     * @param  PortalSlots  $slots  The cards and banners other parts add, with the readers they draw from.
     * @param  Container  $container  The request's instance of each of those readers.
     * @param  TeachingSessions  $teaching  The classes on today of a person who teaches, for Utilities.
     */
    public function __construct(
        private ApiPool $pool,
        private PortalPerson $person,
        private CurrentPerson $access,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private Session $session,
        private Factory $views,
        private CalendarFeed $calendar,
        private UrlGenerator $urls,
        private OrganizationTime $moments,
        private ClockInterface $clock,
        private HomeAnnouncements $announcements,
        private PortalSlots $slots,
        private Container $container,
        private TeachingSessions $teaching,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the link's form left.
     */
    public function __invoke(Request $request): Response
    {
        // Who is calling, alone and first: every read after it needs it.
        $this->access->token();
        // The page draws the agreements beside the record, so they come with it in one call.
        $this->moments->ask();
        $this->announcements->ask();
        $this->calendar->askCategories();
        $this->person->draws(PersonInclude::Agreements);
        $this->person->ask();
        $this->pool->send();
        $record = $this->person->record();
        $person = $record instanceof Person ? $record : null;
        $admin = $person !== null && $this->access->hasRolePermission();
        $this->calendar->ask($request->query());
        foreach ($this->slots->readers() as $reader) {
            $this->container->make($reader)->ask();
        }
        $this->teaching->ask();
        $registration = $person?->noShowWarning !== null ? $this->pool->readRegistration($person->noShowWarning->registrationId) : null;
        $this->pool->send();

        $memberships = $person !== null ? $this->person->memberships() : null;
        $told = is_array($memberships) ? StatusWords::told($memberships) : null;
        // The record carries the memberships not ended; its standing says whether one has ended or none ever covered them.
        $ended = $told === null && $person?->status === MembershipStatus::Ended;
        $agreements = $person !== null ? $this->person->agreements() : null;

        return new Response($this->views->make('portal.home', [
            'recordRefused' => $record instanceof Refusal ? $this->refusals->forPerson($record, 'readPerson') : null,
            'told' => $told,
            'standing' => is_array($memberships) ? ($ended ? StatusWords::ENDED : StatusWords::sentence($told)) : null,
            'neverMember' => is_array($memberships) && $told === null && ! $ended,
            'lapsedOrEnded' => $ended || MembershipChoices::mayJoinAgain($told),
            'endsOn' => $told !== null && $told->status !== MembershipStatus::Ended ? self::dayInWords($told->endsOn) : null,
            'toKeep' => $told !== null && MembershipChoices::isCanceled($told) ? $told : null,
            'firstTermWaits' => $told !== null && $told->status === MembershipStatus::Pending && MembershipChoices::firstTermWaits($told),
            'blockedUntil' => $person?->registrationBlockedUntil?->setTimezone($this->moments->zone())->format(self::DAY),
            'noShowWarning' => $person?->noShowWarning,
            'noShowMissedOn' => $person?->noShowWarning !== null ? self::dayNamed($person->noShowWarning->endsOn) : null,
            ...$this->appeal($registration),
            'emailToConfirm' => $person !== null && $person->email !== null && $person->emailConfirmed === false ? $person->email : null,
            'secondFactorMissing' => $admin && $person->secondFactorSetUp === false,
            'agreementsDue' => $agreements instanceof PersonAgreementList ? array_values(array_filter($agreements->items, static fn (PersonAgreement $agreement): bool => $agreement->asked && ! $agreement->current)) : [],
            'agreementsRefused' => $agreements instanceof Refusal ? $this->refusals->forPerson($agreements, 'listPersonAgreements') : null,
            'children' => $this->person->children(),
            'faults' => FormFaults::fromSession($this->session),
            'emailLinkKey' => $this->keys->forForm($request, self::EMAIL_LINK_FORM),
            'calendar' => $this->calendar->shown($request->query(), $this->urls->route('portal.home')),
            'announcements' => $this->announcements->shown(),
        ])->render());
    }

    /**
     * Where an appeal of the missed class stands, from its registration: whether Appeal is offered, and
     * the appeal's status in words once one is on file; and its version tag, which Acknowledge sends back. A
     * registration that cannot be read offers nothing and gives no tag.
     *
     * @param  ?PendingCall<Registration>  $asked  The registration of the warning for a missed class; null for no warning.
     * @return array{noShowAppealOffered: bool, noShowAppealStatus: ?string, noShowTag: ?string}
     */
    private function appeal(?PendingCall $asked): array
    {
        $registration = $asked?->answer();
        if ($registration === null || $registration instanceof Refusal) {
            return ['noShowAppealOffered' => false, 'noShowAppealStatus' => null, 'noShowTag' => null];
        }
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());

        return ['noShowAppealOffered' => NoShowAppealWords::offered($registration->noShow, $now), 'noShowAppealStatus' => NoShowAppealWords::status($registration->noShow), 'noShowTag' => $registration->etag];
    }

    /**
     * A day as the API writes it, named as the server names one, with its weekday and no year ("Friday, December 18").
     *
     * @param  string  $day  The day, `Y-m-d`.
     * @return string The API's own text where it is not a day.
     */
    private static function dayNamed(string $day): string
    {
        $read = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);

        return $read instanceof \DateTimeImmutable && $read->format('Y-m-d') === $day ? $read->format(self::DAY) : $day;
    }

    /**
     * A day as the API writes it, in words a member reads: `2030-02-15` reads "15 February 2030".
     *
     * @param  ?string  $day  The day, `Y-m-d`; null for none.
     * @return ?string Null for none; the API's own text where it is not a day.
     */
    private static function dayInWords(?string $day): ?string
    {
        if ($day === null) {
            return null;
        }
        $read = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);

        return $read instanceof \DateTimeImmutable && $read->format('Y-m-d') === $day ? $read->format('j F Y') : $day;
    }
}
