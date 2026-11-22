<?php

declare(strict_types=1);

namespace App\Services\Closures;

use App\Contracts\HookAnnouncer;
use App\Enums\Catalogue\HookName;
use App\Enums\Closures\ClosureEventAction;
use App\Enums\Closures\ClosureState;
use App\Enums\Events\EventState;
use App\Jobs\Closures\SendClosureInstructorNotice;
use App\Models\Closures\Closure;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Services\Events\EventBook;
use App\Services\Events\EventDays;
use App\Services\Events\EventInstructors;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\ActedBy;
use App\Support\Api\CursorPager;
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
 * Closures (docs/design.md EVT-27, EVT-8, D107): the one place a closure is declared and lifted, and read.
 *
 * Declaring writes the closure, cancels each event the board marked to cancel by the same cancel an admin's
 * own runs ({@see EventBook::cancel()}), so everyone registered is told and refunded as for any cancel,
 * pushes the notice to the instructors of each event the board asked, and announces `closure.declared`,
 * which tells every member and the shared places, all in one transaction. The events named are locked
 * first, in the order of their row keys, so two declarations at once over one event cancel it once: the
 * second finds it canceled and is refused. An event that cannot be canceled undoes the whole declaration.
 * An event of the period that is not named is not touched. A closure changes no access.
 *
 * Lifting records who lifted it, when and the reopening announcement, and announces `closure.lifted`; one
 * lifted already is answered as it stands, and nobody is told again. No event is restored.
 */
final readonly class ClosureBook
{
    /** How a moment is written in a hook. */
    private const string MOMENT_FORMAT = 'Y-m-d\TH:i:s\Z';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction each change runs in. Its default connection is asked at each call.
     * @param  EventBook  $events  Cancels each event.
     * @param  EventInstructors  $instructors  Who teaches each event asked.
     * @param  EventDays  $days  The moment now.
     * @param  HookAnnouncer  $hooks  Announces each change.
     * @param  Dispatcher  $jobs  Pushes the notices to instructors.
     * @param  CursorPager  $pager  Pages the list.
     * @param  LoggerInterface  $log  The log.
     * @param  KeyColumns  $keyColumns  Writes who declared and lifted it, the integration key's columns once they are there.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private EventBook $events,
        private EventInstructors $instructors,
        private EventDays $days,
        private HookAnnouncer $hooks,
        private Dispatcher $jobs,
        private CursorPager $pager,
        private LoggerInterface $log,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Declare a closure.
     *
     * @param  NewClosure  $new  The closure as sent, its period checked.
     * @param  ActedBy  $by  Who declares it: a person, or an integration key; never the system.
     * @return Closure|Refusal A refusal: `unknownReference` naming `events.N.eventId` for an event that is
     *                         not published, is canceled already or has no meeting in the period;
     *                         `malformed` naming `events.N.action` where an event with no instructor on
     *                         record is to be asked; the refusal of a cancel, `eventEnded`, naming
     *                         `events.N.eventId`, with nothing changed.
     */
    public function declare(NewClosure $new, ActedBy $by): Closure|Refusal
    {
        try {
            return $this->connections->connection()->transaction(function () use ($new, $by): Closure|Refusal {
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
                        return EventBook::unknown("events.{$index}.eventId", 'No published event that is not canceled has that id.');
                    }
                    if (! isset($inPeriod[$event->id])) {
                        return EventBook::unknown("events.{$index}.eventId", 'That event has no meeting in the period.');
                    }
                }
                $asked = array_values(array_filter($new->events, static fn (ClosureEventChoice $choice): bool => $choice->action === ClosureEventAction::AskInstructor));
                $teachers = $asked === [] ? [] : $this->instructors->of(array_map(static fn (ClosureEventChoice $choice): Event => $locked[$choice->eventId], $asked));
                foreach ($new->events as $index => $choice) {
                    if ($choice->action === ClosureEventAction::AskInstructor && ($teachers[$locked[$choice->eventId]->id] ?? []) === []) {
                        return StandardRefusals::malformed(["events.{$index}.action" => 'That event has no instructor on record to ask.'], 'An event with no instructor on record cannot have its instructor asked.');
                    }
                }
                $closure = new Closure([
                    'starts_at' => CarbonImmutable::instance($new->startsAt),
                    'ends_at' => CarbonImmutable::instance($new->endsAt),
                    'reason' => $new->reason,
                    'announcement' => $new->announcement,
                    ...$this->keyColumns->columns($by, 'closures', 'declared'),
                    'lifted_at' => null,
                    ...$this->keyColumns->columns(ActedBy::system(), 'closures', 'lifted'),
                    'reopening_announcement' => null,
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
     * Lift a closure, whatever its period: one lifted already is answered as it stands, with nothing
     * written and nobody told again.
     *
     * @param  Closure  $closure  The closure; it is given the stored values after the change.
     * @param  ActedBy  $by  Who lifts it: a person, or an integration key.
     * @param  string  $announcement  The reopening announcement.
     */
    public function lift(Closure $closure, ActedBy $by, string $announcement): Closure
    {
        return $this->connections->connection()->transaction(function () use ($closure, $by, $announcement): Closure {
            $locked = Closure::query()->whereKey($closure->id)->lockForUpdate()->firstOrFail();
            if ($locked->lifted_at === null) {
                $locked->lifted_at = CarbonImmutable::instance($this->days->now());
                $locked->fill($this->keyColumns->columns($by, 'closures', 'lifted'));
                $locked->reopening_announcement = $announcement;
                $locked->save();
                $this->hooks->announce(HookName::ClosureLifted, $this->about($locked));
                $this->log->info('A closure was lifted', ['closureId' => $locked->public_id]);
            }
            $closure->setRawAttributes($locked->getAttributes(), true);

            return $closure;
        });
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
     * @return Page<Closure>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $paged The pager takes any model's query. */
        $paged = Closure::query()->orderByDesc('id');

        /** @var Page<Closure>|Refusal */
        return $this->pager->page($paged, $page);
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
