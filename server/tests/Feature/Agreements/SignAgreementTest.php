<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Catalogue\TokenScope;
use App\Models\Agreements\AgreementSignature;
use App\Models\Agreements\AgreementVersion;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Support\Agreements\SignatureToRecord;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Signing an agreement and reading where a person stands in each (docs/design.md AGR-2, AGR-3, AGR-5,
 * AGR-8, AGE-7): a person signs the current version for themselves, a guardian on record signs for a
 * child and nobody else does, a version that is not the current one is refused, a repeat with the same
 * key signs once, and a signature rolled back leaves no row and no hook. Being current is derived: a
 * guardian's signature stops counting on the eighteenth birthday, and one that runs out stops counting
 * when it does.
 */
final class SignAgreementTest extends AgreementsTestCase
{
    public function test_a_person_signs_the_current_version_for_themselves_and_reads_that_they_are_current(): void
    {
        $agreement = $this->agreement();
        [$person, $as] = $this->signedIn();

        $response = $this->callOperation('POST', "/api/v1/people/{$person->public_id}/agreementSignatures", ['agreementKey' => $agreement->key, 'versionNumber' => 1, 'nameAsSigned' => 'Sample Signer'], $as);

        $response->assertStatus(201);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(['id', 'personId', 'agreementKey', 'versionNumber', 'guardianPersonId', 'place', 'nameAsSigned', 'signedAt'], array_keys((array) $response->json()));
        $response->assertJsonPath('personId', $person->public_id)->assertJsonPath('guardianPersonId', null)->assertJsonPath('place', 'portal')->assertJsonPath('nameAsSigned', 'Sample Signer');
        $signatureId = (string) $response->json('id');
        $this->assertSame(1, $this->hooksWith('agreement.signed', 'signatureId', $signatureId));
        $entry = DB::table('audit_entries')->where('record_kind', 'agreementSignature')->where('record_public_id', $signatureId)->sole();
        $this->assertSame(['created', 'signAgreement'], [$entry->action, $entry->operation_id]);

        $list = $this->callOperation('GET', "/api/v1/people/{$person->public_id}/agreements?limit=200", headers: $as)->assertStatus(200);
        $this->assertSame('no-store', $list->headers->get('Cache-Control'));
        $mine = collect((array) $list->json('items'))->firstWhere('agreementKey', $agreement->key);
        $this->assertSame(['personId', 'agreementKey', 'name', 'currentVersionNumber', 'current', 'signatures'], array_keys($mine));
        $this->assertTrue($mine['current']);
        $this->assertSame($signatureId, $mine['signatures'][0]['id']);
        $this->callOperation('GET', "/api/v1/people/{$person->public_id}/agreements?detail=all", headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['detail']]]);
    }

    public function test_a_repeat_with_the_same_idempotency_key_signs_once(): void
    {
        $agreement = $this->agreement();
        [$person, $as] = $this->signedIn();
        $headers = [...$as, 'Idempotency-Key' => 'sign-'.$this->unknownId()->value];
        $body = ['agreementKey' => $agreement->key, 'versionNumber' => 1, 'nameAsSigned' => 'Sample Signer'];

        $first = $this->callOperation('POST', "/api/v1/people/{$person->public_id}/agreementSignatures", $body, $headers)->assertStatus(201);
        $again = $this->callOperation('POST', "/api/v1/people/{$person->public_id}/agreementSignatures", $body, $headers)->assertStatus(201);

        $this->assertSame($first->json('id'), $again->json('id'));
        $this->assertSame(1, $this->stored(AgreementSignature::class)->where('person_id', $person->id)->count());
        $this->assertSame(1, $this->hooksWith('agreement.signed', 'personId', $person->public_id));
    }

    public function test_a_version_that_is_not_current_an_unknown_agreement_and_an_undeclared_field_are_refused_and_sign_nothing(): void
    {
        $agreement = $this->agreement();
        $this->book->publish($agreement, 'The second text.');
        [$person, $as] = $this->signedIn();
        $path = "/api/v1/people/{$person->public_id}/agreementSignatures";

        $this->callOperation('POST', $path, ['agreementKey' => $agreement->key, 'versionNumber' => 1, 'nameAsSigned' => 'Sample Signer'], $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'versionNotCurrent')->assertJsonStructure(['error' => ['fields' => ['versionNumber']]]);
        $this->callOperation('POST', $path, ['agreementKey' => $agreement->key, 'versionNumber' => 7, 'nameAsSigned' => 'Sample Signer'], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperation('POST', $path, ['agreementKey' => 'noSuchAgreement', 'versionNumber' => 1, 'nameAsSigned' => 'Sample Signer'], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperation('POST', $path, ['agreementKey' => $agreement->key, 'versionNumber' => 2, 'nameAsSigned' => 'Sample Signer', 'signedAt' => $this->now()->format(DATE_ATOM)], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['signedAt']]]);

        $this->assertSame(0, $this->stored(AgreementSignature::class)->where('person_id', $person->id)->count());
        $this->assertSame(0, $this->hooksWith('agreement.signed', 'personId', $person->public_id));
    }

    public function test_a_guardian_signs_for_a_child_and_nobody_else_does(): void
    {
        $agreement = $this->agreement();
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor();
        [, $asGuardian] = $this->signedIn(person: $guardian);
        [, $asMinor] = $this->signedIn(person: $minor);
        [, $asStranger] = $this->signedIn();
        [, $guardianPersonal] = $this->signedIn(scope: TokenScope::PersonalToken, person: $guardian);
        $path = "/api/v1/people/{$minor->public_id}/agreementSignatures";
        $body = ['agreementKey' => $agreement->key, 'versionNumber' => 1, 'nameAsSigned' => 'Sample Guardian'];

        $this->callOperation('POST', $path, $body, $asMinor)->assertStatus(422)->assertJsonPath('error.code', 'guardianNeeded');
        $hidden = $this->callOperation('POST', $path, $body, $asStranger)->assertStatus(404);
        $this->assertSame($hidden->getContent(), $this->callOperation('POST', '/api/v1/people/'.$this->unknownId()->value.'/agreementSignatures', $body, $asStranger)->assertStatus(404)->getContent());
        $this->callOperation('POST', $path, ['undeclared' => true], $asStranger)->assertStatus(404);
        $this->callOperation('POST', $path, $body, $guardianPersonal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('GET', "/api/v1/people/{$minor->public_id}/agreements", headers: $guardianPersonal)->assertStatus(404);
        $this->callOperation('GET', "/api/v1/people/{$minor->public_id}/agreements", headers: $asStranger)->assertStatus(404);
        $this->assertSame(0, $this->stored(AgreementSignature::class)->where('person_id', $minor->id)->count());

        $signed = $this->callOperation('POST', $path, $body, $asGuardian)->assertStatus(201);

        $signed->assertJsonPath('personId', $minor->public_id)->assertJsonPath('guardianPersonId', $guardian->public_id);
        $this->callOperation('GET', "/api/v1/people/{$minor->public_id}/agreements?limit=200", headers: $asGuardian)->assertStatus(200);
        $this->assertTrue($this->signatures->isCurrent($minor, $agreement, $this->now()));
        $this->assertFalse($this->signatures->isCurrent($guardian, $agreement, $this->now()), 'Signing for a child signs nothing for the guardian.');
    }

    public function test_an_adult_is_signed_for_by_nobody_else_and_a_guardian_only_for_their_own_child(): void
    {
        $agreement = $this->agreement();
        $adult = $this->people->person();
        ['guardian' => $guardian] = $this->people->guardianAndMinor();
        $otherChild = $this->people->person(9);
        $version = $this->currentOf($agreement);

        foreach ([[$adult, $guardian], [$otherChild, $guardian], [$otherChild, null]] as [$for, $by]) {
            $answer = DB::transaction(fn (): object => $this->signatures->record(new SignatureToRecord($version, $for, 'Sample Name', AgreementSigningPlace::Portal, $by)));
            $this->assertNotInstanceOf(AgreementSignature::class, $answer);
            $this->assertSame('guardianNeeded', $answer->code->value);
        }
        $this->assertSame(0, $this->stored(AgreementSignature::class)->whereIn('person_id', [$adult->id, $otherChild->id])->count());
    }

    public function test_a_signature_rolled_back_leaves_no_row_and_no_hook(): void
    {
        $agreement = $this->agreement();
        $person = $this->people->person();

        try {
            DB::transaction(function () use ($agreement, $person): void {
                $this->signatures->record(new SignatureToRecord($this->currentOf($agreement), $person, 'Sample Name', AgreementSigningPlace::Joining));
                throw new \RuntimeException('The join it belonged to failed.');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame(0, $this->stored(AgreementSignature::class)->where('person_id', $person->id)->count());
        $this->assertSame(0, $this->hooksWith('agreement.signed', 'personId', $person->public_id));
        $this->assertThrows(fn (): object => $this->signatures->record(new SignatureToRecord($this->currentOf($agreement), $person, 'Sample Name', AgreementSigningPlace::Portal)), \LogicException::class);
    }

    public function test_a_guardians_signature_stops_counting_on_the_eighteenth_birthday(): void
    {
        $agreement = $this->agreement();
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(17);
        $this->sign($agreement, $minor, $guardian);
        $this->assertTrue($this->signatures->isCurrent($minor, $agreement, $this->now()));
        $this->assertNotContains($this->currentOf($agreement)->id, $this->versionsToSign($minor));

        $this->travelTo(CarbonImmutable::now()->addYearNoOverflow()->addDay());

        $this->assertFalse($this->signatures->isCurrent($minor, $agreement, $this->now()));
        $this->assertContains($this->currentOf($agreement)->id, $this->versionsToSign($minor));
        $this->sign($agreement, $minor);
        $this->assertTrue($this->signatures->isCurrent($minor, $agreement, $this->now()), 'At 18 they sign for themselves.');
        $this->assertSame(2, $this->stored(AgreementSignature::class)->where('person_id', $minor->id)->count(), 'The guardian\'s signature stays on record.');
    }

    public function test_a_signature_runs_out_only_where_the_agreement_says_so(): void
    {
        $lasting = $this->agreement();
        $expiring = $this->agreement(lifetimeDays: 30);
        $person = $this->people->person();
        $this->sign($lasting, $person);
        $this->sign($expiring, $person);

        $this->travelTo(CarbonImmutable::now()->addDays(29));
        $this->assertTrue($this->signatures->isCurrent($person, $expiring, $this->now()));
        $this->travelTo(CarbonImmutable::now()->addDays(2));

        $this->assertFalse($this->signatures->isCurrent($person, $expiring, $this->now()));
        $this->assertTrue($this->signatures->isCurrent($person, $lasting, $this->now()));
    }

    /**
     * The row keys of the versions a person still has to sign now.
     *
     * @param  Person  $person  The person.
     * @return list<int>
     */
    private function versionsToSign(Person $person): array
    {
        return array_map(static fn (AgreementVersion $version): int => $version->id, $this->signatures->stillToSign($person, $this->now()));
    }

    /**
     * The time now, by the clock the tests move.
     */
    private function now(): \DateTimeImmutable
    {
        return $this->app->make(MembershipDays::class)->now();
    }
}
