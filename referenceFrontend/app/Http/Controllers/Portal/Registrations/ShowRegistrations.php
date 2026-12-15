<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Registrations;

use App\ApiClient\CalendarFeedUrl;
use App\ApiClient\Registration;
use App\ApiClient\RegistrationList;
use App\ApiClient\RegistrationState;
use App\Http\Controllers\Public\Sessions\Guests;
use App\Http\Controllers\Public\Sessions\MemberSide;
use App\Services\Admin\AdminFeedback;
use App\Services\Portal\PortalPerson;
use App\Services\Sessions\SessionDocumentsToSign;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\Portal\NoShowAppealWords;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /portal/registrations`: the person's page of their registrations (docs/design.md POR-8, EVT-7).
 * First what is coming up, the soonest first, each with when and where, how it stands in plain words,
 * and "Cancel my registration" behind a box that says first what canceling now gives back; a
 * registration whose payment is going through says so and offers no cancel. Then the past and canceled
 * ones, a page at a time, each leading to its session, under the list's bar ({@see RegistrationsList}, ADM-1)
 * with Attendance and Sort, sent by its Apply, then Clear all; an address its reader had to mend is answered
 * with a redirect to the address as mended. Between the two, only where the person stands on a
 * waiting list, the part "Waiting lists" ({@see WaitlistsReader}): each session with its day, their place
 * or the seat offered and until when, and the buttons the session's panel has, which go back to the session's
 * page. Then the card "Your calendar", which makes the
 * address of the person's calendar feed ({@see MakeCalendarFeedUrl}). Every fact comes from the server
 * ({@see RegistrationsReader}); a part the server refused says so in its words, in its place. A
 * registration says what it rests on and what depends on it (CERT-5), as the list it comes from answers
 * it; the cancel box of one coming up then warns of the linked ones it cancels too ({@see LinkedCancels}).
 * A cancel acts in place (public/assets/parts.js), redrawing what is coming up, with its refusal, and the
 * past and canceled ones it joins ({@see self::CANCELED}). A past no-show offers Appeal while its last day
 * to appeal has not passed and no appeal of it is on file, which opens in the modal and redraws the past
 * and canceled ones when it closes ({@see self::EARLIER}); once one is on file, its status says where it
 * stands (EVT-22). A registration not canceled that the server says has a working session pass offers Send a
 * new pass ({@see ReissuePass}), in what is coming up or among the past, as the session's `yours` or the list of
 * every registration answers its `passIssuedAt` (EVT-33); it acts in place as a cancel does, and its row then says the new pass
 * is on its way, or its refusal. Making the calendar's address shows a secret
 * once, so it is a page of its own. For a guardian, a line under the head leads to each child's
 * registrations ({@see ShowChildRegistrations}), as their own record names their children.
 */
final readonly class ShowRegistrations
{
    /** The page's title, which is its entry in the menu. */
    public const string TITLE = 'My registrations';

    /** The parts a cancel redraws: what is coming up, with the refusal of a cancel, and the past and canceled ones, which the registration joins. */
    public const string CANCELED = 'comingList earlierList';

    /** The part Appeal redraws when its modal closes: the past and canceled registrations, which show the no-show. */
    public const string EARLIER = 'earlierList';

    /**
     * @param  RegistrationsReader  $reader  What the person is registered for.
     * @param  LinkedCancels  $linkedCancels  The linked registrations each cancel box warns of.
     * @param  IdempotencyKeys  $keys  The key each cancel box carries.
     * @param  Session  $session  What the last press left.
     * @param  Factory  $views  Blade.
     * @param  WaitlistsReader  $waitlists  The waiting lists the person stands on.
     * @param  ClockInterface  $clock  Now, against each no-show's last day to appeal.
     * @param  AdminFeedback  $feedback  The row a new pass was just sent for.
     * @param  PortalPerson  $person  The children whose registrations the page leads to.
     * @param  SessionDocumentsToSign  $toSign  What the person still has to sign of each registration among the past, with the page that signs it.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     */
    public function __construct(
        private RegistrationsReader $reader,
        private LinkedCancels $linkedCancels,
        private IdempotencyKeys $keys,
        private Session $session,
        private Factory $views,
        private WaitlistsReader $waitlists,
        private ClockInterface $clock,
        private AdminFeedback $feedback,
        private PortalPerson $person,
        private SessionDocumentsToSign $toSign,
        private ListRegistry $lists,
        private ListBars $bars,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filters, the order and the page of every registration in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $list = $this->lists->named(RegistrationsList::ROUTE, RegistrationsList::OPERATION);
        $query = $this->bars->shownOnly($list, ListReader::read($list, $request->query->all()));
        $mended = $this->bars->mended($list, $request->query->all(), $query, null);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }

        return $this->page($request, null, 200);
    }

    /**
     * The page, with the address of the person's calendar feed in its card where one was just made
     * (MakeCalendarFeedUrl).
     *
     * @param  Request  $request  The request, with the page of every registration in its query.
     * @param  ?CalendarFeedUrl  $madeAddress  The address just made, shown this once; null on any other drawing.
     * @param  int  $status  The answer's status.
     */
    public function page(Request $request, ?CalendarFeedUrl $madeAddress, int $status): Response
    {
        $list = $this->lists->named(RegistrationsList::ROUTE, RegistrationsList::OPERATION);
        $query = $this->bars->shownOnly($list, ListReader::read($list, $request->query->all()));
        // Every registration, the waiting lists and the person's record (its children), asked with the coming ones, which need today's day.
        $askedAll = $this->reader->askAll($query->get(ListDeclaration::CURSOR), RegistrationsList::attendanceOf($query), RegistrationsList::sortOf($query));
        $askedWaitlists = $this->waitlists->askStanding();
        $this->person->ask();
        $this->reader->ask();
        $coming = $this->reader->coming();
        $all = $this->reader->all($query->get(ListDeclaration::CURSOR), RegistrationsList::attendanceOf($query), RegistrationsList::sortOf($query), $askedAll);
        $comingIds = is_array($coming) ? array_column($coming, 'registrationId') : [];
        $linked = [];
        foreach (is_array($coming) ? $coming : [] as $row) {
            $linked[$row['registrationId']] = $this->linkedCancels->of($row['registrationId'], $row['linked']);
        }
        $waitlists = $this->waitlists->standing($askedWaitlists);
        $waitlistKeys = [];
        foreach (is_array($waitlists) ? $waitlists : [] as $row) {
            $waitlistKeys[$row['entryId']] = $this->keys->forForm($request, MemberSide::WAITLIST_FORM.' '.$row['entryId']);
        }

        $passKeys = [];
        foreach (is_array($coming) ? $coming : [] as $row) {
            if ($row['passIssued']) {
                $passKeys[$row['registrationId']] = $this->keys->forForm($request, ReissuePass::form($row['registrationId']));
            }
        }
        foreach ($all instanceof RegistrationList ? $all->items : [] as $registration) {
            if ($registration->passIssuedAt !== null && $registration->state !== RegistrationState::Canceled) {
                $passKeys[$registration->id] = $this->keys->forForm($request, ReissuePass::form($registration->id));
            }
        }

        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $appeals = [];
        foreach ($all instanceof RegistrationList ? $all->items : [] as $registration) {
            $appeals[$registration->id] = ['offered' => NoShowAppealWords::offered($registration->noShow, $now), 'status' => NoShowAppealWords::status($registration->noShow)];
        }

        return new Response($this->views->make('portal.registrations.index', [
            'coming' => is_array($coming) ? $coming : [],
            'comingRefused' => is_array($coming) ? null : $coming,
            'earlier' => $all instanceof RegistrationList ? array_values(array_filter($all->items, static fn (Registration $registration): bool => ! in_array($registration->id, $comingIds, true))) : [],
            'nextCursor' => $all instanceof RegistrationList ? $all->nextCursor : null,
            'listPage' => $all instanceof RegistrationList ? $all : null,
            'bar' => $this->bars->bar($list, $query),
            'filtered' => array_diff_key($query->withoutPage(), [ListDeclaration::SORT => true]) !== [],
            'kept' => $query->withoutPage(),
            'earlierRefused' => $all instanceof RegistrationList ? null : $all,
            'faults' => FormFaults::fromSession($this->session),
            'cancelKeys' => array_combine($comingIds, array_map(fn (string $id): string => $this->keys->forForm($request, CancelRegistration::form($id)), $comingIds)),
            'bringing' => $all instanceof RegistrationList ? array_column(array_map(static fn (Registration $registration): array => [$registration->id, Guests::words($registration->guestCount)], $all->items), 1, 0) : [],
            'signs' => $all instanceof RegistrationList ? array_column(array_map(fn (Registration $registration): array => [$registration->id, $this->toSign->ofRegistration($registration, null)], $all->items), 1, 0) : [],
            'madeAddress' => $madeAddress,
            'linked' => $linked,
            'waitlists' => $waitlists,
            'waitlistKeys' => $waitlistKeys,
            'appeals' => $appeals,
            'passKeys' => $passKeys,
            'passSent' => ReissuePass::sentTo($this->feedback),
            'children' => $this->person->children(),
        ])->render(), $status);
    }
}
