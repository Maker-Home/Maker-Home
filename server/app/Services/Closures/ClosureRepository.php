<?php

declare(strict_types=1);

namespace App\Services\Closures;

use App\Contracts\HookAnnouncer;
use App\Enums\Announcements\AnnouncementStatus;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Closures\ClosureEventAction;
use App\Enums\Closures\ClosureState;
use App\Enums\Events\EventState;
use App\Jobs\Closures\SendClosureInstructorNotice;
use App\Models\Announcements\Announcement;
use App\Models\Broadcasts\Broadcast;
use App\Models\Closures\Closure;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Services\Announcements\AnnouncementRepository;
use App\Services\Events\EventDays;
use App\Services\Events\EventInstructors;
use App\Services\Events\EventRepository;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\ActedBy;
use App\Support\Announcements\AnnouncementWriting;
use App\Support\Announcements\CheckedAnnouncement;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Closures\ClosureEventChoice;
use App\Support\Closures\NewClosure;
use App\Support\Closures\RefusedClosure;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Log\LoggerInterface;

/**
 * Closures (docs/design.md EVT-27, EVT-8, MSG-12, D107): the one place a closure is declared and lifted, and
 * read.
 *
 * Declaring checks the closure's announcement first, before any event is locked, since the transports are
 * asked over the network ({@see AnnouncementRepository::check()}). Called through the API, the layer's own
 * transaction is already open then; called directly, none is. Then, in one transaction, it locks the events
 * named, cancels each event the board marked to cancel by the same cancel an admin's own runs
 * ({@see EventRepository::cancel()}), so everyone registered is told and refunded as for any cancel, writes the
 * announcement ({@see AnnouncementRepository::write()}) from now until the closure's end, with its broadcast ordered
 * where it is sent anywhere, writes the closure with it, pushes the notice to the instructors of each event
 * the board asked, and announces `closure.declared`. The events named are locked first, a run's first event
 * first and then the events in the order of their row keys, so two declarations at once over one event
 * cancel it once: the second finds it canceled and is refused; then what the announcement's write takes, in
 * the announcements' own order. An event that cannot be canceled, or an announcement that cannot be
 * written, undoes the whole declaration. Nothing is sent before the commit: the announcement's broadcast and its
 * pinned destinations are acted on afterwards by their own jobs. An event of the period that is not named is
 * not touched. A closure changes no access, and tells no member by a message of its own: its announcement
 * does.
 *
 * Lifting checks the reopening announcement in the same way, before the closure's announcement is locked;
 * through the API the layer's transaction is open then and holds the closure's row, locked by its version
 * tag. Then, in one transaction, it ends the closure's announcement where it has not ended, writes the
 * reopening announcement, records who lifted it and when, and announces `closure.lifted`. One lifted already is answered as it stands, with nothing
 * retired or posted. No event is restored.
 */
