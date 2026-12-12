<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\Authorizer;
use App\Contracts\People\GuardianshipRepository;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Resources\Events\EventLink as EventLinkAnswer;
use App\Models\Events\Event;
use App\Models\Events\EventInstructor;
use App\Models\Events\EventLink;
use App\Models\People\Person;
use App\Services\Registrations\RegistrationReader;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Events\EventLinkInput;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The links an event lists of its own (docs/design.md EVT-11, EVT-15, CNT-1): the one writer and reader of
 * {@see EventLink} rows, and the one place that says who is given them.
 *
 * An event lists twenty links at most, each a title and a web address, set whole. Whoever manages events sets
 * them, and so does an instructor of the event, for that event alone, while their powers over it last, under
 * `events.eventText.edit`; each event's setting asks that permission of the event itself, so a range of a run is
 * set only where the caller may set every event of it. A canceled event's links stay and are set no more. A
 * setting that changes nothing writes nothing, each row written is in the audit trail, and nothing is announced.
 * A repeat takes the links of the event it copies ({@see carryToRepeats()}); an event started from another takes
 * none, as it takes no instructors; and the links stay when the instructors change, since they are the class's.
 *
 * Who is given them is CNT-1's rule for the people of a class, for one event: a person whose registration for it
 * is confirmed and not canceled, the guardian on record of such a person under 18, the people named to teach it,
 * and a caller who reads every event; once it is canceled, the last alone. Nobody else is, a visitor, a member
 * not registered and every caller with no person among them. Nothing fetches an address.
 */
