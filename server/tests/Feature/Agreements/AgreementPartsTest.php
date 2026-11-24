<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Enums\Agreements\AgreementSignatureVoidReason;
use App\Enums\Catalogue\Permission;
use App\Models\Agreements\AgreementSignatureVoid;
use App\Models\Documents\Document;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Support\Memberships\MembershipFacts;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What a person's agreement says of its parts (docs/design.md AGR-3, AGR-8): `signers`, the parts it
 * takes for the person now, whatever is signed, beside `stillToSign`; and on each signature `counts`,
 * whether it counts toward the person being current now, by the one rule of current. Both are derived
 * when read.
 */
final class AgreementPartsTest extends AgreementsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::now()->startOfSecond());
    }

    public function test_the_parts_are_the_persons_alone_for_an_adult_and_both_for_a_minor_whatever_is_signed(): void
    {
        $agreement = $this->agreement();
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(15);
        $adult = $this->people->person();
        [, $as] = $this->signedIn([Permission::MembersAgreementSignatureView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $this->assertSame([['person'], ['person']], $this->parts($adult, $agreement, $as));
        $this->sign($agreement, $adult);
        $this->assertSame([['person'], []], $this->parts($adult, $agreement, $as));

        $this->assertSame([['person', 'guardian'], ['person', 'guardian']], $this->parts($minor, $agreement, $as), 'Before any part.');
        $this->sign($agreement, $minor, $guardian);
        $this->assertSame([['person', 'guardian'], ['person']], $this->parts($minor, $agreement, $as), 'After the guardian\'s part.');
        $this->sign($agreement, $minor);
        $this->assertSame([['person', 'guardian'], []], $this->parts($minor, $agreement, $as), 'After both.');
    }

    public function test_a_signature_counts_until_it_is_voided_its_version_no_longer_counts_or_its_person_turns_18(): void
    {
        [, $as] = $this->signedIn([Permission::MembersAgreementSignatureView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $agreement = $this->agreement();
        $adult = $this->people->person();
        $kept = $this->sign($agreement, $adult);
        $voided = $this->sign($agreement, $adult);
        DB::transaction(static function () use ($voided): void {
            (new AgreementSignatureVoid(['agreement_signature_id' => $voided->id, 'reason' => AgreementSignatureVoidReason::MergedRecord]))->save();
        });
        $this->assertSame([$voided->public_id => false, $kept->public_id => true], $this->counts($adult, $agreement, $as), 'One that counts, and one voided.');

        $replaced = $this->agreement();
        $earlier = $this->sign($replaced, $adult);
        $day = MembershipFacts::addDays($this->app->make(MembershipDays::class)->today(), 2);
        $this->book->publish($replaced, 'The second text.', $day);
        $this->assertSame([$earlier->public_id => true], $this->counts($adult, $replaced, $as), 'Before the day to sign again.');
        $this->travelTo(CarbonImmutable::now()->addDays(2)->addHour());
        [, $as] = $this->signedIn([Permission::MembersAgreementSignatureView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->assertSame([$earlier->public_id => false], $this->counts($adult, $replaced, $as), 'Its version no longer counts.');

        $forMinor = $this->agreement();
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(17);
        $byGuardian = $this->sign($forMinor, $minor, $guardian);
        $own = $this->sign($forMinor, $minor);
        $this->assertSame([$own->public_id => true, $byGuardian->public_id => true], $this->counts($minor, $forMinor, $as));
        $this->travelTo($this->eighteenthBirthday($minor)['first']);
        [, $as] = $this->signedIn([Permission::MembersAgreementSignatureView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->assertSame([$own->public_id => false, $byGuardian->public_id => false], $this->counts($minor, $forMinor, $as), 'At 18 neither part of when they were under 18 counts.');
    }

    public function test_a_signature_counts_no_more_once_it_has_run_out(): void
    {
        $agreement = $this->agreement(lifetimeDays: 30);
        $adult = $this->people->person();
        $signed = $this->sign($agreement, $adult);
        [, $as] = $this->signedIn([Permission::MembersAgreementSignatureView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->assertSame([$signed->public_id => true], $this->counts($adult, $agreement, $as));

        $this->travelTo(CarbonImmutable::now()->addDays(31));
        [, $as] = $this->signedIn([Permission::MembersAgreementSignatureView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->assertSame([$signed->public_id => false], $this->counts($adult, $agreement, $as));
    }

    public function test_the_answers_of_signing_and_of_a_paper_form_say_whether_the_new_signature_counts(): void
    {
        $agreement = $this->agreement(lifetimeDays: 30);
        [$person, $asPerson] = $this->signedIn();
        $this->callOperation('POST', "/api/v1/people/{$person->public_id}/agreementSignatures", ['documentId' => $agreement->public_id, 'versionNumber' => 1, 'nameAsSigned' => 'Sample Signer'], $asPerson)
            ->assertStatus(201)->assertJsonPath('counts', true);

        $other = $this->people->person();
        [, $asAdmin] = $this->signedIn([Permission::MembersAgreementSignatureEdit, Permission::MembersPaperSignatureCreate, Permission::MembersSignatureRequestCreate, Permission::MembersSignatureRequestView]);
        $days = $this->app->make(MembershipDays::class);
        $paper = fn (string $signedOn): mixed => $this->callOperation('POST', "/api/v1/people/{$other->public_id}/paperSignatures", ['documentId' => $agreement->public_id, 'versionNumber' => 1, 'signedOn' => $signedOn, 'nameAsSigned' => 'Paper Signer'], $asAdmin)->assertStatus(201)->json('items.0.counts');
        $this->assertFalse($paper($days->dayOf($days->now()->modify('-40 days'))), 'A paper signed longer ago than signatures last has run out.');
        $this->assertTrue($paper($days->today()));
    }

    /**
     * The parts an agreement takes for a person and who still signs it, as their list of agreements gives them.
     *
     * @param  Person  $person  The person.
     * @param  Document  $agreement  The agreement.
     * @param  array<string, string>  $as  The caller's headers.
     * @return array{list<string>, list<string>}
     */
    private function parts(Person $person, Document $agreement, array $as): array
    {
        $mine = $this->listed($person, $agreement, $as);

        return [$mine['signers'], $mine['stillToSign']];
    }

    /**
     * Whether each of a person's signatures of an agreement counts, the newest first, by their ids.
     *
     * @param  Person  $person  The person.
     * @param  Document  $agreement  The agreement.
     * @param  array<string, string>  $as  The caller's headers.
     * @return array<string, bool>
     */
    private function counts(Person $person, Document $agreement, array $as): array
    {
        $counts = [];
        foreach ($this->listed($person, $agreement, $as)['signatures'] as $signature) {
            $counts[(string) $signature['id']] = (bool) $signature['counts'];
        }

        return $counts;
    }

    /**
     * A person's agreement as their list of agreements gives it.
     *
     * @param  Person  $person  The person.
     * @param  Document  $agreement  The agreement.
     * @param  array<string, string>  $as  The caller's headers.
     * @return array<string, mixed>
     */
    private function listed(Person $person, Document $agreement, array $as): array
    {
        $list = $this->callOperation('GET', "/api/v1/people/{$person->public_id}/agreements?limit=200", headers: $as)->assertStatus(200);
        $mine = collect((array) $list->json('items'))->firstWhere('documentId', $agreement->public_id);
        $this->assertIsArray($mine);

        return $mine;
    }
}
