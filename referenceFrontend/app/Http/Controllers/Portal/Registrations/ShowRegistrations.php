<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Registrations;

use App\ApiClient\CalendarFeedAddress;
use App\ApiClient\Registration;
use App\ApiClient\RegistrationList;
use App\ApiClient\RegistrationState;
use App\Http\Controllers\Public\Events\Guests;
use App\Http\Controllers\Public\Events\MemberSide;
use App\Services\Admin\AdminFeedback;
use App\Services\Events\EventToSign;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormFaults;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\NoShowAppealWords;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /portal/registrations`: the person's page of their registrations (docs/design.md POR-8, EVT-7).
 * First what is coming up, the soonest first, each with when and where, how it stands in plain words,
 * and "Cancel my registration" behind a box that says first what canceling now gives back; a
 * registration whose payment is going through says so and offers no cancel. Then the past and canceled
 * ones, a page at a time, each leading to its event. Between the two, only where the person stands on a
 * waiting list, the part "Waiting lists" ({@see WaitlistsReader}): each event with its day, their place
 * or the seat offered and until when, and the buttons the event's panel has, which go back to the event's
 * page. Then the card "Your calendar", which makes the
 * address of the person's calendar feed ({@see MakeCalendarFeedAddress}). Every fact comes from the server
 * ({@see RegistrationsReader}); a part the server refused says so in its words, in its place. A
 * registration says what it rests on and what depends on it (CERT-5), as the list it comes from answers
 * it; the cancel box of one coming up then warns of the later ones it cancels too ({@see LaterCancels}).
 * A cancel acts in place (public/assets/parts.js), redrawing what is coming up, with its refusal, and the
 * past and canceled ones it joins ({@see self::CANCELED}). A past no-show offers Appeal while its last day
 * to appeal has not passed and no appeal of it is on file, which opens in the modal and redraws the past
 * and canceled ones when it closes ({@see self::EARLIER}); once one is on file, its status says where it
 * stands (EVT-22). A registration not canceled that the server says has a working class pass offers Send a
 * new pass ({@see ReissuePass}), in what is coming up or among the past, as the list of every registration
 * answers its `passIssuedAt` (EVT-33); it acts in place as a cancel does, and its row then says the new pass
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
     * @param  LaterCancels  $later  The later registrations each cancel box warns of.
     * @param  IdempotencyKeys  $keys  The key each cancel box carries.
     * @param  Session  $session  What the last press left.
     * @param  Factory  $views  Blade.
     * @param  WaitlistsReader  $waitlists  The waiting lists the person stands on.
     * @param  ClockInterface  $clock  Now, against each no-show's last day to appeal.
     * @param  AdminFeedback  $feedback  The row a new pass was just sent for.
     * @param  PortalPerson  $person  The children whose registrations the page leads to.
     * @param  EventToSign  $toSign  What the person still has to sign of each registration among the past, with the page that signs it.
     */
    public function __construct(
        private RegistrationsReader $reader,
        private LaterCancels $later,
        private IdempotencyKeys $keys,
        private Session $session,
        private Factory $views,
        private WaitlistsReader $waitlists,
        private ClockInterface $clock,
        private AdminFeedback $feedback,
        private PortalPerson $person,
        private EventToSign $toSign,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the page of every registration in its query.
     */
    public function __invoke(Request $request): Response
    {
        return $this->page($request, null, 200);
    }

    /**
     * The page, with the address of the person's calendar feed in its card where one was just made
     * (MakeCalendarFeedAddress).
     *
     * @param  Request  $request  The request, with the page of every registration in its query.
     * @param  ?CalendarFeedAddress  $madeAddress  The address just made, shown this once; null on any other drawing.
     * @param  int  $status  The answer's status.
     */
    public function page(Request $request, ?CalendarFeedAddress $madeAddress, int $status): Response
    {
        $coming = $this->reader->coming();
        $all = $this->reader->all(FormInput::query($request, 'cursor'));
        $comingIds = is_array($coming) ? array_column($coming, 'registrationId') : [];
        $later = [];
        foreach (is_array($coming) ? $coming : [] as $row) {
            $later[$row['registrationId']] = $this->later->of($row['registrationId'], $row['heldUp']);
        }
        $waitlists = $this->waitlists->standing();
        $waitlistKeys = [];
        foreach (is_array($waitlists) ? $waitlists : [] as $row) {
            $waitlistKeys[$row['entryId']] = $this->keys->forForm($request, MemberSide::WAITLIST_FORM.' '.$row['entryId']);
        }

        $passKeys = [];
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
            'earlierRefused' => $all instanceof RegistrationList ? null : $all,
            'faults' => FormFaults::fromSession($this->session),
            'cancelKeys' => array_combine($comingIds, array_map(fn (string $id): string => $this->keys->forForm($request, CancelRegistration::form($id)), $comingIds)),
            'bringing' => $all instanceof RegistrationList ? array_column(array_map(static fn (Registration $registration): array => [$registration->id, Guests::words($registration->guestCount)], $all->items), 1, 0) : [],
            'signs' => $all instanceof RegistrationList ? array_column(array_map(fn (Registration $registration): array => [$registration->id, $this->toSign->ofRegistration($registration, null)], $all->items), 1, 0) : [],
            'madeAddress' => $madeAddress,
            'later' => $later,
            'waitlists' => $waitlists,
            'waitlistKeys' => $waitlistKeys,
            'appeals' => $appeals,
            'passKeys' => $passKeys,
            'passSent' => ReissuePass::sentTo($this->feedback),
            'children' => $this->person->children(),
        ])->render(), $status);
    }
}
