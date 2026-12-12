<?php

declare(strict_types=1);

namespace App\Services\NoShows;

use App\Contracts\NoShows\NoShows;
use App\Enums\NoShows\RegistrationBlockState;
use App\Enums\NoShows\RegistrationBlockStatus;
use App\Http\Resources\NoShows\RegistrationBlock as RegistrationBlockResource;
use App\Http\Resources\NoShows\RegistrationBlockRegistration;
use App\Http\Resources\Reference;
use App\Models\Events\Event;
use App\Models\NoShows\RegistrationBlock;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Events\EventDays;
use App\Services\Events\EventRepository;
use App\Services\Events\EventRules;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\NoShows\NoShow;

/**
 * The answers of blocks from registering (docs/design.md EVT-21): each with its person, the no-show that
 * called for it, that no-show's step now, and its days and its end, which for one waiting are what an
 * approval would write now; for a page in a fixed number of statements.
 */
final readonly class RegistrationBlockResources
{
    /**
     * @param  NoShows  $noShows  Each person's ladder, for the step of each block's no-show.
     * @param  EventRules  $rules  Each class's title.
     * @param  EventRepository  $events  Each class's meetings.
     * @param  EventDays  $days  The organization's day a class ended.
     * @param  RegistrationBlockTerms  $terms  What an approval would write now.
     * @param  IntegrationKeyService  $keys  The id of a key that decided or ended one.
     */
    public function __construct(
        private NoShows $noShows,
        private EventRules $rules,
        private EventRepository $events,
        private EventDays $days,
        private RegistrationBlockTerms $terms,
        private IntegrationKeyService $keys,
    ) {}

    /**
     * The answers for blocks, in the order given.
     *
     * @param  list<RegistrationBlock>  $blocks  The blocks.
     * @return list<RegistrationBlockResource>
     */
    public function of(array $blocks): array
    {
        if ($blocks === []) {
            return [];
        }
        $personKeys = [];
        foreach ($blocks as $block) {
            array_push($personKeys, $block->person_id, ...array_filter([$block->decided_by_person_id, $block->ended_by_person_id], static fn (?int $key): bool => $key !== null));
        }
        /** @var array<int, Person> $people */
        $people = Person::query()->whereKey(array_values(array_unique($personKeys)))->get()->keyBy('id')->all();
        /** @var array<int, Registration> $registrations */
        $registrations = Registration::query()->whereKey(array_values(array_unique(array_map(static fn (RegistrationBlock $block): int => $block->event_registration_id, $blocks))))->get()->keyBy('id')->all();
        $answered = $this->registrationsOf(array_values($registrations));
        $blocked = [];
        foreach ($blocks as $block) {
            $blocked[$block->person_id] = $people[$block->person_id];
        }
        $steps = [];
        foreach ($this->noShows->getByPerson(array_values($blocked)) as $ladder) {
            foreach ($ladder as $noShow) {
                /** @var NoShow $noShow */
                $steps[$noShow->registration->id] = $noShow->step;
            }
        }
        $now = $this->terms->now();
        $keys = $this->keys->referencesOf(array_merge(...array_map(static fn (RegistrationBlock $block): array => [$block->decided_by_integration_key_id, $block->ended_by_integration_key_id], $blocks)));

        return array_map(function (RegistrationBlock $block) use ($people, $registrations, $answered, $steps, $now, $keys): RegistrationBlockResource {
            $registration = $registrations[$block->event_registration_id];
            $step = $steps[$registration->id] ?? null;
            [$days, $startsAt, $endsAt] = match ($block->state) {
                RegistrationBlockState::Pending => self::waiting($this->terms->daysOf($step), $now, $this->terms),
                RegistrationBlockState::Approved => [$block->days, $block->starts_at, $block->ends_at],
                default => [null, null, null],
            };
            $decider = $block->decided_by_person_id === null ? null : ($people[$block->decided_by_person_id] ?? null);
            $ender = $block->ended_by_person_id === null ? null : ($people[$block->ended_by_person_id] ?? null);

            return new RegistrationBlockResource(
                $block->publicId(),
                Reference::of($people[$block->person_id]),
                RegistrationBlockStatus::of($block->state, $block->ends_at, $now),
                $answered[$registration->id],
                $step,
                $days,
                $startsAt,
                $endsAt,
                $decider === null ? null : Reference::of($decider),
                $block->decided_by_integration_key_id === null ? null : ($keys[$block->decided_by_integration_key_id] ?? null),
                $block->decided_at,
                $block->decline_reason,
                $ender === null ? null : Reference::of($ender),
                $block->ended_by_integration_key_id === null ? null : ($keys[$block->ended_by_integration_key_id] ?? null),
                $block->end_reason,
            );
        }, $blocks);
    }

    /**
     * Some registrations as a block and a person's history of no-shows give them: each with its class's
     * title and the day the class's last meeting ended, in a fixed number of statements.
     *
     * @param  list<Registration>  $registrations  The registrations.
     * @return array<int, RegistrationBlockRegistration> By the registration's row key.
     */
    public function registrationsOf(array $registrations): array
    {
        if ($registrations === []) {
            return [];
        }
        $events = array_values(Event::query()->whereKey(array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->event_id, $registrations))))->get()->all());
        $titles = [];
        foreach ($this->rules->of($events) as $key => $set) {
            $titles[$key] = $set->title;
        }
        $endsOn = [];
        foreach ($this->events->meetingsOf($events) as $key => $meetings) {
            $last = null;
            foreach ($meetings as $meeting) {
                $last = $last === null || $meeting->ends_at > $last ? $meeting->ends_at : $last;
            }
            $endsOn[$key] = $last === null ? null : $this->days->dayOf($last);
        }
        $eventIds = [];
        foreach ($events as $event) {
            $eventIds[$event->id] = $event->publicId();
        }
        $answered = [];
        foreach ($registrations as $registration) {
            $answered[$registration->id] = new RegistrationBlockRegistration($registration->publicId(), Reference::byId($eventIds[$registration->event_id], $titles[$registration->event_id] ?? ''), $endsOn[$registration->event_id] ?? null);
        }

        return $answered;
    }

    /**
     * What an approval of a waiting block would write now: its days, now, and its end; nothing but now
     * where its no-show no longer calls for a block.
     *
     * @param  ?int  $days  The days its no-show's step gives; null for none.
     * @param  \DateTimeImmutable  $now  The moment now.
     * @param  RegistrationBlockTerms  $terms  Its end.
     * @return array{0: ?int, 1: \DateTimeImmutable, 2: ?\DateTimeImmutable}
     */
    private static function waiting(?int $days, \DateTimeImmutable $now, RegistrationBlockTerms $terms): array
    {
        return [$days, $now, $days === null ? null : $terms->endAfter($days)];
    }
}
