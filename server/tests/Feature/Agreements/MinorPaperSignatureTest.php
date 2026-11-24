<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Contracts\People\PersonRecords;
use App\Enums\Agreements\AgreementSigner;
use App\Enums\Catalogue\Permission;
use App\Models\Agreements\AgreementSignature;
use App\Models\Documents\Document;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Support\People\NewPerson;
use Illuminate\Support\Facades\DB;

/**
 * A paper form of a person under 18, recorded by an admin (docs/design.md AGR-7, AGR-8): it holds two
 * parts, the person's own name as signed and a parent or guardian's, the guardian on record named or one
 * not on record by the name alone. Either part may be left out, both given are recorded in one
 * transaction, each a signature of its own, and the person is current only once both count. A part that
 * counts already is refused. An adult's paper is their own signature, as it always was, and a guardian's
 * part is refused for them.
 */
final class MinorPaperSignatureTest extends AgreementsTestCase
{
    public function test_both_parts_with_a_guardian_on_record_are_two_signatures_and_make_the_minor_current(): void
    {
        $agreement = $this->agreement();
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor();
        [, $as] = $this->signedIn([Permission::MembersAgreementSignatureEdit, Permission::MembersPaperSignatureCreate, Permission::MembersSignatureRequestCreate, Permission::MembersSignatureRequestView]);

        $response = $this->callOperation('POST', $this->paperPath($minor), [...$this->body($agreement), 'nameAsSigned' => 'Paper Child', 'guardianNameAsSigned' => 'Paper Guardian', 'guardianPersonId' => $guardian->public_id], $as);

        $response->assertStatus(201);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(
            [['person', 'Paper Child', null], ['guardian', 'Paper Guardian', $guardian->public_id]],
            array_map(static fn (array $item): array => [$item['signer'], $item['nameAsSigned'], $item['guardianPersonId']], (array) $response->json('items')),
            'The person\'s own part first, then the guardian\'s, each with its own name as signed.',
        );
        $this->assertSame(2, $this->paperRowsOf($minor));
        $this->assertTrue($this->signatures->isCurrent($minor, $agreement, $this->now()));
    }

    public function test_both_parts_are_recorded_in_one_transaction_so_a_refused_guardian_keeps_neither(): void
    {
        $agreement = $this->agreement();
        ['minor' => $minor] = $this->people->guardianAndMinor();
        $stranger = $this->people->person();
        [, $as] = $this->signedIn([Permission::MembersAgreementSignatureEdit, Permission::MembersPaperSignatureCreate, Permission::MembersSignatureRequestCreate, Permission::MembersSignatureRequestView]);

        $this->callOperation('POST', $this->paperPath($minor), [...$this->body($agreement), 'nameAsSigned' => 'Paper Child', 'guardianNameAsSigned' => 'Paper Stranger', 'guardianPersonId' => $stranger->public_id], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'guardianNeeded');

        $this->assertSame(0, $this->paperRowsOf($minor), 'The person\'s own part, recorded first, went with the refusal.');
        $this->assertSame(0, $this->hooksWith('agreement.signed', 'personId', $minor->public_id));
    }

    public function test_the_minors_part_alone_or_the_guardians_alone_is_one_signature_and_makes_nobody_current(): void
    {
        $agreement = $this->agreement();
        ['minor' => $ownOnly] = $this->people->guardianAndMinor();
        ['guardian' => $other, 'minor' => $guardianOnly] = $this->people->guardianAndMinor();
        [, $as] = $this->signedIn([Permission::MembersAgreementSignatureEdit, Permission::MembersPaperSignatureCreate, Permission::MembersSignatureRequestCreate, Permission::MembersSignatureRequestView]);

        $own = $this->callOperation('POST', $this->paperPath($ownOnly), [...$this->body($agreement), 'nameAsSigned' => 'Paper Child'], $as)->assertStatus(201);
        $theirs = $this->callOperation('POST', $this->paperPath($guardianOnly), [...$this->body($agreement), 'guardianNameAsSigned' => 'Paper Guardian', 'guardianPersonId' => $other->public_id], $as)->assertStatus(201);

        $this->assertSame([['person', null]], array_map(static fn (array $item): array => [$item['signer'], $item['guardianPersonId']], (array) $own->json('items')));
        $this->assertSame([['guardian', $other->public_id]], array_map(static fn (array $item): array => [$item['signer'], $item['guardianPersonId']], (array) $theirs->json('items')));
        $this->assertSame([1, 1], [$this->paperRowsOf($ownOnly), $this->paperRowsOf($guardianOnly)]);
        $this->assertSame([AgreementSigner::Guardian], $this->stillToSign($ownOnly, $agreement));
        $this->assertSame([AgreementSigner::Person], $this->stillToSign($guardianOnly, $agreement));
        $this->assertFalse($this->signatures->isCurrent($ownOnly, $agreement, $this->now()));
        $this->assertFalse($this->signatures->isCurrent($guardianOnly, $agreement, $this->now()));
    }