final readonly class EventLinks
{
    /** The most links one event lists. */
    public const int MOST = 20;

    /** What a person reads where the event named is one they may not set the links of. */
    public const string NOT_TAUGHT = 'You can\'t change the links of a class you don\'t teach.';

    /** What a person reads where another event of a range is one they may not set the links of. */
    public const string NOT_EVERY_ONE_TAUGHT = 'You don\'t teach every class of this run. Choose This event.';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a setting runs in. Its default connection is asked at each call.
     * @param  Authorizer  $permissions  Whether the caller may set each event's links.
     * @param  EventAudiences  $audiences  Whether the caller reads every event.
     * @param  PersonRepository  $people  The person signed in.
     * @param  GuardianshipRepository  $guardianships  The children under 18 of the person signed in.
     * @param  RegistrationReader  $registrations  Which events the person, or a child of theirs, is registered for.
     * @param  EventDays  $days  The moment now.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private Authorizer $permissions,
        private EventAudiences $audiences,
        private PersonRepository $people,
        private GuardianshipRepository $guardianships,
        private RegistrationReader $registrations,
        private EventDays $days,
    ) {}

    /**
     * Set an event's links whole for a caller, who must be allowed to set this event's links: the permission is
     * asked of the event as it stands under its lock, and then the links are set as {@see set()} sets them.
     *
     * @param  Caller  $caller  Who sets them.
     * @param  Event  $event  The event.
     * @param  list<EventLinkInput>  $links  Its links from now, in order, twenty at most.
     * @param  bool  $named  Whether it is the event the call names, rather than another of its range, for the words of a refusal.
     * @return true|Refusal A refusal: `permissionMissing` where the caller may not set this event's links; else
     *                      as {@see set()} refuses.
     */
    public function setBy(Caller $caller, Event $event, array $links, bool $named): true|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($caller, $event, $links, $named): true|Refusal {
            $locked = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            if ($this->permissions->checkRecord($caller, [Permission::EventsEventTextEdit, Permission::EventsEventTextMineEdit], $locked) !== true) {
                return new Refusal(
                    RefusalCode::PermissionMissing,
                    $named ? self::NOT_TAUGHT : self::NOT_EVERY_ONE_TAUGHT,
                    'Setting an event\'s links asks the permission '.Permission::EventsEventTextEdit->value.' of each event set.',
                    permission: Permission::EventsEventTextEdit,
                );
            }

            return $this->set($locked, $links);
        });
    }

    /**
     * Set an event's links whole, in the order sent, under the event's lock: each place kept that is the same,
     * each changed one written over, those past the list removed and the new ones added. It asks no permission:
     * a caller's setting goes through {@see setBy()}.
     *
     * @param  Event  $event  The event.
     * @param  list<EventLinkInput>  $links  Its links from now, in order, twenty at most.
     * @return true|Refusal A refusal: `eventCanceled` for a canceled event; `invalidArgument` naming `links` for more
     *                      than twenty.
     */
    public function set(Event $event, array $links): true|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($event, $links): true|Refusal {
            $locked = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            if ($locked->canceled_at !== null) {
                return EventRepository::canceled();
            }
            if (count($links) > self::MOST) {
                return StandardRefusals::invalidArgument(['links' => 'An event lists '.self::MOST.' links at most.']);
            }
            $rows = [];
            foreach (EventLink::query()->where('event_id', $locked->id)->orderBy('position')->get()->all() as $row) {
                $rows[$row->position] = $row;
            }
            foreach ($links as $position => $link) {
                $row = $rows[$position] ?? new EventLink(['event_id' => $locked->id, 'position' => $position]);
                unset($rows[$position]);
                if ($row->exists && $row->title === $link->title && $row->address === $link->address) {
                    continue;
                }
                $row->title = $link->title;
                $row->address = $link->address;
                $row->save();
            }
            foreach ($rows as $row) {
                $row->delete();
            }

            return true;
        });
    }

    /**
     * Give each event just made the links of the event it copies, in the open transaction: for the repeats of
     * an event, a run's own events alone. Each row is in the audit trail.
     *
     * @param  Event  $source  The event copied.
     * @param  list<Event>  $made  The events made, none with a link yet.
     *
     * @throws \LogicException When no transaction is open.
     */
    public function carryToRepeats(Event $source, array $made): void
    {
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('Links are carried to new events inside a transaction.');
        }
        $links = EventLink::query()->where('event_id', $source->id)->orderBy('position')->get()->all();
        foreach ($made as $event) {
            foreach ($links as $link) {
                (new EventLink(['event_id' => $event->id, 'position' => $link->position, 'title' => $link->title, 'address' => $link->address]))->save();
            }
        }
    }

    /**
     * The links of each of some events, in their order, read in one statement for all of them.
     *
     * @param  list<int>  $eventKeys  The events' row keys.
     * @return array<int, list<EventLinkAnswer>> By the events' row keys; an event with none is left out.
     */
    public function of(array $eventKeys): array
    {
        if ($eventKeys === []) {
            return [];
        }
        $links = [];
        foreach (EventLink::query()->whereIn('event_id', $eventKeys)->orderBy('event_id')->orderBy('position')->get()->all() as $row) {
            $links[$row->event_id][] = new EventLinkAnswer($row->title, $row->address);
        }

        return $links;
    }

    /**
     * Of some events, those whose links the caller is given, in a fixed number of statements for all of them:
     * every one to a caller who reads every event; to a person signed in, each not canceled that they or a child
     * of theirs under 18 is registered for now, or that names them to teach it; none to anybody else.
     *
     * @param  Caller  $caller  Who reads them.
     * @param  list<Event>  $events  The events.
     * @param  ?bool  $everyEvent  Whether the caller reads every event, where the read has asked it already; null to ask it here.
     * @param  ?Person  $signedIn  The person signed in, where the read has found them already; null to find them here.
     * @return list<int> The row keys of those given.
     */
    public function givenTo(Caller $caller, array $events, ?bool $everyEvent = null, ?Person $signedIn = null): array
    {
        if ($events === [] || $caller->isNobody()) {
            return [];
        }
        if ($everyEvent ?? $this->audiences->readsEveryEvent($caller)) {
            return array_map(static fn (Event $event): int => $event->id, $events);
        }
        $personId = $caller->signedInPersonId();
        $person = $personId === null ? null : ($signedIn !== null && $signedIn->public_id === $personId->value ? $signedIn : $this->people->find($personId->value));
        $live = array_values(array_map(static fn (Event $event): int => $event->id, array_filter($events, static fn (Event $event): bool => $event->canceled_at === null)));
        if (! $person instanceof Person || $live === []) {
            return [];
        }
        $registrants = [$person->id, ...array_map(static fn (Person $child): int => $child->id, $this->guardianships->getChildren($person))];
        $named = array_values(array_map(intval(...), EventInstructor::query()->where('person_id', $person->id)->whereIn('event_id', $live)->pluck('event_id')->all()));

        return array_values(array_unique([...$named, ...$this->registrations->eventsRegisteredForAt($registrants, $live, $this->days->now())]));
    }
}
