<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Agreements\Agreements;
use App\Contracts\People\PersonRecords;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Http\Requests\People\ChangePersonRequest;
use App\Models\Agreements\Agreement;
use App\Models\Agreements\AgreementSignature;
use App\Models\People\Person;
use App\Models\Registrations\SignatureRequest;
use App\Services\Agreements\AgreementBook;
use App\Support\Agreements\NewAgreement;
use App\Support\People\NewPerson;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A signature request made at onboarding for a person under 18, and for a person whose age is not on
 * record (docs/design.md MEM-22, AGR-8): the full set, as it decides who is current. A request is made for
 * a person under 18, and takes their own part and a parent's or guardian's in the name typed, at the place
 * `onboarding`, reading signed once both are there. A person with no age on record is refused, with words
 * that say to save their age first; once the admin saves it, the request is made, for both parts where
 * the age saved is under 18 and for the person's alone where it is 18 or older. One request takes each
 * part once, even where the agreement's signatures run out, and a later request takes a renewal.
 */
final class PersonSignatureRequestMinorTest extends PersonSignatureRequestsTestCase
{
    public function test_a_request_is_made_for_a_person_under_18_and_takes_both_parts_at_onboarding(): void
    {
        ['as' => $as] = $this->onboarding();
        $minor = $this->bornOn(CarbonImmutable::now()->subYears(15)->toDateTimeImmutable());

        $made = $this->pressFor($minor, $as)->assertStatus(201)->assertJsonPath('status', 'open')->assertJsonPath('stillToSign', ['person', 'guardian']);
        $this->signFor($made, ['nameAsSigned' => 'Any Parent Typed', 'signer' => 'guardian'])->assertStatus(200)->assertJsonPath('status', 'open')->assertJsonPath('stillToSign', ['person']);
        $this->assertFalse($this->isCurrent($minor));
        $this->signFor($made, ['nameAsSigned' => $minor->display_name, 'signer' => 'person'])->assertStatus(200)->assertJsonPath('status', 'signed')->assertJsonPath('stillToSign', []);

        $this->assertTrue($this->isCurrent($minor));
        $parts = $this->stored(AgreementSignature::class)->where('signature_request_id', $this->storedRequest($made)->id)->orderBy('id')->get();
        $this->assertSame([['Any Parent Typed', true], [$minor->display_name, false]], $parts->map(static fn (AgreementSignature $part): array => [$part->name_as_signed, $part->signed_by_guardian_not_on_record])->all());
        $this->assertSame([AgreementSigningPlace::Onboarding, AgreementSigningPlace::Onboarding], $parts->map(static fn (AgreementSignature $part): AgreementSigningPlace => $part->place)->all());
        $this->signFor($made, ['signer' => 'person'])->assertStatus(422)->assertJsonPath('error.code', 'signatureRequestRefused');
    }

    public function test_a_part_left_unsaid_at_onboarding_is_refused_and_an_adult_signs_their_own(): void
    {
        ['as' => $as, 'person' => $adult] = $this->onboarding();
        $minor = $this->bornOn(CarbonImmutable::now()->subYears(12)->toDateTimeImmutable());

        $this->signFor($this->pressFor($minor, $as)->assertStatus(201))->assertStatus(422)->assertJsonPath('error.code', 'signerNeeded');
        $forAdult = $this->pressFor($adult, $as)->assertStatus(201)->assertJsonPath('stillToSign', ['person']);
        $this->signFor($forAdult, ['signer' => 'guardian'])->assertStatus(422)->assertJsonPath('error.code', 'notUnder18');
        $this->signFor($forAdult)->assertStatus(200)->assertJsonPath('status', 'signed')->assertJsonPath('stillToSign', []);
    }

    public function test_a_person_with_no_age_on_record_is_refused_until_their_age_is_saved(): void
    {
        ['as' => $as] = $this->onboarding();
        $unknown = $this->noAge();

        $refused = $this->pressFor($unknown, $as)->assertStatus(422)->assertJsonPath('error.code', 'ageNeeded');
        $this->assertSame("Say whether {$unknown->display_name} is 18 or older, or under 18, first.", $refused->json('error.message'));
        $this->pressFor($unknown, $as, ['delivery' => 'email'])->assertStatus(422)->assertJsonPath('error.code', 'ageNeeded');
        $this->assertSame(0, $this->stored(SignatureRequest::class)->where('person_id', $unknown->id)->count(), 'Nothing refused is stored.');

        $this->stateAge($unknown, 'under18', $as)->assertStatus(200)->assertJsonPath('statedAge', 'under18');
        $made = $this->pressFor($unknown, $as)->assertStatus(201)->assertJsonPath('stillToSign', ['person', 'guardian']);
        $this->signFor($made, ['nameAsSigned' => $unknown->display_name, 'signer' => 'person'])->assertStatus(200)->assertJsonPath('status', 'open');

        $adult = $this->noAge();
        $this->stateAge($adult, 'adult', $as)->assertStatus(200)->assertJsonPath('statedAge', 'adult');
        $forAdult = $this->pressFor($adult, $as)->assertStatus(201)->assertJsonPath('stillToSign', ['person']);
        $this->signFor($forAdult)->assertStatus(200)->assertJsonPath('status', 'signed');
        $this->assertTrue($this->isCurrent($adult));
    }

    public function test_one_request_takes_a_guardians_part_once_and_a_later_request_takes_a_renewal(): void
    {
        $made = DB::transaction(fn (): Agreement|Refusal => $this->app->make(AgreementBook::class)->create(new NewAgreement('agreement'.bin2hex(random_bytes(5)), 'Waiver', 'The waiver text.', false, 365)));
        $this->assertInstanceOf(Agreement::class, $made);
        $this->agreement = $made;
        ['as' => $as] = $this->onboarding();
        $minor = $this->bornOn(CarbonImmutable::now()->subYears(15)->toDateTimeImmutable());
        $first = $this->pressFor($minor, $as)->assertStatus(201);
        $this->signFor($first, ['nameAsSigned' => 'First Parent', 'signer' => 'guardian'])->assertStatus(200)->assertJsonPath('status', 'open');

        $this->signFor($first, ['nameAsSigned' => 'Other Parent', 'signer' => 'guardian'])
            ->assertStatus(409)->assertJsonPath('error.code', 'alreadySigned')->assertJsonPath('error.message', 'A parent or guardian has signed this already.');
        $this->assertSame(1, $this->stored(AgreementSignature::class)->where('signature_request_id', $this->storedRequest($first)->id)->count());

        $later = $this->pressFor($minor, $as)->assertStatus(201);
        $this->signFor($later, ['nameAsSigned' => 'Other Parent', 'signer' => 'guardian'])->assertStatus(200)->assertJsonPath('status', 'open');
        $this->assertSame(2, $this->stored(AgreementSignature::class)->where('person_id', $minor->id)->count());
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
     * Save the age a person is said to be, as the onboarding tool does.
     *
     * @param  Person  $person  The person.
     * @param  string  $statedAge  `adult` or `under18`.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function stateAge(Person $person, string $statedAge, array $as): TestResponse
    {
        $response = $this->callOperation('PATCH', '/api/v1/people/'.$person->public_id, ['statedAge' => $statedAge], $as);
        $this->app->forgetInstance(ChangePersonRequest::class);

        return $response;
    }

    /**
     * Whether a person is current in the agreement now.
     *
     * @param  Person  $person  The person.
     */
    private function isCurrent(Person $person): bool
    {
        return $this->app->make(Agreements::class)->isCurrent($person, $this->agreement, CarbonImmutable::now()->toDateTimeImmutable());
    }
}