    public function test_a_guardian_not_on_record_is_recorded_by_the_name_alone_and_counts_as_the_guardians_part(): void
    {
        $agreement = $this->agreement();
        ['minor' => $minor] = $this->people->guardianAndMinor();
        [, $as] = $this->signedIn([Permission::MembersAgreementSignatureEdit, Permission::MembersPaperSignatureCreate, Permission::MembersSignatureRequestCreate, Permission::MembersSignatureRequestView]);

        $response = $this->callOperation('POST', $this->paperPath($minor), [...$this->body($agreement), 'nameAsSigned' => 'Paper Child', 'guardianNameAsSigned' => 'Paper Parent'], $as)->assertStatus(201);

        $response->assertJsonPath('items.1.signer', 'guardian')->assertJsonPath('items.1.guardianPersonId', null)->assertJsonPath('items.1.nameAsSigned', 'Paper Parent');
        $row = $this->stored(AgreementSignature::class)->where('person_id', $minor->id)->whereNull('guardian_person_id')->where('name_as_signed', 'Paper Parent')->sole();
        $this->assertTrue($row->signed_by_guardian_not_on_record, 'Marked as the door\'s signature is.');
        $this->assertTrue($this->signatures->isCurrent($minor, $agreement, $this->now()));
    }

    public function test_a_person_under_18_by_the_age_they_stated_has_both_parts_on_paper(): void
    {
        $agreement = $this->agreement();
        $child = $this->app->make(PersonRecords::class)->create(new NewPerson(legalName: 'Sample Child '.$this->ids->next()->value));
        DB::transaction(static function () use ($child): void {
            $child->setAttribute('stated_age', 'under18');
            $child->save();
        });
        $child = $this->stored(Person::class)->whereKey($child->id)->firstOrFail();
        [, $as] = $this->signedIn([Permission::MembersAgreementSignatureEdit, Permission::MembersPaperSignatureCreate, Permission::MembersSignatureRequestCreate, Permission::MembersSignatureRequestView]);

        $this->callOperation('POST', $this->paperPath($child), [...$this->body($agreement), 'nameAsSigned' => 'Paper Child'], $as)->assertStatus(201);
        $this->assertFalse($this->signatures->isCurrent($child, $agreement, $this->now()), 'Their own part alone, as for any person under 18.');
        $this->callOperation('POST', $this->paperPath($child), [...$this->body($agreement), 'guardianNameAsSigned' => 'Paper Parent'], $as)->assertStatus(201)->assertJsonPath('items.0.signer', 'guardian');
        $this->assertTrue($this->signatures->isCurrent($child, $agreement, $this->now()));
        $this->callOperation('POST', $this->paperPath($child), [...$this->body($agreement), 'nameAsSigned' => 'Paper Child'], $as)->assertStatus(409)->assertJsonPath('error.code', 'alreadySigned');
    }

    public function test_a_part_that_counts_already_is_refused_and_nothing_of_that_paper_is_kept(): void
    {
        $agreement = $this->agreement();
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor();
        [, $as] = $this->signedIn([Permission::MembersAgreementSignatureEdit, Permission::MembersPaperSignatureCreate, Permission::MembersSignatureRequestCreate, Permission::MembersSignatureRequestView]);
        $this->callOperation('POST', $this->paperPath($minor), [...$this->body($agreement), 'guardianNameAsSigned' => 'Paper Guardian', 'guardianPersonId' => $guardian->public_id], $as)->assertStatus(201);

        $this->callOperation('POST', $this->paperPath($minor), [...$this->body($agreement), 'nameAsSigned' => 'Paper Child', 'guardianNameAsSigned' => 'Paper Guardian', 'guardianPersonId' => $guardian->public_id], $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'alreadySigned')->assertJsonPath('error.message', "{$guardian->display_name} has signed this already.");
        $this->assertSame(1, $this->paperRowsOf($minor));

        $this->callOperation('POST', $this->paperPath($minor), [...$this->body($agreement), 'nameAsSigned' => 'Paper Child'], $as)->assertStatus(201);
        $this->callOperation('POST', $this->paperPath($minor), [...$this->body($agreement), 'nameAsSigned' => 'Paper Child'], $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'alreadySigned')->assertJsonPath('error.message', "{$minor->display_name} has signed this already.");
        $this->assertSame(2, $this->paperRowsOf($minor));
    }

