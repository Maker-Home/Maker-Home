<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\People\PersonRepository;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Registrations\RegistrationResources;
use App\Support\People\NewPerson;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * Who still signs each agreement a class asks, and the parts it takes, as its roster and its check-ins give
 * them in `toSign` (docs/design.md AGR-6, AGR-8, EVT-9): the parts are `person` and, for a person under 18,
 * `guardian`, and each is still to sign until it counts; nothing is left for a person who is current, and
 * nothing for a class that asks nothing to be signed. The roster reads it for all its people in the same
 * statements of the agreements, however many it lists, and their ages in one.
 */
final class PartsToSignTest extends SignatureRequestsTestCase
{
    public function test_the_roster_and_each_check_in_say_which_part_is_still_to_sign(): void
    {
        $event = $this->eventWithAgeLines([], $this->at(3), agreementsAsked: true);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $this->newAgreement();
        $neither = $this->bornOn(CarbonImmutable::now()->subYears(15)->toDateTimeImmutable());
        ['guardian' => $guardian, 'minor' => $guardianOnly] = $this->people->guardianAndMinor(15);
        ['minor' => $ownOnly] = $this->people->guardianAndMinor(14);
        $current = $this->member(null);
        $this->signAgreement($guardianOnly, $guardian);
        $this->signAgreement($ownOnly);
        $this->signAgreement($current);
        $expected = [
            [$neither, ['person', 'guardian'], false, ['person', 'guardian']],
            [$guardianOnly, ['person'], false, ['person', 'guardian']],
            [$ownOnly, ['guardian'], false, ['person', 'guardian']],
            [$current, [], true, ['person']],
        ];
        $registrations = [];
        foreach ($expected as [$person]) {
            $registrations[$person->id] = $this->registered($event, $person);
        }
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn(person: $teacher);

        foreach ($expected as [$person, $parts, $isCurrent, $signers]) {
            $checkIn = $this->checkIn($event, $registrations[$person->id], $meeting, $as)->assertStatus(201);
            $this->assertSame($isCurrent ? [] : [[$parts, $signers]], self::parts((array) $checkIn->json('toSign')));
        }
        $roster = $this->byPerson((array) $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/registrations', headers: $as)->assertStatus(200)->json('items'));
        $checkIns = $this->byPerson((array) $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/checkIns', headers: $as)->assertStatus(200)->json('items'));
        foreach ($expected as [$person, $parts, $isCurrent, $signers]) {
            $this->assertSame($isCurrent ? [] : [[$parts, $signers]], self::parts((array) $roster[$person->public_id]['toSign']));
            $this->assertSame($isCurrent ? [] : [[$parts, $signers]], self::parts((array) $checkIns[$person->public_id]['toSign']));
        }
    }

    public function test_nothing_is_left_for_a_class_that_asks_nothing(): void
    {
        $event = $this->eventWithAgeLines([], $this->at(3));
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $person = $this->bornOn(CarbonImmutable::now()->subYears(15)->toDateTimeImmutable());
        $registration = $this->registered($event, $person);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn(person: $teacher);

        $this->checkIn($event, $registration, $meeting, $as)->assertStatus(201)->assertJsonPath('toSign', []);
        $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/registrations', headers: $as)->assertStatus(200)->assertJsonPath('items.0.toSign', []);
    }

    public function test_the_roster_reads_it_in_the_same_statements_for_one_person_and_for_four(): void
    {
        $alone = $this->eventWithAgeLines([], $this->at(3), agreementsAsked: true);
        $event = $this->eventWithAgeLines([], $this->at(3), agreementsAsked: true);
        $this->newAgreement();
        $one = [$this->registered($alone, $this->noAge())];
        $minor = $this->bornOn(CarbonImmutable::now()->subYears(15)->toDateTimeImmutable());
        $this->signAgreement($minor);
        $unsaid = [$this->noAge(), $this->noAge()];
        foreach ([...$unsaid, $minor, $this->member(null)] as $person) {
            $this->registered($event, $person);
        }
        $four = array_values($this->stored(Registration::class)->where('event_id', $event->id)->orderBy('id')->get()->all());
        $resources = $this->app->make(RegistrationResources::class);
        $resources->registrants($event, $four);

        $this->assertSame($this->ofTheAgreements(static fn (): mixed => $resources->registrants($alone, $one)), $this->ofTheAgreements(static fn (): mixed => $resources->registrants($event, $four)));
        $ages = [];
        DB::listen(static function (QueryExecuted $query) use (&$ages): void {
            if (str_contains($query->sql, 'added_as_age_band')) {
                $ages[] = $query->bindings;
            }
        });
        $resources->registrants($event, $four);
        $keys = array_map(static fn (Person $person): int => $person->id, $unsaid);
        $this->assertNotSame([], array_filter($ages, static fn (array $bindings): bool => array_diff($keys, $bindings) === []), 'The ages are read for the whole page together.');
    }

    /**
     * Of a `toSign`, who still signs each document and the parts each takes.
     *
     * @param  array<int, mixed>  $toSign  The list.
     * @return list<array{0: mixed, 1: mixed}>
     */
    private static function parts(array $toSign): array
    {
        return array_values(array_map(static fn (mixed $one): array => [((array) $one)['stillToSign'] ?? null, ((array) $one)['signers'] ?? null], $toSign));
    }

    /**
     * The rows of a list by the id of the person each is for.
     *
     * @param  array<int, mixed>  $rows  The rows.
     * @return array<string, array<string, mixed>>
     */
    private function byPerson(array $rows): array
    {
        $by = [];
        foreach ($rows as $row) {
            $row = (array) $row;
            $by[(string) ((array) $row['person'])['id']] = $row;
        }

        return $by;
    }

    /**
     * A person with an address and no date of birth.
     */
    private function noAge(): Person
    {
        $tail = bin2hex(random_bytes(4));

        return $this->app->make(PersonRepository::class)->create(new NewPerson(legalName: "Sample Person {$tail}", email: "person-{$tail}@example.org"));
    }

    /**
     * How many statements a piece of work ran on the agreements and their signatures, the reads of who
     * still signs the agreement.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function ofTheAgreements(\Closure $work): int
    {
        $count = 0;
        DB::listen(static function (QueryExecuted $query) use (&$count): void {
            if (str_contains($query->sql, '"agreement')) {
                $count++;
            }
        });
        $work();

        return $count;
    }
}