final readonly class ClosureRepository
{
    /** How a moment is written in a hook. */
    private const string MOMENT_FORMAT = 'Y-m-d\TH:i:s\Z';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction each change runs in. Its default connection is asked at each call.
     * @param  EventRepository  $events  Cancels each event.
     * @param  EventInstructors  $instructors  Who teaches each event asked.
     * @param  EventDays  $days  The moment now.
     * @param  HookAnnouncer  $hooks  Announces each change.
     * @param  Dispatcher  $jobs  Pushes the notices to instructors.
     * @param  CursorPager  $pager  Pages the list.
     * @param  LoggerInterface  $log  The log.
     * @param  KeyColumns  $keyColumns  Writes who declared and lifted it, the integration key's columns once they are there.
     * @param  AnnouncementRepository  $announcements  Checks, writes and retires its announcements.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private EventRepository $events,
        private EventInstructors $instructors,
        private EventDays $days,
        private HookAnnouncer $hooks,
        private Dispatcher $jobs,
        private CursorPager $pager,
        private LoggerInterface $log,
        private KeyColumns $keyColumns,
        private AnnouncementRepository $announcements,
    ) {}

    /**
     * Declare a closure, with its announcement.
     *
     * @param  NewClosure  $new  The closure as sent, its period checked.
     * @param  ActedBy  $by  Who declares it: a person, or an integration key; never the system.
     * @param  \Closure(Broadcast): ?Refusal  $allowed  Why the declarer may not send the announcement's broadcast, given locked; null where they may.
     * @return Closure|Refusal A refusal: `unknownReference` naming `events.N.eventId` for an event that is
     *                         not published, is canceled already or has no meeting in the period;
     *                         `invalidArgument` naming `events.N.action` where an event with no instructor on
     *                         record is to be asked; the refusal of a cancel, `eventEnded`, naming
     *                         `events.N.eventId`; and the announcement's refusals
     *                         ({@see AnnouncementRepository::check()}, {@see AnnouncementRepository::write()}), each
     *                         field of the announcement it names under `announcement.`; with nothing
     *                         changed.
     */
    public function declare(NewClosure $new, ActedBy $by, \Closure $allowed): Closure|Refusal
    {
        $checked = $this->announcements->check($new->announcement);
        if ($checked instanceof Refusal) {
            return self::underAnnouncement($checked);
        }
        try {
            return $this->connections->connection()->transaction(function () use ($new, $by, $allowed, $checked): Closure|Refusal {
                $named = array_map(static fn (ClosureEventChoice $choice): string => $choice->eventId, $new->events);
                // The events named are locked in the order of a run, the order every write that takes two
                // events of one run keeps, so that a closure never waits on such a write reversed: the first
                // event of each run named, lower key first, in one statement, then the events named.
                if ($named !== []) {
                    Event::query()->whereIn('id', Event::query()->toBase()->whereIn('public_id', $named)->selectRaw('coalesce(first_of_run_event_id, id)'))
                        ->orderBy('id')->lockForUpdate()->pluck('id');
                }
                $locked = [];
                foreach ($named === [] ? [] : Event::query()->whereIn('public_id', $named)->orderBy('id')->lockForUpdate()->get()->all() as $event) {
                    $locked[$event->public_id] = $event;
                }
                $keys = array_map(static fn (Event $event): int => $event->id, array_values($locked));
                $inPeriod = $keys === [] ? [] : array_flip(array_map(intval(...), EventMeeting::query()->whereIn('event_id', $keys)
                    ->where('starts_at', '<', CarbonImmutable::instance($new->endsAt))
                    ->where('ends_at', '>', CarbonImmutable::instance($new->startsAt))
                    ->distinct()->pluck('event_id')->all()));
                foreach ($new->events as $index => $choice) {
                    $event = $locked[$choice->eventId] ?? null;
                    if ($event === null || $event->state() !== EventState::Published) {
                        return EventRepository::unknown("events.{$index}.eventId", 'No published event that is not canceled has that id.');
                    }
                    if (! isset($inPeriod[$event->id])) {
                        return EventRepository::unknown("events.{$index}.eventId", 'That event has no meeting in the period.');
                    }
                }
                $asked = array_values(array_filter($new->events, static fn (ClosureEventChoice $choice): bool => $choice->action === ClosureEventAction::AskInstructor));
                $teachers = $asked === [] ? [] : $this->instructors->of(array_map(static fn (ClosureEventChoice $choice): Event => $locked[$choice->eventId], $asked));
                foreach ($new->events as $index => $choice) {
                    if ($choice->action === ClosureEventAction::AskInstructor && ($teachers[$locked[$choice->eventId]->id] ?? []) === []) {
                        return StandardRefusals::invalidArgument(["events.{$index}.action" => 'That event has no instructor on record to ask.'], 'An event with no instructor on record cannot have its instructor asked.');
                    }
                }
                $announcement = $this->writeAnnouncement($checked, $by, $allowed);
                $closure = new Closure([
                    'starts_at' => CarbonImmutable::instance($new->startsAt),
                    'ends_at' => CarbonImmutable::instance($new->endsAt),
                    'reason' => $new->reason,
                    'announcement_id' => $announcement->id,
                    ...$this->keyColumns->columns($by, 'closures', 'declared'),
                    'lifted_at' => null,
                    ...$this->keyColumns->columns(ActedBy::system(), 'closures', 'lifted'),
                    'reopening_announcement_id' => null,
                ]);
                $closure->save();
                foreach ($new->events as $index => $choice) {
                    $event = $locked[$choice->eventId];
                    if ($choice->action === ClosureEventAction::Cancel) {
                        $canceled = $this->events->cancel($event, $new->reason);
                        if ($canceled instanceof Refusal) {
                            throw new RefusedClosure(new Refusal($canceled->code, $canceled->message, $canceled->devMessage, ["events.{$index}.eventId" => $canceled->message]));
                        }
                    } else {
                        $this->jobs->dispatch(new SendClosureInstructorNotice($closure->public_id, $event->public_id));
                    }
                }
                $this->hooks->announce(HookName::ClosureDeclared, $this->about($closure));
                $this->log->info('A closure was declared', ['closureId' => $closure->public_id, 'canceled' => count($new->events) - count($asked), 'asked' => count($asked)]);

                return $closure;
            });
        } catch (RefusedClosure $refused) {
            return $refused->refusal;
        }
    }

    /**
     * Lift a closure, whatever its period: its announcement ended where it has not, and the reopening
     * announcement posted. One lifted already is answered as it stands, with nothing retired or posted.
     *
     * @param  Closure  $closure  The closure; it is given the stored values after the change.
     * @param  ActedBy  $by  Who lifts it: a person, or an integration key.
     * @param  AnnouncementWriting  $reopening  The reopening announcement.
     * @param  \Closure(Broadcast): ?Refusal  $allowed  Why the lifter may not send the reopening announcement's broadcast, given locked; null where they may.
     * @return Closure|Refusal A refusal: the reopening announcement's
     *                         ({@see AnnouncementRepository::check()}, {@see AnnouncementRepository::write()}), each
     *                         field of the announcement it names under `announcement.`, with nothing
     *                         changed.
     */
    public function lift(Closure $closure, ActedBy $by, AnnouncementWriting $reopening, \Closure $allowed): Closure|Refusal
    {
        $checked = $this->announcements->check($reopening);
        if ($checked instanceof Refusal) {
            return self::underAnnouncement($checked);
        }
        try {
            return $this->connections->connection()->transaction(function () use ($closure, $by, $checked, $allowed): Closure {
                // The closure first, then its announcement and that announcement's broadcast, which the retire locks in that order.
                $locked = Closure::query()->whereKey($closure->id)->lockForUpdate()->firstOrFail();
                if ($locked->lifted_at === null) {
                    $now = CarbonImmutable::instance($this->days->now());
                    $announcement = Announcement::query()->whereKey($locked->announcement_id)->firstOrFail();
                    if ($announcement->status($now) !== AnnouncementStatus::Ended) {
                        $this->announcements->retire($announcement);
                    }
                    $posted = $this->writeAnnouncement($checked, $by, $allowed);
                    $locked->lifted_at = $now;
                    $locked->fill($this->keyColumns->columns($by, 'closures', 'lifted'));
                    $locked->reopening_announcement_id = $posted->id;
                    $locked->save();
                    $this->hooks->announce(HookName::ClosureLifted, $this->about($locked));
                    $this->log->info('A closure was lifted', ['closureId' => $locked->public_id]);
                }
                $closure->setRawAttributes($locked->getAttributes(), true);

                return $closure;
            });
        } catch (RefusedClosure $refused) {
            return $refused->refusal;
        }
    }

    /**
     * A closure by its public id; null for one not on record.
     *
     * @param  string  $publicId  The id.
     */
    public function find(string $publicId): ?Closure
    {
        return Closure::query()->where('public_id', $publicId)->first();
    }

    /**
     * One page of closures, newest first.
     *
     * @param  PageRequest  $page  The page.
     * @return Page<Closure>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $paged The pager takes any model's query. */
        $paged = $this->listQuery();

        /** @var Page<Closure>|Refusal */
        return $this->pager->page($paged, $page);
    }

    /**
     * A closure's neighbors in the list of closures, read from the same query as a page of it
     * ({@see self::page()}): the closures on either side of it, its place and the total.
     *
     * @param  Closure  $closure  The closure.
     * @return Neighbors<Closure>
     */
    public function neighbors(Closure $closure): Neighbors
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->listQuery();

        /** @var Neighbors<Closure> */
        return $this->pager->neighbors($query, $closure);
    }

    /**
     * Where a closure stands now, worked out (P6): lifted once lifted; otherwise ended once its period has
     * passed; otherwise declared.
     *
     * @param  Closure  $closure  The closure.
     */
    public function stateOf(Closure $closure): ClosureState
    {
        return match (true) {
            $closure->lifted_at !== null => ClosureState::Lifted,
            $closure->ends_at->lessThanOrEqualTo(CarbonImmutable::instance($this->days->now())) => ClosureState::Ended,
            default => ClosureState::Declared,
        };
    }

    /**
     * The list of closures, as a page of it and a closure's neighbors both read it: every closure, lifted and
     * ended ones included, the newest first by row key, which holds no null and makes the order total.
     *
     * @return Builder<Closure>
     */
    private function listQuery(): Builder
    {
        return Closure::query()->orderByDesc('id');
    }

    /**
     * Write a closure's announcement, checked, inside the closure's transaction.
     *
     * @param  CheckedAnnouncement  $checked  The announcement, checked.
     * @param  ActedBy  $by  Who posts it.
     * @param  \Closure(Broadcast): ?Refusal  $allowed  Why they may not send its broadcast, given locked; null where they may.
     *
     * @throws RefusedClosure When the announcement is refused, its fields named under `announcement.`, so the whole closure's change is undone.
     */
    private function writeAnnouncement(CheckedAnnouncement $checked, ActedBy $by, \Closure $allowed): Announcement
    {
        $written = $this->announcements->write($checked, $by, $allowed);
        if ($written instanceof Refusal) {
            throw new RefusedClosure(self::underAnnouncement($written));
        }

        return $written;
    }

    /**
     * A refusal of the announcements part as the closure's caller is answered it: where it names fields of
     * the input (`invalidArgument`, `unknownReference`, `unavailable`), each is named under `announcement.`, the
     * object the caller sent them in; any other is answered as it is.
     *
     * @param  Refusal  $refusal  The announcements part's refusal.
     */
    private static function underAnnouncement(Refusal $refusal): Refusal
    {
        if (! in_array($refusal->code, [RefusalCode::InvalidArgument, RefusalCode::UnknownReference, RefusalCode::Unavailable], true) || $refusal->fields === []) {
            return $refusal;
        }
        $fields = [];
        foreach ($refusal->fields as $field => $words) {
            $fields['announcement.'.$field] = $words;
        }

        return new Refusal($refusal->code, $refusal->message, $refusal->devMessage, $fields);
    }

    /**
     * What a hook of a closure carries: its id and its period.
     *
     * @param  Closure  $closure  The closure.
     * @return array<string, string>
     */
    private function about(Closure $closure): array
    {
        return [
            'closureId' => $closure->public_id,
            'startsAt' => $closure->starts_at->utc()->format(self::MOMENT_FORMAT),
            'endsAt' => $closure->ends_at->utc()->format(self::MOMENT_FORMAT),
        ];
    }
}