    public function test_an_adults_paper_is_unchanged_and_refuses_a_guardians_part(): void
    {
        $agreement = $this->agreement();
        $adult = $this->people->person();
        $someone = $this->people->person();
        [, $as] = $this->signedIn([Permission::MembersAgreementSignatureEdit, Permission::MembersPaperSignatureCreate, Permission::MembersSignatureRequestCreate, Permission::MembersSignatureRequestView]);

        $this->callOperation('POST', $this->paperPath($adult), [...$this->body($agreement), 'nameAsSigned' => 'Paper Adult', 'guardianNameAsSigned' => 'Paper Parent'], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'guardianNeeded');
        $this->callOperation('POST', $this->paperPath($adult), [...$this->body($agreement), 'guardianNameAsSigned' => 'Paper Parent', 'guardianPersonId' => $someone->public_id], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'guardianNeeded');
        $this->assertSame(0, $this->paperRowsOf($adult));

        $this->callOperation('POST', $this->paperPath($adult), [...$this->body($agreement), 'nameAsSigned' => 'Paper Adult'], $as)->assertStatus(201)->assertJsonPath('items.0.signer', 'person');
        $this->callOperation('POST', $this->paperPath($adult), [...$this->body($agreement), 'nameAsSigned' => 'Paper Adult'], $as)->assertStatus(201);
        $this->assertSame(2, $this->paperRowsOf($adult), 'An adult\'s second paper of the same version is taken, as it always was.');
        $this->assertTrue($this->signatures->isCurrent($adult, $agreement, $this->now()));
    }

    public function test_no_name_a_guardian_without_their_name_and_a_caller_without_the_permission_are_refused(): void
    {
        $agreement = $this->agreement();
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor();
        [, $as] = $this->signedIn([Permission::MembersAgreementSignatureEdit, Permission::MembersPaperSignatureCreate, Permission::MembersSignatureRequestCreate, Permission::MembersSignatureRequestView]);
        [, $asViewer] = $this->signedIn([Permission::MembersAgreementSignatureView]);

        $this->callOperation('POST', $this->paperPath($minor), $this->body($agreement), $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['nameAsSigned']]]);
        $this->callOperation('POST', $this->paperPath($minor), [...$this->body($agreement), 'nameAsSigned' => 'Paper Child', 'guardianPersonId' => $guardian->public_id], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['guardianNameAsSigned']]]);
        $this->callOperation('POST', $this->paperPath($minor), [...$this->body($agreement), 'nameAsSigned' => 'Paper Child', 'guardianNameAsSigned' => 'Paper Guardian', 'guardianPersonId' => $guardian->public_id], $asViewer)
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.agreement.recordPaper');

        $this->assertSame(0, $this->paperRowsOf($minor));
    }

    /**
     * The body of a paper of an agreement's first version, signed today, with no names yet.
     *
     * @param  Document  $agreement  The agreement.
     * @return array<string, mixed>
     */
    private function body(Document $agreement): array
    {
        return ['documentId' => $agreement->public_id, 'versionNumber' => 1, 'signedOn' => $this->app->make(MembershipDays::class)->today()];
    }

    /**
     * Who still signs an agreement for a person now.
     *
     * @param  Person  $person  The person.
     * @param  Document  $agreement  The agreement.
     * @return list<AgreementSigner>
     */
    private function stillToSign(Person $person, Document $agreement): array
    {
        return $this->signatures->statesOf($person, [$agreement], $this->now())[0]->stillToSign;
    }

    /**
     * How many signatures on paper a person has.
     *
     * @param  Person  $person  The person.
     */
    private function paperRowsOf(Person $person): int
    {
        return $this->stored(AgreementSignature::class)->where('person_id', $person->id)->where('place', 'paper')->count();
    }

    /**
     * The path of the paper signatures of a person.
     *
     * @param  Person  $person  The person.
     */
    private function paperPath(Person $person): string
    {
        return '/api/v1/people/'.$person->public_id.'/paperSignatures';
    }

    /**
     * The time now, by the clock the tests move.
     */
    private function now(): \DateTimeImmutable
    {
        return $this->app->make(MembershipDays::class)->now();
    }
}
