<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Home;

use App\ApiClient\ApiPool;
use App\ApiClient\CurrentToken;
use App\ApiClient\GivenRole;
use App\ApiClient\GivenRoleStatus;
use App\ApiClient\LedgerBalance;
use App\ApiClient\PendingCall;
use App\ApiClient\Person;
use App\ApiClient\PersonAgreement;
use App\ApiClient\PersonAgreementList;
use App\ApiClient\QueueList;
use App\ApiClient\QueueSummary;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\Registration;
use App\ApiClient\Standing;
use App\ApiClient\UnexpectedAnswer;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Announcements\HomeAnnouncements;
use App\Services\Api\RefusalsForPeople;
use App\Services\Calendar\CalendarFeed;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\TeachingClasses;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use App\Support\Portal\MembershipChoices;
use App\Support\Portal\NoShowAppealWords;
use App\Support\Portal\PortalRefusals;
use App\Support\Portal\PortalSlots;
use App\Support\Portal\StandingWords;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * `GET /portal`: the member's home, made for a phone first (docs/design.md section 12, POR-1, POR-6).
 * The calendar stands at its centre, and the cards stand beside it on a wide screen; on a phone the
 * membership and what is left to finish come first, then the calendar, then the rest. Each card shows
 * what one operation answers:
 *
 * - **Your membership:** where it stands in plain words, its plan and the last day paid for, or the day it
 *   ends where it has one (`readPerson`, which carries the memberships not ended, and the standing, plan and
 *   paid-through day of a membership that has ended; a person no membership ever covered is told they have
 *   none), with "Manage membership", which opens Billing, for one that has not ended. One canceled offers "Keep membership"
 *   (`reactivateMembership`); one that lapsed or ended offers "Join again"; with none, "Become a member". The card hands the name and the standing to the portal's own
 *   script, which keeps them on the phone for the offline page (POR-3).
 * - **Announcements:** at the top, the newest current announcements, read in one call
 *   ({@see HomeAnnouncements}); not drawn where there is none (MSG-12).
 * - **The calendar:** the events the server lists for the person, those for members among them, each
 *   with the price the server says they pay (App\Services\Calendar\CalendarFeed).
 * - **A block:** while a block from registering for missed classes holds (`readPerson`'s
 *   `registrationBlockedUntil`), a warning at the top of the page that names the day it ends and says the
 *   classes held stay the person's (EVT-21).
 * - **To finish:** first, a warning for a missed class not yet acknowledged (`readPerson`'s `noShowWarning`),
 *   with the way to acknowledge it (`acknowledgeNoShow`), and Appeal, which opens in the modal, while the
 *   registration (`readEventRegistration`) says its last day to appeal has not passed and no appeal of it
 *   is on file; once one is, the appeal's status in its place (EVT-22); an address for messages not yet confirmed, with the way to send its link again
 *   (`sendEmailConfirmationLink`); a role held with no second factor, which every admin signs in with
 *   (SEC-2); an agreement the person is not
 *   current in (`listPersonAgreements`), with the way to its signing page, which comes back here. Not drawn when nothing is
 *   left.
 * - **What you owe:** owed, overdue and in credit, as the person's record carries them (`readPerson`).
 *   Not drawn when all are nothing.
 * - **Your children:** each child the person is a guardian of, leading to the child's page.
 * - **Admin:** for a person the API says holds a permission a role gives, beyond what their standing
 *   gives, how many of the queues given to a role
 *   they hold have something waiting (`listQueues`), as one link to the admin's home (QUE-1); while their
 *   roles do not count, the second factor that makes them count, with no call.
 * - The cards later packages add (App\Support\Portal\PortalSlots).
 *
 * The home is the shell every other page is reached from, so it always opens: what the API refused is
 * told in the API's own words in the card it would have filled. A figure no operation gives is never
 * worked out here.
 *
 * The page asks for its reads at once where they do not depend on each other ({@see ApiPool}), before
 * anything is drawn. The read of who is calling goes first, alone. Then, together, what needs the person's
 * id or nothing: the organization, the announcements, the event categories and the person's record. Then,
 * together, what needs those answers: the calendar's events (and the busy times where its view draws them),
 * what the banners and cards read ({@see PortalSlots::readers()}: the payment problem's cases, and the
 * card "Yours"' own list where the calendar's address says it cannot hold the person's next events), the
 * classes on today of a person who teaches, for Utilities, the queues of an admin, and the registration of
 * a missed class. What waits on those answers is read in turn as the page is drawn: the card "Yours"' own
 * list where the calendar could have held it and held fewer, a list's next page, and the agreements where
 * the record could not carry them. One refused or failed read costs only its own card.
 *
 * Every press acts in place (public/assets/parts.js): Keep membership redraws the membership's card
 * ({@see self::STANDING}), and Acknowledge, Send the link again, and Appeal and the signing page, which
 * open in the modal, redraw To finish ({@see self::TO_FINISH}), each with its refusal inside it.
 */
final readonly class ShowHome
{
    /** How many queues are read: one page, as large as a list gives, which holds the whole catalogue. */
    public const int QUEUES_READ = 200;

    /** The part Keep membership redraws: the membership's card, or the refusal of the person's record in its place. */
    public const string STANDING = 'homeStanding';

    /** The part a press of To finish, and the signing page opened from it, redraws: the card, drawn empty where nothing is left to finish. */
    public const string TO_FINISH = 'homeToFinish';

    /** The name of the form that sends the confirming link again, as its refusal names it. */
    public const string EMAIL_LINK_FORM = 'emailLink';

    /** The name of the form that acknowledges the warning for a missed class, as its refusal names it. */
    public const string NO_SHOW_FORM = 'noShowAcknowledgment';

    /** The server's words when the person's roles do not count now, as it refuses the queues then. */
    public const string ROLE_LAPSED = 'Verify with your second factor to use this role, or set one up on the security page if you have none.';

    /** How a day is said: "Friday, December 18", as the server says it. */
    private const string DAY = 'l, F j';

    /**
     * @param  ApiPool  $pool  The request's reads sent together: the queues and the registration of a missed class among them.
     * @param  PortalPerson  $person  Who is signed in: their record, memberships, balance and agreements.
     * @param  CurrentPerson  $access  Whether the API says the person holds a permission a role gives.
     * @param  RefusalsForPeople  $refusals  A refusal as the page shows it.
     * @param  IdempotencyKeys  $keys  The idempotency key of the form that sends the link again.
     * @param  Session  $session  What the last form left.
     * @param  LoggerInterface  $log  Where an answer that cannot be read is told.
     * @param  Factory  $views  Blade.
     * @param  CalendarFeed  $calendar  The calendar.
     * @param  UrlGenerator  $urls  The page's own address.
     * @param  OrganizationTime  $moments  The organization's time zone, in which the day a block ends is told.
     * @param  ClockInterface  $clock  Now, against the last day to appeal a missed class.
     * @param  HomeAnnouncements  $announcements  The Announcements card.
     * @param  PortalSlots  $slots  The cards and banners later packages add, with the readers they draw from.
     * @param  Container  $container  The request's instance of each of those readers.
     * @param  TeachingClasses  $teaching  The classes on today of a person who teaches, for Utilities.
     */
    public function __construct(
        private ApiPool $pool,
        private PortalPerson $person,
        private CurrentPerson $access,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private Session $session,
        private LoggerInterface $log,
        private Factory $views,
        private CalendarFeed $calendar,
        private UrlGenerator $urls,
        private OrganizationTime $moments,
        private ClockInterface $clock,
        private HomeAnnouncements $announcements,
        private PortalSlots $slots,
        private Container $container,
        private TeachingClasses $teaching,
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
        // Round 1, what needs the person's id or nothing. The page draws the agreements beside the record,
        // so they come with it in one call.
        $this->moments->ask();
        $this->announcements->ask();
        $this->calendar->askCategories();
        $this->person->drawsAgreements();
        $this->person->ask();
        $this->pool->send();
        // Round 2, what needs round 1's answers.
        $record = $this->person->record();
        $person = $record instanceof Person ? $record : null;
        $admin = $person !== null && $this->access->holdsRolePermission();
        $this->calendar->ask($request->query());
        foreach ($this->slots->readers() as $reader) {
            $this->container->make($reader)->ask();
        }
        $this->teaching->ask();
        $queues = $admin && ! $this->lapsed($person) ? $this->pool->listQueues(null, self::QUEUES_READ) : null;
        $registration = $person?->noShowWarning !== null ? $this->pool->readEventRegistration($person->noShowWarning->registrationId) : null;
        $this->pool->send();

        $memberships = $person !== null ? $this->person->memberships() : null;
        $told = is_array($memberships) ? StandingWords::told($memberships) : null;
        // The record carries the memberships not ended; its standing says whether one has ended or none ever covered them.
        $ended = $told === null && $person?->standing === Standing::Ended;
        $agreements = $person !== null ? $this->person->agreements() : null;
        $balance = $person !== null ? $this->person->balance() : null;

        return new Response($this->views->make('portal.home', [
            'person' => $person,
            'recordRefused' => $record instanceof Refusal ? $this->refusals->forPerson($record, 'readPerson') : null,
            'told' => $told,
            'standing' => is_array($memberships) ? ($ended ? StandingWords::ENDED : StandingWords::sentence($told)) : null,
            'planName' => $told?->plan->name ?? ($ended ? $person->plan?->name : null),
            'neverMember' => is_array($memberships) && $told === null && ! $ended,
            'lapsedOrEnded' => $ended || MembershipChoices::mayJoinAgain($told),
            'paidThrough' => self::dayInWords($told !== null ? $told->paidThrough : ($ended ? $person->paidThrough : null)),
            'endsOn' => $told !== null && $told->standing !== Standing::Ended ? self::dayInWords($told->endsOn) : null,
            'membershipNotEnded' => $told !== null && $told->standing !== Standing::Ended,
            'toKeep' => $told !== null && MembershipChoices::isCanceled($told) ? $told : null,
            'blockedUntil' => $person?->registrationBlockedUntil?->setTimezone($this->moments->zone())->format(self::DAY),
            'noShowWarning' => $person?->noShowWarning,
            'noShowMissedOn' => $person?->noShowWarning !== null ? self::dayNamed($person->noShowWarning->endsOn) : null,
            ...$this->appeal($registration),
            'emailToConfirm' => $person !== null && $person->email !== null && $person->emailConfirmed === false ? $person->email : null,
            'secondFactorMissing' => $admin && $person->secondFactorSetUp === false,
            'agreementsDue' => $agreements instanceof PersonAgreementList ? array_values(array_filter($agreements->items, static fn (PersonAgreement $agreement): bool => ! $agreement->current)) : [],
            'agreementsRefused' => $agreements instanceof Refusal ? $this->refusals->forPerson($agreements, 'listPersonAgreements') : null,
            'balance' => $balance instanceof LedgerBalance && self::owesOrHolds($balance) ? $balance : null,
            'children' => $this->person->children(),
            ...$this->waiting($admin, $queues),
            'faults' => FormFaults::fromSession($this->session),
            'emailLinkKey' => $this->keys->forForm($request, self::EMAIL_LINK_FORM),
            'calendar' => $this->calendar->shown($request->query(), $this->urls->route('portal.home')),
            'announcements' => $this->announcements->shown(),
        ])->render());
    }

    /**
     * How many of the queues given to a role the person holds have something waiting, for a person the
     * API says holds a permission a role gives. A person whose roles give no queue is told that nothing needs
     * attention; any other refusal is told in the API's words in the card.
     *
     * The queues are not asked for where the server could only answer that the second factor is needed
     * ({@see self::lapsed()}): the card tells that in the server's words, with no call.
     *
     * @param  bool  $admin  Whether the API says the person holds a permission a role gives.
     * @param  ?PendingCall<QueueList>  $asked  The queues asked for; null for an admin where they were not, as
     *                                          the server could only answer that the second factor is needed.
     * @return array{waiting: ?int, waitingRefused: ?ShownRefusal} `waiting` is null where the card is not
     *                                                             drawn.
     */
    private function waiting(bool $admin, ?PendingCall $asked): array
    {
        if (! $admin) {
            return ['waiting' => null, 'waitingRefused' => null];
        }
        if ($asked === null) {
            return ['waiting' => 0, 'waitingRefused' => new ShownRefusal(RefusalCode::SecondFactorNeeded->value, self::ROLE_LAPSED)];
        }
        try {
            $queues = $asked->answer();
        } catch (UnexpectedAnswer $failure) {
            $this->log->warning('The person\'s queues could not be read', ['reason' => $failure->getMessage()]);
            $queues = PortalRefusals::unreadable();
        }
        if (! $queues instanceof Refusal) {
            return ['waiting' => count(array_filter($queues->items, static fn (QueueSummary $queue): bool => $queue->count > 0)), 'waitingRefused' => null];
        }
        $shown = $this->refusals->forPerson($queues, 'listQueues');

        return ['waiting' => 0, 'waitingRefused' => $queues->error->code === RefusalCode::PermissionMissing->value ? null : $shown];
    }

    /**
     * Whether the server could only refuse the queues because the second factor is needed: the read of who
     * is calling says the person's roles do not count now, and their own record says they hold a role
     * that counts with no limit, whose holder the server answers so whatever the queues are. Where the
     * record carries no roles, or every role is held within a limit, the server is asked.
     *
     * @param  ?Person  $person  The person's own record; null where it could not be read.
     */
    private function lapsed(?Person $person): bool
    {
        $token = $this->access->token();
        if (! $token instanceof CurrentToken || $token->rolePowersLive || $person?->roles === null) {
            return false;
        }

        return array_any($person->roles, static fn (GivenRole $role): bool => $role->limit === null && $role->status === GivenRoleStatus::Counting);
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
     * Whether a balance has anything in it to tell: something owed, overdue or in credit.
     *
     * @param  LedgerBalance  $balance  The balance.
     */
    private static function owesOrHolds(LedgerBalance $balance): bool
    {
        return $balance->owed->amount !== 0 || $balance->overdue->amount !== 0 || $balance->inCredit->amount !== 0;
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
