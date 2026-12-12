<?php

declare(strict_types=1);

namespace App\Services\NoShows;

use App\Contracts\NoShows\NoShows;
use App\Enums\NoShows\RegistrationBlockState;
use App\Enums\NoShows\RegistrationBlockStatus;
use App\Http\Resources\NoShows\PersonNoShow;
use App\Http\Resources\NoShows\PersonNoShowBlock;
use App\Http\Resources\Reference;
use App\Http\Resources\Registrations\NoShowExcuse;
use App\Http\Resources\Registrations\RegistrationNoShow;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\NoShows\RegistrationBlock;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Events\EventDays;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\NoShows\NoShow;
use App\Support\Refusal;

/**
 * A person's history of no-shows, as the admin who decides their blocks reads it (docs/design.md EVT-21):
 * every no-show they have, one that no longer counts among them, the newest class first by the day it
 * ended where the organization is, then the newest registration first. Each is given with its place on the
 * ladder now, its excuse and the block it called for. A page is read in a fixed number of statements,
 * whatever its size.
 */
final readonly class PersonNoShowHistory
{
    /**
     * @param  NoShows  $noShows  The person's ladder.
     * @param  RegistrationBlockResources  $blocks  Each registration with its class, as a block gives it.
     * @param  RegistrationBlockTerms  $terms  The moment the blocks' statuses are read at.
     * @param  EventDays  $days  The organization's day a class ended.
     * @param  CursorPager  $pager  Pages the list.
     * @param  NoShowAppealStatusService  $appeals  Where each no-show stands for an appeal.
     */
    public function __construct(
        private NoShows $noShows,
        private RegistrationBlockResources $blocks,
        private RegistrationBlockTerms $terms,
        private EventDays $days,
        private CursorPager $pager,
        private NoShowAppealStatusService $appeals,
    ) {}

    /**
     * One page of the person's no-shows.
     *
     * @param  Person  $person  The person.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<PersonNoShow>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Person $person, PageRequest $page): Page|Refusal
    {
        $sorted = [];
        foreach ($this->noShows->getByPerson([$person])[$person->id] ?? [] as $noShow) {
            $sorted[] = ['at' => [$this->days->dayOf($noShow->classEndedAt), $noShow->registration->id], 'noShow' => $noShow];
        }
        usort($sorted, static fn (array $one, array $other): int => $other['at'] <=> $one['at']);
        $sliced = $this->pager->slice(array_map(static fn (array $row): NoShow => $row['noShow'], $sorted), $page, static fn (NoShow $noShow): string => (string) $noShow->registration->id, boundTo: 'personNoShows');
        if ($sliced instanceof Refusal) {
            return $sliced;
        }

        return $sliced->withItems($this->getResources($person, $sliced->items));
    }

    /**
     * One registration as a row of its person's history of no-shows, built as the history builds its rows; null
     * where it is not among them, as a registration that is no no-show.
     *
     * @param  Registration  $registration  The registration.
     */
    public function rowOf(Registration $registration): ?PersonNoShow
    {
        $person = Person::query()->whereKey($registration->person_id)->firstOrFail();
        foreach ($this->noShows->getByPerson([$person])[$person->id] ?? [] as $noShow) {
            if ($noShow->registration->id === $registration->id) {
                return $this->getResources($person, [$noShow])[0];
            }
        }

        return null;
    }

    /**
     * The answers for some of a person's no-shows, in the order given.
     *
     * @param  Person  $person  The person.
     * @param  list<NoShow>  $noShows  Their no-shows.
     * @return list<PersonNoShow>
     */
    private function getResources(Person $person, array $noShows): array
    {
        if ($noShows === []) {
            return [];
        }
        $registrations = array_map(static fn (NoShow $noShow): Registration => $noShow->registration, $noShows);
        $answered = $this->blocks->registrationsOf($registrations);
        $excusers = array_values(array_unique(array_filter(array_map(static fn (NoShow $noShow): ?int => $noShow->registration->no_show_excused_by_person_id, $noShows), static fn (?int $key): bool => $key !== null)));
        /** @var array<int, Person> $people */
        $people = $excusers === [] ? [] : Person::query()->whereKey($excusers)->get()->keyBy('id')->all();
        $keyKeys = array_values(array_unique(array_filter(array_map(static fn (NoShow $noShow): ?int => $noShow->registration->no_show_excused_by_integration_key_id, $noShows), static fn (?int $key): bool => $key !== null)));
        $keys = [];
        foreach ($keyKeys === [] ? [] : IntegrationKey::query()->whereKey($keyKeys)->get(['id', 'public_id', 'name']) as $key) {
            $keys[$key->id] = Reference::of($key);
        }
        $calledFor = self::blocksOf(array_map(static fn (NoShow $noShow): int => $noShow->registration->id, $noShows));
        $byKey = [];
        $counts = [];
        foreach ($noShows as $noShow) {
            $byKey[$noShow->registration->id] = $noShow->registration;
            $counts[$noShow->registration->id] = $noShow->counts;
        }
        $appeals = $this->appeals->of($byKey, $counts);
        $now = $this->terms->now();

        return array_map(static function (NoShow $noShow) use ($person, $answered, $people, $keys, $calledFor, $appeals, $now): PersonNoShow {
            $registration = $noShow->registration;
            $block = $calledFor[$registration->id] ?? null;

            return new PersonNoShow(
                $answered[$registration->id],
                RegistrationNoShow::of($registration, $noShow, $appeals[$registration->id] ?? null),
                NoShowExcuse::of($registration, $people, $keys),
                $block === null ? null : new PersonNoShowBlock($block->publicId(), RegistrationBlockStatus::of($block->state, $block->ends_at, $now)),
                $person->publicId(),
            );
        }, $noShows);
    }

    /**
     * The block each of some registrations called for, in one statement: the one that is not withdrawn,
     * of which there is at most one, or else the one withdrawn last.
     *
     * @param  list<int>  $registrationKeys  The registrations' row keys.
     * @return array<int, RegistrationBlock> By the registration's row key; one that called for none is left out.
     */
    private static function blocksOf(array $registrationKeys): array
    {
        $found = [];
        foreach (RegistrationBlock::query()->whereIn('event_registration_id', $registrationKeys)->orderBy('id')->get()->all() as $block) {
            $held = $found[$block->event_registration_id] ?? null;
            if ($held === null || $held->state === RegistrationBlockState::Withdrawn) {
                $found[$block->event_registration_id] = $block;
            }
        }

        return $found;
    }
}
