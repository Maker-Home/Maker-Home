<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Agreements\AgreementRepository;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Models\Agreements\AgreementSignature;
use App\Models\People\Person;
use App\Models\Registrations\SignatureRequest;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Agreements\GuardianNotOnRecordColumn;
use App\Services\Audit\MigrationWindow;
use App\Services\Memberships\MembershipDays;
use App\Support\Agreements\RecordSignatureRequest;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Tests\Support\Agreements\TestAgreements;

/**
 * A person under 18 signed for at the door (docs/design.md AGR-6, AGR-8, AGE-7): the full set, since it
 * decides who is current in the agreement. Through a signature request a parent or guardian signs their part
 * in the name they type, with no guardian on record named, and the signature is marked so. Once the
 * person's own is signed too, through the same request, they are current, so they are checked in, and it
 * stops counting on their eighteenth birthday as a guardian's does.
 * A minor with a guardian on record is signed for the same way, and the guardian's own signing is as it
 * was. The mark is refused from every other way of signing, and the day by which everyone signs again
 * holds for it as for any signature. While the column's migration is pending, signing and who is
 * current are as they were.
 */
final class SignatureRequestMinorTest extends SignatureRequestsTestCase
{
    public function test_a_minor_with_no_guardian_on_record_is_signed_for_with_a_typed_name_is_current_and_checked_in(): void
    {
        $minor = $this->bornOn(CarbonImmutable::now()->subYears(15));
        $at = $this->arrivedWaiting($minor);
        $made = $this->press($at['checkInId'], $at['as'])->assertStatus(201)->assertJsonPath('stillToSign', ['person', 'guardian']);

        $this->sign($made, ['nameAsSigned' => 'Any Parent Typed', 'signer' => 'guardian'])->assertStatus(200)->assertJsonPath('status', 'open')->assertJsonPath('stillToSign', ['person']);

        $signature = $this->theirAtTheDoor($minor);
        $this->assertSame([null, true, 'Any Parent Typed'], [$signature->guardian_person_id, $signature->signed_by_guardian_not_on_record, $signature->name_as_signed]);
        $this->assertFalse($this->isCurrent($minor), 'The guardian\'s part alone.');
        $this->deliverSignatureHooks($minor);
        $this->assertNull($this->checkInNow($at['checkInId'])->checked_in_at, 'Not checked in on the guardian\'s part alone.');

        $this->sign($made, ['nameAsSigned' => $minor->display_name, 'signer' => 'person'])->assertStatus(200)->assertJsonPath('status', 'signed')->assertJsonPath('stillToSign', []);
        $this->assertTrue($this->isCurrent($minor));
        $this->deliverSignatureHooks($minor);
        $this->assertNotNull($this->checkInNow($at['checkInId'])->checked_in_at, 'Checked in once both have signed.');
    }

    public function test_the_signature_stops_counting_on_the_eighteenth_birthday(): void
    {
        // The class meets in three days; the person turns 18 five days after that.
        $minor = $this->bornOn(CarbonImmutable::now()->addDays(8)->subYears(18));
        $at = $this->arrivedWaiting($minor);
        $this->sign($this->press($at['checkInId'], $at['as'])->assertStatus(201), ['signer' => 'guardian'])->assertStatus(200);
        $this->signAgreement($minor);
        $this->assertTrue($this->isCurrent($minor));

        $this->travelTo(CarbonImmutable::now()->addDays(4));
        $this->assertTrue($this->isCurrent($minor), 'The day before the birthday.');
        $this->travelTo(CarbonImmutable::now()->addDays(2));
        $this->assertFalse($this->isCurrent($minor), 'From the eighteenth birthday they sign for themselves.');
    }

    public function test_a_minor_with_a_guardian_on_record_is_signed_for_the_same_way_and_the_guardians_signing_is_as_it_was(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(15);
        $at = $this->arrivedWaiting($minor);
        $this->sign($this->press($at['checkInId'], $at['as'])->assertStatus(201), ['nameAsSigned' => 'Someone Else Typed', 'signer' => 'guardian'])->assertStatus(200);
        $signature = $this->theirAtTheDoor($minor);
        $this->assertSame([null, true], [$signature->guardian_person_id, $signature->signed_by_guardian_not_on_record], 'The typed name is compared with nobody on record.');
        $this->signAgreement($minor);
        $this->assertTrue($this->isCurrent($minor));

        $this->newAgreement();
        $this->signAgreement($minor);
        $this->signAgreement($minor, $guardian);
        $own = $this->stored(AgreementSignature::class)->where('person_id', $minor->id)->where('place', AgreementSigningPlace::Portal->value)->whereNotNull('guardian_person_id')->sole();
        $this->assertSame([$guardian->id, false], [$own->guardian_person_id, $own->signed_by_guardian_not_on_record]);
        $this->assertTrue($this->isCurrent($minor));
    }

