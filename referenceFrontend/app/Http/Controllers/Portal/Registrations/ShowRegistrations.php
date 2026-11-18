<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Registrations;

use App\ApiClient\ApiClient;
use App\ApiClient\CalendarFeedAddress;
use App\ApiClient\Registration;
use App\ApiClient\RegistrationList;
use App\Http\Controllers\Public\Events\Guests;
use App\Support\Admin\FormFaults;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/registrations`: the person's page of their registrations (docs/design.md POR-8, EVT-7).
 * First what is coming up, the soonest first, each with when and where, how it stands in plain words,
 * and "Cancel my registration" behind a box that says first what canceling now gives back; a
 * registration whose payment is going through says so and offers no cancel. Then the past and canceled
 * ones, a page at a time, each leading to its event. Then the card "Your calendar", which makes the
 * address of the person's calendar feed ({@see MakeCalendarFeedAddress}). Every fact comes from the server
 * ({@see RegistrationsReader}); a part the server refused says so in its words, in its place. A
 * registration says what it rests on and what depends on it (CERT-5), from the list of every
 * registration, or, for one coming up and confirmed that this page of the list does not hold, from its
 * own read; its cancel box then warns of the later ones it cancels too ({@see LaterCancels}).
 */
final readonly class ShowRegistrations
{
    /** The page's title, which is its entry in the menu. */
    public const string TITLE = 'My registrations';

    /**
     * @param  RegistrationsReader  $reader  What the person is registered for.
     * @param  ApiClient  $api  The read of a registration coming up that the list's page does not hold.
     * @param  LaterCancels  $later  The later registrations each cancel box warns of.
     * @param  IdempotencyKeys  $keys  The key each cancel box carries.
     * @param  Session  $session  What the last press left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private RegistrationsReader $reader,
        private ApiClient $api,
        private LaterCancels $later,
        private IdempotencyKeys $keys,
        private Session $session,
        private Factory $views,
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
        $read = $all instanceof RegistrationList ? array_column(array_map(static fn (Registration $registration): array => [$registration->id, $registration], $all->items), 1, 0) : [];
        $later = [];
        foreach (is_array($coming) ? $coming : [] as $row) {
            if (! $row['paying'] && ! isset($read[$row['registrationId']])) {
                $one = $this->api->readEventRegistration($row['registrationId']);
                if ($one instanceof Registration) {
                    $read[$row['registrationId']] = $one;
                }
            }
            $later[$row['registrationId']] = $this->later->of($row['registrationId'], isset($read[$row['registrationId']]) ? $read[$row['registrationId']]->heldUp : []);
        }

        return new Response($this->views->make('portal.registrations.index', [
            'coming' => is_array($coming) ? $coming : [],
            'comingRefused' => is_array($coming) ? null : $coming,
            'earlier' => $all instanceof RegistrationList ? array_values(array_filter($all->items, static fn (Registration $registration): bool => ! in_array($registration->id, $comingIds, true))) : [],
            'nextCursor' => $all instanceof RegistrationList ? $all->nextCursor : null,
            'earlierRefused' => $all instanceof RegistrationList ? null : $all,
            'faults' => FormFaults::fromSession($this->session),
            'cancelKey' => $this->keys->forForm($request, CancelRegistration::FORM),
            'bringing' => $all instanceof RegistrationList ? array_column(array_map(static fn (Registration $registration): array => [$registration->id, Guests::words($registration->guestCount)], $all->items), 1, 0) : [],
            'madeAddress' => $madeAddress,
            'read' => $read,
            'later' => $later,
        ])->render(), $status);
    }
}
