<?php

declare(strict_types=1);

namespace App\Services\Admin\Closures;

use App\ApiClient\AnnouncementWebsiteVisibility;
use App\ApiClient\ApiClient;
use App\ApiClient\CalendarEvent;
use App\ApiClient\ClosureEventAction;
use App\ApiClient\EventState;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Http\Controllers\Admin\Announcements\AnnouncementInput;
use App\Http\Controllers\Admin\Announcements\AnnouncementWords;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\Announcements\AnnouncementTransports;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\Closures\ClosureDraft;
use App\Support\Admin\Closures\ClosureWords;
use App\Support\Admin\Closures\PeriodEvent;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * The three pages that declare a closure (docs/design.md EVT-27), each an ordinary form that sends what
 * the pages before it took as hidden fields: the period, with the reason; the events of the period, each
 * with its choice, and under them the closure's announcement, filled from the period and the reason where
 * nothing was typed yet; and the check before it is done, which carries the idempotency key. Each is
 * drawn in the answer to the form before it, and drawn again, in place, with a refusal: the period's page
 * for a time that cannot be read or a refusal that names the period, the events' page for one that names
 * an event, by its title, or the announcement, and the check for any other. So nothing the pages took is
 * kept in the session, nor put in an address.
 */
final readonly class ClosurePages
{
    /** The form's name, which its refusal names. */
    public const string FORM = 'declareClosure';

    /** What a refusal puts before each field of the announcement it names. */
    public const string ANNOUNCEMENT = 'announcement.';

    /** The announcement's fields the events' page marks itself where a refusal names them. */
    public const array ANNOUNCEMENT_FIELDS = [self::ANNOUNCEMENT.'title', self::ANNOUNCEMENT.'body', self::ANNOUNCEMENT.AnnouncementInput::WEBSITE];

    /**
     * @param  ApiClient  $api  The API, to name an event the period no longer lists.
     * @param  PeriodEvents  $periodEvents  The events of the period.
     * @param  OrganizationTime  $time  Reads the period as typed.
     * @param  RefusalsForPeople  $refusals  Makes a refusal fit to show.
     * @param  Factory  $views  Blade.
     * @param  AdminAnswers  $answers  Whether the person's role reads every event, which the period's events are listed for.
     * @param  AnnouncementTransports  $transports  The transports, for the announcement's ticks.
     * @param  ClosurePermission  $permission  Whether the person may declare it.
     */
    public function __construct(
        private ApiClient $api,
        private PeriodEvents $periodEvents,
        private OrganizationTime $time,
        private RefusalsForPeople $refusals,
        private Factory $views,
        private AdminAnswers $answers,
        private AnnouncementTransports $transports,
        private ClosurePermission $permission,
    ) {}

    /**
     * The period's page.
     *
     * @param  ClosureDraft  $draft  What it shows in its fields.
     * @param  ?ShownRefusal  $refusal  The refusal it shows, or none.
     */
    public function period(ClosureDraft $draft, ?ShownRefusal $refusal = null): Response
    {
        return $this->draw('admin.closures.period', ['draft' => $draft], $refusal);
    }

    /**
     * The events' page, every row set to one choice where a set-all button was pressed, with the
     * announcement's card under the events; the period's page where the period cannot be read or the
     * events cannot be listed. An announcement whose title and body are both empty is filled: its title
     * with the period, its body with the reason, shown to everyone on the website.
     *
     * @param  ClosureDraft  $draft  What the pages took.
     * @param  ?string  $all  The choice every row is set to; null to keep each as sent.
     * @param  ?ShownRefusal  $refusal  The refusal it shows, or none.
     */
    public function events(ClosureDraft $draft, ?string $all = null, ?ShownRefusal $refusal = null): Response
    {
        $events = $this->eventsOf($draft);
        if ($events instanceof ShownRefusal) {
            return $this->period($draft, $events);
        }
        $draft = $draft->onlyFor(array_map(static fn (PeriodEvent $event): string => $event->id(), $events));
        $period = $this->moments($draft);
        if ($draft->announcementEmpty() && is_array($period)) {
            $draft = $draft->withAnnouncement(AnnouncementInput::fresh(ClosureWords::closedTitle($this->time->show($period[0]), $this->time->show($period[1])), $draft->reason, AnnouncementWebsiteVisibility::Everyone));
        }
        if ($all !== null) {
            $draft = $draft->withAll(array_values(array_map(
                static fn (PeriodEvent $event): string => $event->id(),
                array_filter($events, static fn (PeriodEvent $event): bool => $all !== ClosureEventAction::AskInstructor->value || $event->hasInstructor()),
            )), $all);
        }

        $transports = $this->transports->read();

        return $this->draw('admin.closures.events', [
            'draft' => $draft,
            'events' => $events,
            'transports' => is_array($transports) ? $transports : [],
            'transportsRefused' => is_array($transports) ? null : $transports,
        ], $refusal);
    }

    /**
     * The check before the closure is declared; the period's page where the period cannot be read or the
     * events cannot be listed.
     *
     * @param  ClosureDraft  $draft  What the pages took.
     * @param  string  $idempotencyKey  The key its form carries.
     * @param  ?ShownRefusal  $refusal  The refusal it shows, or none.
     */
    public function review(ClosureDraft $draft, string $idempotencyKey, ?ShownRefusal $refusal = null): Response
    {
        $events = $this->eventsOf($draft);
        if ($events instanceof ShownRefusal) {
            return $this->period($draft, $events);
        }
        $draft = $draft->onlyFor(array_map(static fn (PeriodEvent $event): string => $event->id(), $events));
        $canceled = 0;
        $registrations = 0;
        $asked = 0;
        foreach ($events as $event) {
            $choice = $draft->choiceFor($event->id());
            if ($choice === ClosureEventAction::Cancel->value) {
                $canceled++;
                $registrations += $event->registered() ?? 0;
            } elseif ($choice === ClosureEventAction::AskInstructor->value) {
                $asked++;
            }
        }
        $period = $this->moments($draft);

        return $this->draw('admin.closures.review', [
            'draft' => $draft,
            'startsAt' => is_array($period) ? $period[0] : null,
            'endsAt' => is_array($period) ? $period[1] : null,
            'canceled' => $canceled,
            'registrations' => $registrations,
            'asked' => $asked,
            'announcementLines' => AnnouncementWords::confirmLines($draft->announcement, null, $this->time->show(is_array($period) ? $period[1] : null)),
            'declareRefused' => $this->permission->refused(),
            'idempotencyKey' => $idempotencyKey,
        ], $refusal);
    }

    /**
     * The page a refusal of the declaration is shown on: the events' page for one that names an event,
     * which it names by its title, or the announcement, marked on its title, body or website choice and
     * any other field of it said above; the period's page for one that names the period; and the check for
     * any other, whose form keeps its key after a refusal that keeps one ({@see IdempotencyKeys::keepsKey()}).
     *
     * @param  ClosureDraft  $draft  What was sent.
     * @param  list<string>  $sentEventIds  The events sent, in the order sent, which the refusal names by place.
     * @param  ShownRefusal  $refusal  The refusal.
     * @param  string  $idempotencyKey  The key that was sent.
     * @param  string  $newKey  A new key, for a refusal after which the key is not kept.
     */
    public function refused(ClosureDraft $draft, array $sentEventIds, ShownRefusal $refusal, string $idempotencyKey, string $newKey): Response
    {
        $named = [];
        foreach ($refusal->fields as $field => $message) {
            if (preg_match('/^events\.(\d+)\./', $field, $place) === 1) {
                $eventId = $sentEventIds[(int) $place[1]] ?? null;
                $named[$eventId === null ? $field : ClosureDraft::CHOICES.'.'.$eventId] = ($eventId === null ? '' : $this->titleOf($eventId).': ').$message;
            }
        }
        if ($named !== []) {
            return $this->events($draft, null, new ShownRefusal($refusal->code, $refusal->message, $named, $refusal->permission));
        }
        foreach (array_keys($refusal->fields) as $field) {
            if (str_starts_with($field, self::ANNOUNCEMENT)) {
                return $this->events($draft, null, $refusal);
            }
        }
        foreach (ClosureDraft::PERIOD_FIELDS as $field) {
            if ($refusal->concerns($field)) {
                return $this->period($draft, $refusal);
            }
        }

        return $this->review($draft, IdempotencyKeys::keepsKey($refusal->knownCode()) ? $idempotencyKey : $newKey, $refusal);
    }

    /**
     * The period as typed, read where the organization is.
     *
     * @param  ClosureDraft  $draft  What the pages took.
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}|ShownRefusal From and Until, in UTC; a
     *                                                                          refusal on each field that is
     *                                                                          empty or not a date and time.
     */
    public function moments(ClosureDraft $draft): array|ShownRefusal
    {
        $faults = [];
        $moments = [];
        foreach (['startsAt' => $draft->startsAt, 'endsAt' => $draft->endsAt] as $field => $typed) {
            $moment = $this->time->fromField($typed, $field);
            if ($moment instanceof ShownRefusal && $moment->knownCode() === RefusalCode::Unavailable) {
                return $moment;
            }
            if ($moment instanceof \DateTimeImmutable) {
                $moments[] = $moment;
            } else {
                $faults[$field] = 'Give a date and a time.';
            }
        }
        if ($faults !== [] || count($moments) !== 2) {
            return new ShownRefusal(RefusalCode::Malformed->value, 'Give when the closure starts and when it ends.', $faults);
        }

        return [$moments[0], $moments[1]];
    }

    /**
     * The published events of the period.
     *
     * @param  ClosureDraft  $draft  What the pages took.
     * @return list<PeriodEvent>|ShownRefusal The events; the refusal of the period or of the list.
     */
    private function eventsOf(ClosureDraft $draft): array|ShownRefusal
    {
        $period = $this->moments($draft);
        if ($period instanceof ShownRefusal) {
            return $period;
        }
        $unlisted = $this->answers->unlessRoleRefusal(PermissionKey::EventsEventViewAll);
        if ($unlisted !== null) {
            return $unlisted;
        }
        $events = $this->periodEvents->between($period[0], $period[1], [EventState::Published]);

        return $events instanceof Refusal ? $this->refusals->forPerson($events, 'listEvents') : $events;
    }

    /**
     * An event's title, read by its id, for a refusal that names an event the period may no longer list.
     *
     * @param  string  $eventId  The event's id.
     */
    private function titleOf(string $eventId): string
    {
        $event = $this->api->readEvent($eventId);

        return $event instanceof CalendarEvent ? $event->title : 'An event';
    }

    /**
     * One of the pages, with a refusal of its form or none.
     *
     * @param  view-string  $view  The page's view.
     * @param  array<string, mixed>  $data  What it draws.
     * @param  ?ShownRefusal  $refusal  The refusal it shows, or none.
     */
    private function draw(string $view, array $data, ?ShownRefusal $refusal): Response
    {
        return new Response(
            $this->views->make($view, [...$data, 'faults' => new FormFaults(self::FORM, $refusal)])->render(),
            $refusal === null ? 200 : AdminAnswers::statusOf($refusal),
        );
    }
}
