<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Contracts\People\Guardianships;
use App\Contracts\People\PersonRecords;
use App\Enums\Agreements\AgreementSigner;
use App\Enums\Catalogue\Permission;
use App\Models\Agreements\AgreementSignature;
use App\Models\Documents\Document;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Support\Memberships\MembershipFacts;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Tests\ApiTestCase;

/**
 * A person under 18 is current in an agreement once both have signed, in any order: a parent or guardian,
 * and the person themselves (docs/design.md AGR-8, AGR-3, AGE-7). The full set, since it decides who is
 * checked in, let in and joined. Either signature alone is not enough; the two may be of different
 * versions, and each stops counting from a day to sign again as any signature does. At 18 neither counts
 * and the person signs as an adult. An adult, and a person with no date of birth on record, sign alone.
 * Who still signs and who signed each are derived, and read by whoever reads the person's agreements. A
 * part signed already for the version is refused.
 */
final class MinorSignsBothTest extends AgreementsTestCase
{
    public function test_neither_part_alone_makes_a_minor_current_and_both_do_in_either_order(): void
    {
        $agreement = $this->agreement();
        ['guardian' => $guardian, 'minor' => $guardianFirst] = $this->people->guardianAndMinor(15);
        $ownFirst = $this->people->person(15);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Guardianships::class)->add($guardian, $ownFirst));

        $this->assertSame([false, [AgreementSigner::Person, AgreementSigner::Guardian]], $this->partsOf($guardianFirst, $agreement), 'Neither.');

        $this->sign($agreement, $guardianFirst, $guardian);
        $this->sign($agreement, $ownFirst);
        $this->assertSame([false, [AgreementSigner::Person]], $this->partsOf($guardianFirst, $agreement), 'The guardian\'s alone.');
        $this->assertSame([false, [AgreementSigner::Guardian]], $this->partsOf($ownFirst, $agreement), 'Their own alone.');

        $this->sign($agreement, $guardianFirst);
        $this->sign($agreement, $ownFirst, $guardian);

        $this->assertSame([true, []], $this->partsOf($guardianFirst, $agreement));
        $this->assertSame([true, []], $this->partsOf($ownFirst, $agreement));
        $this->assertSame([$guardianFirst->id => true, $ownFirst->id => true], $this->signatures->currentOfEach([$guardianFirst, $ownFirst], $agreement, $this->now()));
    }

    public function test_the_two_parts_may_be_of_different_versions_and_a_part_of_a_version_a_day_to_sign_again_has_passed_counts_no_more(): void
    {
        $agreement = $this->agreement();
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(15);
        $this->sign($agreement, $minor, $guardian);
        $this->book->publish($agreement, 'The second text.');
        $this->sign($agreement, $minor);
        $this->assertSame([true, []], $this->partsOf($minor, $agreement), 'The guardian\'s of version 1 and their own of version 2.');

        $day = MembershipFacts::addDays($this->app->make(MembershipDays::class)->today(), 2);
        $this->book->publish($agreement, 'The third text.', $day);
        $this->assertSame([true, []], $this->partsOf($minor, $agreement), 'Before the day.');
        $this->assertSame($day, $this->signatures->statesOf($minor, [$agreement], $this->now())[0]->signAgainBy);
        $this->assertSame($day, $this->signatures->askedToSignAgain([$minor], $agreement, $this->now())[$minor->id]['signAgainBy'] ?? null, 'A current minor is asked to sign again too.');

        $this->travelTo(CarbonImmutable::now()->addDays(2)->addHour());
        $this->assertSame([false, [AgreementSigner::Person, AgreementSigner::Guardian]], $this->partsOf($minor, $agreement), 'From the day, neither earlier part counts.');
        $this->sign($agreement, $minor, $guardian);
        $this->assertSame([false, [AgreementSigner::Person]], $this->partsOf($minor, $agreement), 'One part of the new version.');
        $this->sign($agreement, $minor);
        $this->assertSame([true, []], $this->partsOf($minor, $agreement));
    }

    public function test_at_18_neither_part_counts_and_the_person_signs_as_an_adult(): void
    {
        $agreement = $this->agreement();
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(17);
        $this->sign($agreement, $minor, $guardian);
        $this->sign($agreement, $minor);
        ['lastBefore' => $lastBefore, 'first' => $first] = $this->eighteenthBirthday($minor);

        $this->travelTo($lastBefore);
        $this->assertSame([true, []], $this->partsOf($minor, $agreement));
        $this->travelTo($first);

        $this->assertSame([false, [AgreementSigner::Person]], $this->partsOf($minor, $agreement), 'Neither counts; they sign alone.');
        $this->sign($agreement, $minor);
        $this->assertSame([true, []], $this->partsOf($minor, $agreement));
    }

    public function test_an_adult_and_a_person_with_no_date_of_birth_sign_alone(): void
    {
        $agreement = $this->agreement();
        $adult = $this->people->person();
        $unknown = $this->app->make(PersonRecords::class)->correctDateOfBirth($this->people->person(), null);
        $this->assertSame([false, [AgreementSigner::Person]], $this->partsOf($adult, $agreement));

        $this->sign($agreement, $adult);
        $this->sign($agreement, $unknown);

        $this->assertSame([true, []], $this->partsOf($adult, $agreement));
        $this->assertSame([true, []], $this->partsOf($unknown, $agreement), 'With no date of birth, nothing says they are under 18.');
    }

    public function test_a_part_signed_already_for_the_version_is_refused_with_who_signed_it_and_a_new_version_is_signed_ahead(): void
    {
        $agreement = $this->agreement();
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(15);
        [, $asGuardian] = $this->signedIn(person: $guardian);
        [, $asMinor] = $this->signedIn(person: $minor);
        [$adult, $asAdult] = $this->signedIn();
        $body = ['documentId' => $agreement->public_id, 'versionNumber' => 1, 'nameAsSigned' => 'Sample Signer'];

        $this->callOperation('POST', $this->signPath($minor), $body, $asGuardian)->assertStatus(201)->assertJsonPath('signer', 'guardian');
        $this->callOperation('POST', $this->signPath($minor), $body, $asGuardian)->assertStatus(409)
            ->assertJsonPath('error.code', 'alreadySigned')->assertJsonPath('error.message', "{$guardian->display_name} has signed this already.");
        $this->callOperation('POST', $this->signPath($minor), $body, $asMinor)->assertStatus(201)->assertJsonPath('signer', 'person');
        $this->callOperation('POST', $this->signPath($minor), $body, $asMinor)->assertStatus(409)
            ->assertJsonPath('error.code', 'alreadySigned')->assertJsonPath('error.message', "{$minor->display_name} has signed this already.");
        $this->callOperation('POST', $this->signPath($adult), $body, $asAdult)->assertStatus(201);
        $this->callOperation('POST', $this->signPath($adult), $body, $asAdult)->assertStatus(409)->assertJsonPath('error.code', 'alreadySigned');
        $this->assertSame(2, $this->stored(AgreementSignature::class)->where('person_id', $minor->id)->count());
        $this->assertSame(1, $this->stored(AgreementSignature::class)->where('person_id', $adult->id)->count());

        $this->book->publish($agreement, 'The second text.');
        $this->callOperation('POST', $this->signPath($adult), [...$body, 'versionNumber' => 2], $asAdult)->assertStatus(201);
        $this->callOperation('POST', $this->signPath($minor), [...$body, 'versionNumber' => 2], $asMinor)->assertStatus(201);
    }

    public function test_where_signatures_run_out_each_part_is_renewed_ahead_as_an_adults_signature_is(): void
    {
        $agreement = $this->agreement(lifetimeDays: 30);
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(15);
        [, $asGuardian] = $this->signedIn(person: $guardian);
        [, $asMinor] = $this->signedIn(person: $minor);
        [$adult, $asAdult] = $this->signedIn();
        $body = ['documentId' => $agreement->public_id, 'versionNumber' => 1, 'nameAsSigned' => 'Sample Signer'];
        foreach ([[$minor, $asGuardian], [$minor, $asMinor], [$adult, $asAdult]] as [$for, $as]) {
            $this->callOperation('POST', $this->signPath($for), $body, $as)->assertStatus(201);
        }

        $this->travelTo(CarbonImmutable::now()->addDays(29));
        foreach ([[$minor, $asGuardian, 'guardian'], [$minor, $asMinor, 'person'], [$adult, $asAdult, 'person']] as [$for, $as, $signer]) {
            $this->callOperation('POST', $this->signPath($for), $body, $as)->assertStatus(201)->assertJsonPath('signer', $signer);
        }
        $this->travelTo(CarbonImmutable::now()->addDays(2));

        $this->assertSame([true, []], $this->partsOf($minor, $agreement), 'Both parts renewed the day before they ran out.');
        $this->assertSame([true, []], $this->partsOf($adult, $agreement));
    }

    public function test_a_guardian_is_not_told_the_name_of_another_who_signed(): void
    {
        $agreement = $this->agreement();
        ['guardian' => $former, 'minor' => $minor] = $this->people->guardianAndMinor(15);
        $other = $this->people->person(40);
        $guardianships = $this->app->make(Guardianships::class);
        $this->assertNotInstanceOf(Refusal::class, $guardianships->add($other, $minor));
        $this->sign($agreement, $minor, $former);
        $this->assertTrue($guardianships->remove($former, $minor));
        [, $asOther] = $this->signedIn(person: $other);

        $this->callOperation('POST', $this->signPath($minor), ['documentId' => $agreement->public_id, 'versionNumber' => 1, 'nameAsSigned' => 'Sample Signer'], $asOther)->assertStatus(409)
            ->assertJsonPath('error.code', 'alreadySigned')->assertJsonPath('error.message', 'A parent or guardian has signed this already.');
    }

    public function test_who_still_signs_and_who_signed_each_are_read_by_whoever_reads_the_record_and_by_nobody_else(): void
    {
        $agreement = $this->agreement();
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(15);
        $adult = $this->people->withSignIn();
        [, $asGuardian] = $this->signedIn(person: $guardian);
        [, $asMinor] = $this->signedIn(person: $minor);
        [, $asAdult] = $this->signedIn(person: $adult);
        [, $admin] = $this->signedIn([Permission::MembersAgreementSignatureView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [, $stranger] = $this->signedIn();

        $this->assertSame(['stillToSign' => ['person', 'guardian'], 'signers' => []], ApiTestCase::withoutTags($this->listed($minor, $agreement, $asGuardian)));
        $this->assertSame(['stillToSign' => ['person'], 'signers' => []], ApiTestCase::withoutTags($this->listed($adult, $agreement, $asAdult)));
        $this->sign($agreement, $minor, $guardian);
        $this->assertSame(['stillToSign' => ['person'], 'signers' => ['guardian']], ApiTestCase::withoutTags($this->listed($minor, $agreement, $asMinor)));
        $this->sign($agreement, $minor);
        $this->sign($agreement, $adult);

        $this->assertSame(['stillToSign' => [], 'signers' => ['person', 'guardian']], ApiTestCase::withoutTags($this->listed($minor, $agreement, $asGuardian)));
        $this->assertSame(['stillToSign' => [], 'signers' => ['person', 'guardian']], ApiTestCase::withoutTags($this->listed($minor, $agreement, $admin)));
        $this->assertSame(['stillToSign' => [], 'signers' => ['person']], ApiTestCase::withoutTags($this->listed($adult, $agreement, $asAdult)));
        $hidden = $this->callOperation('GET', "/api/v1/people/{$minor->public_id}/agreements", headers: $stranger)->assertStatus(404);
        $this->assertStringNotContainsString('stillToSign', (string) $hidden->getContent());
    }

    /**
     * Whether a person is current in an agreement now, and who still signs it for them.
     *
     * @param  Person  $person  The person.
     * @param  Document  $agreement  The agreement.
     * @return array{bool, list<AgreementSigner>}
     */
    private function partsOf(Person $person, Document $agreement): array
    {
        $state = $this->signatures->statesOf($person, [$agreement], $this->now())[0];
        $this->assertSame($state->current, $this->signatures->isCurrent($person, $agreement, $this->now()));

        return [$state->current, $state->stillToSign];
    }

    /**
     * Who still signs an agreement for a person and who gave each of their signatures, the newest first,
     * as their list of agreements gives it to a caller.
     *
     * @param  Person  $person  The person.
     * @param  Document  $agreement  The agreement.
     * @param  array<string, string>  $as  The caller's headers.
     * @return array{stillToSign: list<string>, signers: list<string>}
     */
    private function listed(Person $person, Document $agreement, array $as): array
    {
        $list = $this->callOperation('GET', "/api/v1/people/{$person->public_id}/agreements?limit=200", headers: $as)->assertStatus(200);
        $this->assertSame('no-store', $list->headers->get('Cache-Control'));
        $mine = collect((array) $list->json('items'))->firstWhere('documentId', $agreement->public_id);
        $this->assertIsArray($mine);

        $signers = [];
        foreach ($mine['signatures'] as $signature) {
            $signers[] = (string) $signature['signer'];
        }

        return ['stillToSign' => $mine['stillToSign'], 'signers' => $signers];
    }

    /**
     * The path that signs for a person.
     *
     * @param  Person  $person  The person.
     */
    private function signPath(Person $person): string
    {
        return "/api/v1/people/{$person->public_id}/agreementSignatures";
    }

    /**
     * The time now, by the clock the tests move.
     */
    private function now(): \DateTimeImmutable
    {
        return $this->app->make(MembershipDays::class)->now();
    }
}
