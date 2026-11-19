<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\People\PersonRecords;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Registrations\RegistrationAnswers;
use App\Support\People\NewPerson;
use App\Support\Registrations\RegistrationSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * Who still signs the waiver a class asks, and the parts it takes, as its roster and its check-ins give
 * them beside whether the person is current (docs/design.md AGR-6, AGR-8, EVT-9): the parts are `person`
 * and, for a person under 18, `guardian`, and each is still to sign until it counts; empty for a person
 * who is current; both null for a class that asks no waiver. The roster reads it for all its people in the same statements of the agreements, however
 * many it lists, and their ages in one.
 */
final class WaiverStillToSignTest extends SignatureRequestsTestCase
{
    public function test_the_roster_and_each_check_in_say_which_part_is_still_to_sign(): void
    {
        $event = $this->eventWithAgeLines([], $this->at(3), waiverAsked: true);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $this->newWaiver();
        $neither = $this->bornOn(CarbonImmutable::now()->subYears(15)->toDateTimeImmutable());
        ['guardian' => $guardian, 'minor' => $guardianOnly] = $this->people->guardianAndMinor(15);
        ['minor' => $ownOnly] = $this->people->guardianAndMinor(14);
        $current = $this->member(null);
        $this->signWaiver($guardianOnly, $guardian);
        $this->signWaiver($ownOnly);
        $this->signWaiver($current);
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
            $this->checkIn($event, $registrations[$person->id], $meeting, $as)->assertStatus(201)
                ->assertJsonPath('waiverStillToSign', $parts)->assertJsonPath('waiverCurrent', $isCurrent)->assertJsonPath('waiverSigners', $signers);
        }
        $roster = $this->byPerson((array) $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/registrations', headers: $as)->assertStatus(200)->json('items'));
        $checkIns = $this->byPerson((array) $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/checkIns', headers: $as)->assertStatus(200)->json('items'));
        foreach ($expected as [$person, $parts, $isCurrent, $signers]) {
            $this->assertSame([$parts, $isCurrent, $signers], [$roster[$person->public_id]['waiverStillToSign'], $roster[$person->public_id]['waiverCurrent'], $roster[$person->public_id]['waiverSigners']]);
            $this->assertSame([$parts, $signers], [$checkIns[$person->public_id]['waiverStillToSign'], $checkIns[$person->public_id]['waiverSigners']]);
        }
    }

    public function test_it_is_null_for_a_class_that_asks_no_waiver(): void
    {
        $event = $this->eventWithAgeLines([], $this->at(3));
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $person = $this->bornOn(CarbonImmutable::now()->subYears(15)->toDateTimeImmutable());
        $registration = $this->registered($event, $person);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn(person: $teacher);

        $this->checkIn($event, $registration, $meeting, $as)->assertStatus(201)->assertJsonPath('waiverStillToSign', null)->assertJsonPath('waiverCurrent', null)->assertJsonPath('waiverSigners', null);
        $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/registrations', headers: $as)->assertStatus(200)->assertJsonPath('items.0.waiverStillToSign', null)->assertJsonPath('items.0.waiverSigners', null);
    }

    public function test_where_the_waiver_is_asked_and_not_set_up_every_part_is_still_to_sign(): void
    {
        $event = $this->eventWithAgeLines([], $this->at(3), waiverAsked: true);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $this->newWaiver();
        $minor = $this->bornOn(CarbonImmutable::now()->subYears(15)->toDateTimeImmutable());
        $adult = $this->member(null);
        $this->signWaiver($adult);
        $this->registered($event, $minor);
        $this->registered($event, $adult);
        $this->settings->set(RegistrationSettings::WAIVER_AGREEMENT, '');
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn(person: $teacher);

        $roster = $this->byPerson((array) $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/registrations', headers: $as)->assertStatus(200)->json('items'));
        $this->assertSame([['person', 'guardian'], false], [$roster[$minor->public_id]['waiverStillToSign'], $roster[$minor->public_id]['waiverCurrent']]);
        $this->assertSame([['person'], false], [$roster[$adult->public_id]['waiverStillToSign'], $roster[$adult->public_id]['waiverCurrent']]);
    }

    public function test_the_roster_reads_it_in_the_same_statements_for_one_person_and_for_four(): void
    {
        $alone = $this->eventWithAgeLines([], $this->at(3), waiverAsked: true);
        $event = $this->eventWithAgeLines([], $this->at(3), waiverAsked: true);
        $this->newWaiver();
        $one = [$this->registered($alone, $this->noAge())];
        $minor = $this->bornOn(CarbonImmutable::now()->subYears(15)->toDateTimeImmutable());
        $this->signWaiver($minor);
        $unsaid = [$this->noAge(), $this->noAge()];
        foreach ([...$unsaid, $minor, $this->member(null)] as $person) {
            $this->registered($event, $person);
        }
        $four = array_values($this->stored(Registration::class)->where('event_id', $event->id)->orderBy('id')->get()->all());
        $answers = $this->app->make(RegistrationAnswers::class);
        $answers->registrants($event, $four);

        $this->assertSame($this->ofTheWaiver(static fn (): mixed => $answers->registrants($alone, $one)), $this->ofTheWaiver(static fn (): mixed => $answers->registrants($event, $four)));
        $ages = [];
        DB::listen(static function (QueryExecuted $query) use (&$ages): void {
            if (str_contains($query->sql, 'added_as_age_band')) {
                $ages[] = $query->bindings;
            }
        });
        $answers->registrants($event, $four);
        $keys = array_map(static fn (Person $person): int => $person->id, $unsaid);
        $this->assertCount(1, array_filter($ages, static fn (array $bindings): bool => array_diff($keys, $bindings) === []), 'The ages are read for the whole page in one statement.');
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

        return $this->app->make(PersonRecords::class)->create(new NewPerson(legalName: "Sample Person {$tail}", email: "person-{$tail}@example.org"));
    }

    /**
     * How many statements a piece of work ran on the agreements and their signatures, the reads of who
     * still signs the waiver.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function ofTheWaiver(\Closure $work): int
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
