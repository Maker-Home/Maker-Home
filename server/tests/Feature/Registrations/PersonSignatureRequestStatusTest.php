<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Agreements\AgreementRepository;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRepository;
use App\Contracts\People\SuspensionRepository;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Models\Agreements\AgreementSignature;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleGrantService;
use App\Support\ActedBy;
use App\Support\Agreements\RecordSignatureRequest;
use App\Support\People\NewPerson;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Agreements\TestAgreements;

/**
 * Where a signature request made for a person stands (docs/design.md MEM-22, AGR-6): open from the press,
 * and ended once it runs out, once the person is current in its agreement another way, once its maker's
 * role is taken or they are suspended, once a newer code is made for the person and agreement, and once
 * the person is merged away. It has no day rule. A check-in's request is made, and merged, as before.
 */
final class PersonSignatureRequestStatusTest extends PersonSignatureRequestsTestCase
{
    public function test_the_clock_ends_it_and_no_day_does(): void
    {
        ['as' => $as, 'person' => $person] = $this->onboarding();
        $made = $this->pressFor($person, $as)->assertStatus(201);
        $this->travelTo(CarbonImmutable::now()->addSeconds(599));
        $this->assertSame('open', $this->statusOf($made));
        $this->travelTo(CarbonImmutable::now()->addSeconds(2));
        $this->assertSame('ended', $this->statusOf($made));
        $this->assertSame('signatureRequestRefused', $this->signFor($made)->assertStatus(422)->json('error.code'));

        $link = $this->emailFor($person, $as)->assertStatus(201);
        $this->travelTo(CarbonImmutable::now()->addHours(20));
        [, $staff] = $this->holding('Membership');
        $this->assertSame('open', $this->read((string) $link->json('id'), null, $staff)->assertStatus(200)->json('status'), 'Past midnight it stands.');
    }

    public function test_a_paper_signature_ends_it(): void
    {
        ['as' => $as, 'person' => $person] = $this->onboarding();
        $made = $this->pressFor($person, $as)->assertStatus(201);
        $version = $this->app->make(TestAgreements::class)->currentVersions([$this->agreement])[$this->agreement->id];
        $signed = DB::transaction(fn (): object => $this->app->make(AgreementRepository::class)->recordSignature(new RecordSignatureRequest($version, $person, $person->display_name, AgreementSigningPlace::Paper, signedAt: CarbonImmutable::now()->toDateTimeImmutable())));
        $this->assertInstanceOf(AgreementSignature::class, $signed);

        $this->assertSame('ended', $this->statusOf($made));
        $this->assertSame('signatureRequestRefused', $this->signFor($made)->json('error.code'));
    }

    public function test_its_makers_role_taken_or_the_maker_suspended_ends_it(): void
    {
        ['admin' => $admin, 'as' => $as, 'person' => $person] = $this->onboarding();
        $made = $this->pressFor($person, $as)->assertStatus(201);
        foreach ($this->stored(RoleGrant::class)->where('person_id', $admin->id)->get() as $grant) {
            $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->changeEnd($grant, CarbonImmutable::now()->subSecond(), ActedBy::system()));
        }
        $this->assertSame('ended', $this->statusOf($made), 'The role taken.');

        ['admin' => $suspended, 'as' => $theirs, 'person' => $other] = $this->onboarding();
        $code = $this->pressFor($other, $theirs)->assertStatus(201);
        $this->assertSame('open', $this->statusOf($code));
        $this->app->make(SuspensionRepository::class)->suspend($suspended, 'For the test.', ActedBy::person($this->people->withSignIn()));
        $this->assertSame('ended', $this->statusOf($code), 'Suspended.');
        $this->assertSame('signatureRequestRefused', $this->signFor($code)->json('error.code'));
    }

    public function test_a_newer_code_for_the_person_and_agreement_ends_the_earlier_one_alone(): void
    {
        $person = $this->member(null);
        $at = $this->arrivedWaiting($person);
        [, $as] = $this->holding('Membership');
        $first = $this->pressFor($person, $as)->assertStatus(201);
        $link = $this->emailFor($person, $as)->assertStatus(201);
        $checkInCode = $this->press($at['checkInId'], $at['as'])->assertStatus(201);
        $this->assertSame('open', $this->statusOf($first), 'A check-in\'s code is not one made for a person.');

        $second = $this->pressFor($person, $as)->assertStatus(201);

        $this->assertSame('ended', $this->statusOf($first));
        $this->assertSame('open', $this->statusOf($second));
        $this->assertSame('open', $this->statusOf($checkInCode));
        [, $staff] = $this->holding('Membership');
        $this->assertSame('open', $this->read((string) $link->json('id'), null, $staff)->json('status'), 'A link is no code.');
    }

    public function test_the_person_merged_away_ends_it_and_a_check_ins_request_follows_its_registration(): void
    {
        ['as' => $as, 'person' => $person] = $this->onboarding();
        $made = $this->pressFor($person, $as)->assertStatus(201);
        $at = $this->arrivedWaiting();
        $ofCheckIn = $this->press($at['checkInId'], $at['as'])->assertStatus(201);
        $records = $this->app->make(PersonRepository::class);
        $kept = $records->create(new NewPerson(legalName: 'Sample Kept '.bin2hex(random_bytes(3))));
        $keptToo = $records->create(new NewPerson(legalName: 'Sample Kept '.bin2hex(random_bytes(3))));

        $merged = $this->app->make(PersonMerger::class)->merge($kept, $person, $person);
        $this->assertInstanceOf(Person::class, $merged, $merged instanceof Refusal ? $merged->devMessage : '');
        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($keptToo, $at['person'], $at['person']));

        $this->assertSame('ended', $this->statusOf($made));
        $this->assertSame($person->id, $this->storedRequest($made)->person_id, 'It keeps the person it was made for.');
        $this->assertSame($keptToo->id, $this->storedRequest($ofCheckIn)->person_id, 'A check-in\'s request follows its registration.');
        $this->assertSame('signatureRequestRefused', $this->signFor($made)->json('error.code'));
    }

    public function test_a_check_ins_request_names_its_person_and_its_agreement(): void
    {
        $at = $this->arrivedWaiting();
        $made = $this->press($at['checkInId'], $at['as'])->assertStatus(201);
        $link = $this->email($at['checkInId'], $at['as'])->assertStatus(201);
        foreach ([$made, $link] as $answer) {
            $stored = $this->storedRequest($answer);
            $this->assertSame([$at['person']->id, $this->placeAgreement->id], [$stored->person_id, $stored->document_id]);
        }
    }
}
