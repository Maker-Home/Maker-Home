<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Activity\ActivitySource;
use App\Contracts\NoShows\NoShows;
use App\Enums\Activity\ActivityType;
use App\Enums\Catalogue\Permission;
use App\Enums\Registrations\RegistrationActivity;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\EventCheckIn;
use App\Models\Registrations\Registration;
use App\Services\Events\EventRules;
use App\Support\Activity\ActivityBound;
use App\Support\Activity\ActivityLine;
use App\Support\Api\CursorPager;
use App\Support\Events\EventRuleSet;
use App\Support\PublicId;
use Illuminate\Database\Eloquent\Builder;

/**
 * The registration lines of a person's activity (docs/design.md ADM-2, R525, EVT-7, EVT-9, EVT-10,
 * EVT-21): each registration of theirs made, canceled and marked completed, each check-in at a meeting,
 * read from the registrations and check-ins this part keeps, and each no-show, at the end of the class
 * missed, as the no-show ladder works it out from the submitted attendance, the one place that decides
 * one. A guest, who has no registration of their own, has no line. The registrations are every one of
 * the person's, canceled ones included, as the list of their registrations gives an admin; a person
 * merged away has none, since a merge moves each to the person kept (MEM-14). Lines at one moment come
 * by their record's id, the greater first, compared byte by byte. A line names the event, by its id and
 * its title, and the meeting of a check-in, and never a reason, an address or a price, which the
 * registration's own read gives. The page is read in the same few statements whatever the limit: one
 * for each of the four, the ladder's few, one for their events and the few the events' titles take.
 */
