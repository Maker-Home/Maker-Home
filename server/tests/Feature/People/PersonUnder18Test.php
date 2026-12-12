<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\GuardianshipRepository;
use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\Area;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Support\ActedBy;
use App\Support\People\NewPerson;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Whether a person is under 18, as a person's answer gives it (docs/design.md AGR-8, MEM-22): by the
 * date of birth, else the age saved on them, else the age band a plan added them as, and null where none
 * of the three is on record. It is shown to whoever sees the person's date of birth and to nobody else,
 * and a list of people reads it for its whole page at once.
 */
final class PersonUnder18Test extends PeopleOperationsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::now()->startOfSecond());
    }

    public function test_it_is_read_by_each_of_the_three_ways_and_is_null_with_none_on_record(): void
    {
        $as = $this->signedIn($this->staff(self::everyPermissionOf([Area::Members])));
        $cases = [
            'a date of birth under 18' => [$this->person(15), true],
            'a date of birth of an adult' => [$this->person(30), false],
            'an age saved as under 18' => [$this->stated($this->noAge(), 'under18'), true],
            'an age saved as an adult' => [$this->stated($this->noAge(), 'adult'), false],
            'a child\'s band on a plan' => [$this->onPlan($this->noAge(), 0), true],
            'an adult\'s band on a plan' => [$this->onPlan($this->noAge(), 18), false],
            'nothing on record' => [$this->noAge(), null],
        ];

        foreach ($cases as $what => [$person, $under18]) {
            $this->assertSame($under18, $this->read($person, $as)->json('under18'), $what);
        }
    }

    public function test_it_is_hidden_from_a_guardian_who_is_not_shown_the_date_of_birth(): void
    {
        $child = $this->person(12);

        $this->read($child, $this->signedIn($child))->assertJsonPath('under18', true);
        $guardian = $this->person();
        $this->assertTrue($this->asSomeone(fn (): true|Refusal => $this->app->make(GuardianshipRepository::class)->addPlanChild($guardian, $child)));
        $this->read($child, $this->signedIn($guardian))->assertJsonMissingPath('under18')->assertJsonMissingPath('dateOfBirth');
    }

    public function test_a_list_reads_it_for_its_whole_page_together(): void
    {
        $as = $this->signedIn($this->staff(self::everyPermissionOf([Area::Members])));
        $word = 'Zq'.$this->unknownId();
        $people = [];
        foreach ([0, 0, 18, 0] as $band) {
            $people[] = $this->onPlan($this->noAge("Sample {$word} Child"), $band);
        }
        $people[] = $this->noAge("Sample {$word} Unknown");

        $whole = [];
        DB::listen(static function (QueryExecuted $query) use (&$whole): void {
            if (str_contains($query->sql, 'added_as_age_band') && count($query->bindings) > 1) {
                $whole[] = $query->bindings;
            }
        });
        $found = $this->callOperation('GET', '/api/v1/people?search='.urlencode($word), headers: $as)->assertStatus(200);

        $byId = array_combine((array) $found->json('items.*.id'), (array) $found->json('items.*.under18'));
        $this->assertSame([true, true, false, true, null], array_map(static fn (Person $person): ?bool => $byId[$person->public_id], $people));
        $keys = array_map(static fn (Person $person): int => $person->id, $people);
        $this->assertNotSame([], array_filter($whole, static fn (array $bindings): bool => array_diff($keys, $bindings) === []), 'The ages of the whole page are read together.');
    }

    /**
     * A person with no date of birth.
     *
     * @param  ?string  $name  Their legal name; a sample one where none is given.
     */
    private function noAge(?string $name = null): Person
    {
        return $this->asSomeone(fn (): Person => $this->app->make(PersonRepository::class)->create(new NewPerson(legalName: $name ?? 'Sample Person '.bin2hex(random_bytes(4)))));
    }

    /**
     * A person with an age saved on the record through its audited model.
     *
     * @param  Person  $person  The person.
     * @param  string  $statedAge  `adult` or `under18`.
     */
    private function stated(Person $person, string $statedAge): Person
    {
        $this->asSomeone(static function () use ($person, $statedAge): void {
            DB::transaction(static function () use ($person, $statedAge): void {
                $person->setAttribute('stated_age', $statedAge);
                $person->save();
            });
        });

        return $this->fresh($person);
    }

    /**
     * A person added in an age band to the household of a new payer.
     *
     * @param  Person  $person  The person.
     * @param  int  $ageBand  The age the band starts at.
     */
    private function onPlan(Person $person, int $ageBand): Person
    {
        $payer = $this->person(40);
        $this->asSomeone(function () use ($payer, $person, $ageBand): void {
            $households = $this->app->make(HouseholdRepository::class);
            $household = $households->create($payer);
            $this->assertInstanceOf(Household::class, $household);
            $this->assertTrue($households->addToPlan($household, $person, $ageBand, ActedBy::person($payer)));
        });

        return $person;
    }

    /**
     * Read a person.
     *
     * @param  Person  $person  The person.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function read(Person $person, array $as): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $as)->assertStatus(200);
    }
}
