<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Registrations;

use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarMeeting;
use App\Http\Controllers\Public\Events\EventPanel;
use App\Services\Admin\OrganizationTime;
use App\Services\Links\LinkApi;
use App\Support\Portal\PortalShell;
use App\Support\SecretFields;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /registrations/pass`: the page the class pass's link opens (docs/design.md EVT-33, EVT-35). The
 * link is `/registrations/pass?event=<eventId>#mhp_…`, and the pass is the part after `#`, which a browser
 * sends to no server: this controller never sees it, and the page draws it as a QR code in the browser
 * (public/assets/pass.js), sending it nowhere. The page asks no sign-in and is the same for anyone.
 *
 * The one thing read here is the query's `event`. Where it is an id, the event is read as anyone may read
 * it (`readEvent`, with no token, the signed-in person's included), and the page draws its title, each
 * meeting's day and time in the organization's time, and where it is held, in the public event page's
 * words ({@see EventPanel}). Where the event is missing, malformed or refused, the page draws the pass
 * with no facts and says the details are in the confirmation email. Where the server says the class was
 * canceled or is over, the page says the pass no longer opens anything and draws neither the code nor
 * Print. Where it says the class moved, the page says the pass works at the new times. The address is a
 * link's landing ({@see SecretFields::LINK_LANDINGS}): it sends no referrer and is never
 * kept as the previous address.
 */
final readonly class ShowRegistrationPass
{
    /** The page's title. */
    public const string TITLE = 'Your class pass';

    /** What the page says where it has no facts of the class. */
    public const string NO_DETAILS = "The class's details are in your confirmation email.";

    /** What the page says above the times of a class that moved. */
    public const string MOVED = 'This class has moved. Your pass works at the new times.';

    /** What the page says of a class that was canceled. */
    public const string CANCELED = 'This class was canceled. This pass no longer opens anything.';

    /** What the page says of a class that is over. */
    public const string OVER = 'This class is over. This pass no longer opens anything.';

    /** What the page says under the code. */
    public const string SHOW_IT = 'Show this at your class and at the door.';

    /** What the page says of a pass that was replaced, which the page cannot know. */
    public const string NEWEST = 'If you asked for a new pass, use the one in the newest email. An older pass no longer works.';

    /** The shape of an event's id, as the routes take one. */
    private const string EVENT_ID = '/^[A-Za-z0-9]{22,64}$/';

    /** How a meeting's day is written. */
    private const string DAY = 'D j F';

    /** How a time of day is written. */
    private const string TIME = 'g:i a';

    /**
     * @param  LinkApi  $links  The API with no token, for the event as anyone reads it.
     * @param  OrganizationTime  $organization  The organization's name and time zone.
     * @param  PortalShell  $shell  The encoder's address.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private LinkApi $links,
        private OrganizationTime $organization,
        private PortalShell $shell,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, for the query's `event`.
     */
    public function __invoke(Request $request): Response
    {
        $eventId = $request->query('event');
        $event = null;
        if (is_string($eventId) && preg_match(self::EVENT_ID, $eventId) === 1) {
            $read = $this->links->client(null)->readEvent($eventId);
            $event = $read instanceof CalendarEvent ? $read : null;
        }
        $ended = match (true) {
            $event?->cancellation !== null => self::CANCELED,
            $event?->over === true => self::OVER,
            default => null,
        };

        return new Response($this->views->make('public.registrations.pass', [
            'event' => $event,
            'meetings' => $event === null ? [] : $this->meetings($event),
            'where' => $event === null ? [] : $this->where($event),
            'moved' => $event?->move !== null && $ended === null,
            'ended' => $ended,
            'encoder' => $this->shell->urlOf(PortalShell::ENCODER),
            'organizationName' => $this->organization->name(),
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }

    /**
     * Each meeting's day and time, in the organization's time, the first first.
     *
     * @param  CalendarEvent  $event  The event.
     * @return list<string>
     */
    private function meetings(CalendarEvent $event): array
    {
        $zone = $this->organization->zone();

        return array_map(static function (CalendarMeeting $meeting) use ($zone): string {
            $starts = $meeting->startsAt->setTimezone($zone);

            return $starts->format(self::DAY).', '.$starts->format(self::TIME).' to '.$meeting->endsAt->setTimezone($zone)->format(self::TIME);
        }, $event->meetings);
    }

    /**
     * Where it is held, in the public event page's words: the area's name and its address, online, or
     * the words of a place elsewhere; nothing where the answer names no place.
     *
     * @param  CalendarEvent  $event  The event.
     * @return list<string>
     */
    private function where(CalendarEvent $event): array
    {
        foreach (EventPanel::of($event, $this->organization->zone())->details as $detail) {
            if ($detail['label'] === 'Location') {
                return is_array($detail['value']) ? $detail['value'] : [$detail['value']];
            }
        }

        return [];
    }
}