final readonly class RegistrationActivitySource implements ActivitySource
{
    /** The lines read from a registration itself, by what each says happened, and the column of its moment. */
    private const array REGISTRATION_MOMENTS = [
        'registered' => 'created_at',
        'canceled' => 'canceled_at',
        'completed' => 'completed_at',
    ];

    /**
     * @param  EventRules  $rules  Each event's title, a class's its course's name.
     * @param  NoShows  $noShows  The person's no-shows, as the ladder works them out.
     */
    public function __construct(private EventRules $rules, private NoShows $noShows) {}

    /**
     * The type of line it gives.
     */
    #[\Override]
    public function type(): ActivityType
    {
        return ActivityType::Registration;
    }

    /**
     * The permission that shows its lines: seeing the person's registrations.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::EventsEventRegistrationView, Permission::EventsEventRegistrationMineView];
    }

    /**
     * Its lines ask no reauthentication.
     */
    #[\Override]
    public function asksReauthentication(): bool
    {
        return false;
    }

    /**
     * The person's registrations at each of their moments, check-ins and no-shows: one statement for each moment and the check-ins, and the no-shows as the ladder works them out.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function count(Person $person): int
    {
        $total = CursorPager::cappedCount(self::checkIns($person)) + count($this->noShows->of([$person])[$person->id] ?? []);
        foreach (self::REGISTRATION_MOMENTS as $column) {
            $total += CursorPager::cappedCount(self::moments($person, $column));
        }

        return $total;
    }

    /**
     * The person's registrations that have one moment, in no order.
     *
     * @param  Person  $person  The person.
     * @param  string  $column  The moment's column.
     * @return Builder<Registration>
     */
    private static function moments(Person $person, string $column): Builder
    {
        return Registration::query()->where('event_registrations.person_id', $person->id)->whereNotNull('event_registrations.'.$column);
    }

    /**
     * The person's check-ins, each with its registration and meeting joined, in no order.
     *
     * @param  Person  $person  The person.
     * @return Builder<EventCheckIn>
     */
    private static function checkIns(Person $person): Builder
    {
        return EventCheckIn::query()
            ->join('event_registrations', 'event_registrations.id', '=', 'event_check_ins.event_registration_id')
            ->join('event_meetings', 'event_meetings.id', '=', 'event_check_ins.event_meeting_id')
            ->where('event_registrations.person_id', $person->id)
            ->whereNotNull('event_check_ins.checked_in_at');
    }

    /**
     * The person's registrations, cancels, check-ins, completions and no-shows that the bound lets
     * through, newest first, at most the limit.
     *
     * @param  Person  $person  The person.
     * @param  ActivityBound  $bound  Where the lines begin.
     * @param  int  $limit  The most lines to give.
     */
    #[\Override]
    public function lines(Person $person, ActivityBound $bound, int $limit): array
    {
        /** @var list<array{RegistrationActivity, \DateTimeImmutable, PublicId, int, ?string}> $found What happened, when, its record, the event's row key, and the meeting's id. */
        $found = [];
        foreach (self::REGISTRATION_MOMENTS as $value => $column) {
            $query = self::moments($person, $column)
                ->select(['event_registrations.public_id', 'event_registrations.event_id', 'event_registrations.'.$column]);
            self::bounded($query, $bound, 'event_registrations.'.$column, 'event_registrations.public_id COLLATE "C" < ?');
            foreach ($query->orderByDesc('event_registrations.'.$column)->orderByRaw('event_registrations.public_id COLLATE "C" DESC')->limit($limit)->get() as $registration) {
                $at = $registration->getAttribute($column);
                if (! $at instanceof \DateTimeInterface) {
                    throw new \LogicException('A registration line has its moment.');
                }
                $found[] = [RegistrationActivity::from($value), \DateTimeImmutable::createFromInterface($at), $registration->publicId(), $registration->event_id, null];
            }
        }
        $checkIns = self::checkIns($person)
            ->select(['event_check_ins.public_id', 'event_check_ins.checked_in_at', 'event_registrations.event_id as event_key', 'event_meetings.public_id as meeting_public_id']);
        self::bounded($checkIns, $bound, 'event_check_ins.checked_in_at', 'event_check_ins.public_id COLLATE "C" < ?');
        foreach ($checkIns->orderByDesc('event_check_ins.checked_in_at')->orderByRaw('event_check_ins.public_id COLLATE "C" DESC')->limit($limit)->get() as $row) {
            $found[] = [RegistrationActivity::Attended, ($row->checked_in_at ?? throw new \LogicException('A check-in line has its moment.'))->toDateTimeImmutable(), $row->publicId(), (int) $row->getAttribute('event_key'), (string) $row->getAttribute('meeting_public_id')];
        }
        // A no-show is what the ladder works out from the submitted attendance, and never a mark alone.
        foreach ($this->noShows->of([$person])[$person->id] ?? [] as $noShow) {
            $recordId = $noShow->registration->publicId();
            if (self::admits($bound, $noShow->classEndedAt, $recordId)) {
                $found[] = [RegistrationActivity::Missed, $noShow->classEndedAt, $recordId, $noShow->registration->event_id, null];
            }
        }
        usort($found, static fn (array $one, array $other): int => [$other[1], $other[2]->value] <=> [$one[1], $one[2]->value]);
        $found = array_slice($found, 0, $limit);
        if ($found === []) {
            return [];
        }
        $events = Event::query()->whereKey(array_values(array_unique(array_map(static fn (array $line): int => $line[3], $found))))->get()->keyBy('id')->all();
        $titles = array_map(static fn (EventRuleSet $set): string => $set->title, $this->rules->of(array_values($events)));

        return array_map(static function (array $line) use ($events, $titles): ActivityLine {
            [$what, $at, $recordId, $eventKey, $meetingId] = $line;
            $event = $events[$eventKey] ?? throw new \LogicException('A registration names an event on file.');
            $facts = ['eventId' => $event->public_id, 'event' => $titles[$eventKey]];
            if ($meetingId !== null) {
                $facts['meetingId'] = $meetingId;
            }

            return new ActivityLine($what, $at, $recordId, $facts);
        }, $found);
    }

    /**
     * Keep a query to the lines a bound lets through.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query  The query; changed in place.
     * @param  ActivityBound  $bound  Where the lines begin.
     * @param  string  $moment  The column of a line's moment.
     * @param  literal-string  $before  The condition that a line's record's public id comes before the one bound, byte by byte.
     */
    private static function bounded(Builder $query, ActivityBound $bound, string $moment, string $before): void
    {
        if ($bound->moment === null) {
            return;
        }
        // Written to the microsecond with its offset: a moment bound as it is would lose its microseconds.
        $at = $bound->moment->format('Y-m-d H:i:s.uP');
        if ($bound->afterRecordId === null) {
            $query->where($moment, $bound->momentIncluded ? '<=' : '<', $at);

            return;
        }
        $after = $bound->afterRecordId->value;
        $query->where(static fn (Builder $older): Builder => $older->where($moment, '<', $at)->orWhere(static fn (Builder $same): Builder => $same->where($moment, '=', $at)->whereRaw($before, [$after])));
    }

    /**
     * Whether a bound lets through a line worked out in memory, by its moment and its record, as
     * {@see bounded()} keeps a query to it.
     *
     * @param  ActivityBound  $bound  Where the lines begin.
     * @param  \DateTimeImmutable  $at  The line's moment.
     * @param  PublicId  $recordId  The line's record.
     */
    private static function admits(ActivityBound $bound, \DateTimeImmutable $at, PublicId $recordId): bool
    {
        if ($bound->moment === null || $bound->afterRecordId === null) {
            return $bound->admitsMoment($at);
        }

        return $at < $bound->moment || ($at == $bound->moment && strcmp($recordId->value, $bound->afterRecordId->value) < 0);
    }
}
