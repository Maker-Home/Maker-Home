<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\PersonRepository;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Support\ActedBy;
use App\Support\People\NewPerson;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The parts a signature request's agreement takes for its person (docs/design.md AGR-8, MEM-22):
 * `signers`, `person` alone for an adult and `person` then `guardian` for a person under 18, given beside
 * `stillToSign` whatever is signed, to the holder of the code as to the admin who made it. A request for
 * a person is refused `ageNeeded` exactly where the person's `under18` is null: a child known only by the
 * age band a plan added them as is asked for.
 */
final class SignatureRequestPartsTest extends PersonSignatureRequestsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::now()->startOfSecond());
    }

    public function test_the_parts_are_given_beside_who_still_signs_before_any_part_after_the_guardians_and_after_both(): void
    {
        ['as' => $as, 'person' => $adult] = $this->onboarding();
        $minor = $this->bornOn(CarbonImmutable::now()->subYears(15)->toDateTimeImmutable());

        $forAdult = $this->pressFor($adult, $as)->assertStatus(201)->assertJsonPath('signers', ['person'])->assertJsonPath('stillToSign', ['person']);
        $this->signFor($forAdult)->assertStatus(200)->assertJsonPath('signers', ['person'])->assertJsonPath('stillToSign', []);

        $made = $this->pressFor($minor, $as)->assertStatus(201)->assertJsonPath('signers', ['person', 'guardian'])->assertJsonPath('stillToSign', ['person', 'guardian']);
        $this->signFor($made, ['nameAsSigned' => 'Any Parent Typed', 'signer' => 'guardian'])->assertStatus(200)->assertJsonPath('signers', ['person', 'guardian'])->assertJsonPath('stillToSign', ['person']);
        $this->readWithCode($made)->assertJsonPath('signers', ['person', 'guardian'])->assertJsonPath('stillToSign', ['person']);
        $this->signFor($made, ['nameAsSigned' => $minor->display_name, 'signer' => 'person'])->assertStatus(200)->assertJsonPath('signers', ['person', 'guardian'])->assertJsonPath('stillToSign', []);
        $this->readWithCode($made)->assertJsonPath('status', 'signed')->assertJsonPath('signers', ['person', 'guardian']);
    }

    public function test_age_needed_is_refused_exactly_where_under18_is_null(): void
    {
        ['as' => $as] = $this->onboarding();
        $byBand = $this->onPlan($this->noAge(), 0);
        $unknown = $this->noAge();

        $this->readPerson($byBand, $as)->assertJsonPath('under18', true);
        $this->pressFor($byBand, $as)->assertStatus(201)->assertJsonPath('signers', ['person', 'guardian']);
        $this->readPerson($unknown, $as)->assertJsonPath('under18', null);
        $this->pressFor($unknown, $as)->assertStatus(422)->assertJsonPath('error.code', 'ageNeeded');
    }

    /**
     * Read a request with its code, as its holder does.
     *
     * @param  TestResponse<Response>  $made  The answer of the press that made it.
     * @return TestResponse<Response>
     */
    private function readWithCode(TestResponse $made): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/signatureRequests/'.$made->json('id').'?secret='.urlencode((string) $made->json('secret')))->assertStatus(200);
    }

    /**
     * Read a person.
     *
     * @param  Person  $person  The person.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function readPerson(Person $person, array $as): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $as)->assertStatus(200);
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
     * A person added in an age band to the household of a new payer.
     *
     * @param  Person  $person  The person.
     * @param  int  $ageBand  The age the band starts at.
     */
    private function onPlan(Person $person, int $ageBand): Person
    {
        $payer = $this->people->person(40);
        $households = $this->app->make(HouseholdRepository::class);
        $household = $households->create($payer);
        $this->assertInstanceOf(Household::class, $household);
        $this->assertTrue($households->addToPlan($household, $person, $ageBand, ActedBy::person($payer)));

        return $person;
    }
}
