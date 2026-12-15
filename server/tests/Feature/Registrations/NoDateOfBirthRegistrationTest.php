<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\PersonRepository;
use App\Enums\Sessions\AgeLine;
use App\Models\People\Person;
use App\Support\People\NewPerson;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationsMade;
use Illuminate\Support\Facades\DB;

/**
 * A person with no date of birth on record registers as a member of the oldest band (docs/design.md
 * AGE-1, AGE-6): a session that is closed to children takes them, whoever registers them, and the session's
 * read names them as one an adult of their household may register; a session closed to adults refuses them
 * as an adult, and a line that asks a child to come with a guardian asks nobody of them. An age saved in
 * place of a date of birth that says under 18 keeps their band unknown, so a session that asks an age
 * refuses them until a date of birth is added (AGR-8). The access decision at a door or a tool keeps its
 * own refusal, "Birth date needed" (AGE-5), held by AgreementAndAgeCheckTest.
 */
final class NoDateOfBirthRegistrationTest extends RegistrationsTestCase
{
    public function test_a_person_with_no_date_of_birth_registers_where_children_are_kept_out(): void
    {
        $session = $this->sessionWithAgeLines([['fromAge' => 0, 'line' => AgeLine::NotAtAll], ['fromAge' => 16, 'line' => AgeLine::NotAtAll], ['fromAge' => 18, 'line' => AgeLine::Alone]], $this->at(10));

        $made = $this->registrations->attempt($session, $this->undated());

        $this->assertInstanceOf(RegistrationsMade::class, $made, 'No date of birth on record is taken as the oldest band.');
    }

    public function test_a_person_with_no_date_of_birth_is_refused_where_the_oldest_band_is(): void
    {
        $session = $this->sessionWithAgeLines([['fromAge' => 0, 'line' => AgeLine::Alone], ['fromAge' => 18, 'line' => AgeLine::NotAtAll]], $this->at(10));

        $refused = $this->registrations->attempt($session, $this->undated());

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(['ageLineExcludes', 'This event is not open to people of your age on the day it starts.'], [$refused->code->value, $refused->message]);
    }

    public function test_a_person_with_no_date_of_birth_is_asked_no_guardian(): void
    {
        $session = $this->sessionWithAgeLines([['fromAge' => 0, 'line' => AgeLine::WithGuardian], ['fromAge' => 18, 'line' => AgeLine::Alone]], $this->at(10));

        $made = $this->registrations->attempt($session, $this->undated());

        $this->assertInstanceOf(RegistrationsMade::class, $made, 'An adult comes alone, so no guardian is asked.');
        $this->assertCount(1, $made->registrations);
    }

    public function test_an_adult_of_the_household_registers_a_person_with_no_date_of_birth_whom_the_read_names_as_able(): void
    {
        $session = $this->sessionWithAgeLines([['fromAge' => 0, 'line' => AgeLine::NotAtAll], ['fromAge' => 18, 'line' => AgeLine::Alone]], $this->at(10));
        ['household' => $household, 'payer' => $payer] = $this->people->household();
        $undated = $this->undated();
        $this->assertTrue($this->app->make(HouseholdRepository::class)->add($household, $undated));

        $others = (array) $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $this->signedIn(person: $payer)[1])->assertStatus(200)->json('yours.others');
        $made = $this->registrations->registered($session, $undated, [], $payer);

        $entry = array_values(array_filter($others, static fn (mixed $other): bool => is_array($other) && ($other['person']['id'] ?? null) === $undated->public_id));
        $this->assertSame([true, null], [$entry[0]['mayRegister'] ?? null, $entry[0]['missing'] ?? null], 'The read names them as one who may be registered.');
        $this->assertSame([$undated->id, $payer->id], [$made->registrations[0]->person_id, $made->registrations[0]->registered_by_person_id]);
    }

    public function test_an_age_saved_as_under_18_with_no_date_of_birth_is_refused_where_the_event_asks_an_age(): void
    {
        $session = $this->sessionWithAgeLines([['fromAge' => 0, 'line' => AgeLine::NotAtAll], ['fromAge' => 18, 'line' => AgeLine::Alone]], $this->at(10));
        $saved = $this->undated('under18');
        $savedAdult = $this->undated('adult');

        $refused = $this->registrations->attempt($session, $saved);
        $made = $this->registrations->attempt($session, $savedAdult);

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(['ageLineExcludes', 'This event depends on age, and your date of birth is not on record. Add it to your profile, then register.'], [$refused->code->value, $refused->message]);
        $this->assertInstanceOf(RegistrationsMade::class, $made, 'An age saved as an adult is the oldest band too.');
    }

    /**
     * A person with no date of birth on record, and the age saved in its place, where one is.
     *
     * @param  ?string  $statedAge  `adult` or `under18`; null for none.
     */
    private function undated(?string $statedAge = null): Person
    {
        $tail = bin2hex(random_bytes(4));
        $person = $this->app->make(PersonRepository::class)->create(new NewPerson(legalName: "Sample Person {$tail}", email: "person-{$tail}@example.org"));
        if ($statedAge !== null) {
            DB::transaction(static function () use ($person, $statedAge): void {
                $person->setAttribute('stated_age', $statedAge);
                $person->save();
            });
        }

        return $this->stored(Person::class)->whereKey($person->id)->sole();
    }
}