    public function test_the_mark_is_refused_from_every_other_way_of_signing_and_for_an_adult(): void
    {
        $minor = $this->bornOn(CarbonImmutable::now()->subYears(15));
        $at = $this->arrivedWaiting($minor);
        $made = $this->press($at['checkInId'], $at['as'])->assertStatus(201);
        $requestKey = $this->stored(SignatureRequest::class)->where('public_id', (string) $made->json('id'))->sole()->id;
        $version = $this->app->make(TestAgreements::class)->currentVersions([$this->placeAgreement])[$this->placeAgreement->id];
        $adult = $this->member(null);
        $guardian = $this->people->withSignIn();

        $cases = [
            'the portal' => [$minor, AgreementSigningPlace::Portal, null, null],
            'a handed-over screen' => [$minor, AgreementSigningPlace::HandOver, null, null],
            'a purchase\'s agreements' => [$minor, AgreementSigningPlace::Registering, null, null],
            'joining' => [$minor, AgreementSigningPlace::Joining, null, null],
            'the check-in with no request' => [$minor, AgreementSigningPlace::CheckIn, null, null],
            'a request naming a guardian too' => [$minor, AgreementSigningPlace::CheckIn, $requestKey, $guardian],
            'an adult through a request' => [$adult, AgreementSigningPlace::CheckIn, $requestKey, null],
        ];
        foreach ($cases as $what => [$person, $place, $key, $named]) {
            $answer = DB::transaction(fn (): AgreementSignature|Refusal => $this->app->make(AgreementRepository::class)->recordSignature(new RecordSignatureRequest($version, $person, 'Any Name', $place, $named, null, $key, guardianNotOnRecord: true)));
            $this->assertInstanceOf(Refusal::class, $answer, $what);
            $this->assertSame('guardianNeeded', $answer->code->value, $what);
        }
        $this->assertSame(0, $this->stored(AgreementSignature::class)->where('signed_by_guardian_not_on_record', true)->whereIn('person_id', [$minor->id, $adult->id])->count());
        ['guardian' => $parent, 'minor' => $child] = $this->people->guardianAndMinor(15);
        $this->callOperation('POST', '/api/v1/people/'.$child->public_id.'/agreementSignatures', ['documentId' => $this->placeAgreement->public_id, 'versionNumber' => $version->number, 'nameAsSigned' => 'Any Name', 'guardianNotOnRecord' => true], [...$this->signedIn(person: $parent)[1], 'Idempotency-Key' => 'sign-'.$this->unknownId()->value])
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
    }

    public function test_the_day_to_sign_again_by_holds_for_it_as_for_any_signature(): void
    {
        $minor = $this->bornOn(CarbonImmutable::now()->subYears(15));
        $at = $this->arrivedWaiting($minor);
        $this->sign($this->press($at['checkInId'], $at['as'])->assertStatus(201), ['signer' => 'guardian'])->assertStatus(200);
        $this->signAgreement($minor);
        $day = $this->app->make(MembershipDays::class)->dayOf(CarbonImmutable::now()->addDays(2));
        $this->app->make(TestAgreements::class)->publish($this->placeAgreement, 'The second text.', $day);

        $this->assertTrue($this->isCurrent($minor), 'Before the day.');
        $this->travelTo(CarbonImmutable::now()->addDays(2)->addHour());
        $this->assertFalse($this->isCurrent($minor), 'From the day, the earlier version no longer counts.');
    }

    public function test_while_the_column_is_pending_a_signature_is_recorded_and_judged_as_before(): void
    {
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(15);
        $adult = $this->people->withSignIn();
        $version = $this->app->make(TestAgreements::class)->currentVersions([$this->placeAgreement])[$this->placeAgreement->id];

        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE agreement_signatures DROP COLUMN signed_by_guardian_not_on_record');
            });
            $signatures = $this->app->make(AgreementSignatures::class, ['notOnRecord' => new GuardianNotOnRecordColumn($this->app->make(ConnectionResolverInterface::class))]);

            $this->assertInstanceOf(AgreementSignature::class, $signatures->recordSignature(new RecordSignatureRequest($version, $adult, $adult->display_name, AgreementSigningPlace::Portal)));
            $this->assertInstanceOf(AgreementSignature::class, $signatures->recordSignature(new RecordSignatureRequest($version, $minor, $guardian->display_name, AgreementSigningPlace::Portal, $guardian)));
            $this->assertInstanceOf(AgreementSignature::class, $signatures->recordSignature(new RecordSignatureRequest($version, $minor, $minor->display_name, AgreementSigningPlace::Portal)));
            $now = CarbonImmutable::now()->toDateTimeImmutable();
            $this->assertTrue($signatures->isCurrent($adult, $this->placeAgreement, $now));
            $this->assertTrue($signatures->isCurrent($minor, $this->placeAgreement, $now));
            $this->assertInstanceOf(Refusal::class, $signatures->recordSignature(new RecordSignatureRequest($version, $minor, 'Any Name', AgreementSigningPlace::CheckIn, null, null, 1, guardianNotOnRecord: true)), 'No mark is kept without its column.');
        } finally {
            DB::rollBack();
        }
    }

    /**
     * The one signature of a person given at the door.
     *
     * @param  Person  $person  Whom it is for.
     */
    private function theirAtTheDoor(Person $person): AgreementSignature
    {
        return $this->stored(AgreementSignature::class)->where('person_id', $person->id)->where('place', AgreementSigningPlace::CheckIn->value)->sole();
    }

    /**
     * Whether a person is current in the agreement now.
     *
     * @param  Person  $person  The person.
     */
    private function isCurrent(Person $person): bool
    {
        return $this->app->make(AgreementRepository::class)->isCurrent($person, $this->placeAgreement, CarbonImmutable::now()->toDateTimeImmutable());
    }
}
