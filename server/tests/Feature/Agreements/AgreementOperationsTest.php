<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Enums\Agreements\AgreementRequiredFor;
use App\Enums\Agreements\AgreementSignatureVoidReason;
use App\Enums\Agreements\AgreementSigningPlace;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Agreements\AgreementSignature;
use App\Models\Agreements\AgreementSignatureVoid;
use App\Models\Areas\Area;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\People\Person;
use App\Services\Audit\MigrationWindow;
use App\Services\Documents\DocumentRepository;
use App\Services\Memberships\MembershipDays;
use App\Services\Permissions\RoleService;
use App\Support\Agreements\RecordSignatureRequest;
use App\Support\Documents\DocumentChange;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Permissions\RoleDefinition;
use App\Support\Refusal;
use Database\Fixtures\AreaFixture;
use Database\Fixtures\DocumentFixture;
use Database\Fixtures\SignedAgreementFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * Agreements as documents that must be signed (docs/design.md CNT-7, AGR-1, AGR-3, MEM-6, D183): the five
 * operations of agreements themselves are gone, so each, and a repeat of one with a key kept from before,
 * is answered as a path the API does not have; whoever may read an agreement reads every version of it, as
 * any document's; an agreement for a set of people is signed only for the people in it, on every path a
 * signature takes, a guardian's for a child included; a new version of
 * an agreement takes the next number, leaves the earlier as it was and its signers current, and is
 * announced; an agreement required for anything or that an area lists is not retired, and one retired asks
 * nobody while what was signed stays on the record; and once anyone has signed it, a voided signature among
 * them, or while an area lists it, signing is not cleared from it.
 */
final class AgreementOperationsTest extends AgreementsTestCase
{
    public function test_an_agreement_for_a_set_is_signed_only_for_the_people_in_it_on_every_path_a_guardians_for_a_child_included(): void
    {
        $agreement = $this->agreement([]);
        $this->assertInstanceOf(Document::class, $this->app->make(DocumentRepository::class)->change($agreement, new DocumentChange(true, new PeopleSetChoice(PeopleSetKey::GoodStanding)), null));
        $holder = $this->fixture->inGoodStanding()->person_id;
        $member = $this->stored(Person::class)->whereKey($holder)->sole();
        [, $asMember] = $this->signedIn(person: $member);
        [$outsider, $asOutsider] = $this->signedIn();
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor();
        [, $asGuardian] = $this->signedIn(person: $guardian);
        [, $asRecorder] = $this->signedIn([Permission::MembersPaperSignatureCreate, Permission::MembersPersonView]);
        $body = ['documentId' => $agreement->public_id, 'versionNumber' => 1, 'nameAsSigned' => 'Sample Signer'];

        $this->callOperation('POST', "/api/v1/people/{$outsider->public_id}/agreementSignatures", $body, $asOutsider)->assertStatus(403)
            ->assertJsonPath('error.code', 'audienceExcludes')->assertJsonPath('error.audience.set', 'goodStanding');
        $this->callOperation('POST', "/api/v1/people/{$minor->public_id}/agreementSignatures", $body, $asGuardian)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
        $this->callOperation('POST', "/api/v1/people/{$outsider->public_id}/paperSignatures", [...$body, 'signedOn' => $this->app->make(MembershipDays::class)->today()], $asRecorder)
            ->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
        foreach (AgreementSigningPlace::cases() as $place) {
            $refused = DB::transaction(fn (): AgreementSignature|Refusal => $this->signatures->recordSignature(new RecordSignatureRequest($this->currentOf($agreement), $outsider, 'Sample Signer', $place)));
            $this->assertInstanceOf(Refusal::class, $refused, $place->value);
            $this->assertSame(RefusalCode::AudienceExcludes, $refused->code, $place->value);
        }
        $this->callOperation('POST', "/api/v1/people/{$member->public_id}/agreementSignatures", $body, $asMember)->assertStatus(201);

        $this->assertSame(0, $this->stored(AgreementSignature::class)->whereIn('person_id', [$outsider->id, $minor->id])->count());
        $this->assertSame(1, $this->stored(AgreementSignature::class)->where('person_id', $member->id)->count());
    }

    public function test_a_persons_agreements_are_those_asked_of_them_and_those_they_signed_each_saying_whether_it_is_asked_on_full_pages(): void
    {
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Stewards '.bin2hex(random_bytes(4)), []));
        $forRole = new PeopleSetChoice(PeopleSetKey::RoleHolders, $role->public_id);
        $person = $this->people->person();
        $asked = [];
        $notAsked = [];
        for ($made = 0; $made < 12; $made++) {
            $agreement = $this->agreement([]);
            if ($made % 4 === 0) {
                $this->audience($agreement, $forRole);
                $notAsked[] = $agreement->public_id;
            } else {
                $asked[] = $agreement->public_id;
            }
        }
        $signedThenNarrowed = $this->agreement([]);
        $this->sign($signedThenNarrowed, $person);
        $this->audience($signedThenNarrowed, $forRole);
        [, $viewer] = $this->signedIn([Permission::MembersAgreementSignatureView, Permission::MembersPersonView]);

        $listed = [];
        $cursor = null;
        $total = null;
        do {
            $page = $this->callOperation('GET', "/api/v1/people/{$person->public_id}/agreements?limit=5&returnTotalSize=true".($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $viewer)->assertStatus(200);
            $cursor = $page->json('nextCursor');
            $total ??= $page->json('totalSize');
            if ($cursor !== null) {
                $this->assertCount(5, (array) $page->json('items'), 'A page with a next one is full.');
            }
            foreach ((array) $page->json('items') as $item) {
                $listed[$item['documentId']] = $item;
            }
        } while (is_string($cursor));

        $this->assertSame($total, count($listed), 'The total counts what the pages hold.');
        foreach ($asked as $id) {
            $this->assertTrue($listed[$id]['asked'] ?? null, 'An agreement asked of them is listed, and says so.');
        }
        foreach ($notAsked as $id) {
            $this->assertArrayNotHasKey($id, $listed, 'One for a set they are not in is not listed.');
        }
        $this->assertFalse($listed[$signedThenNarrowed->public_id]['asked'], 'One they signed stays, no longer asked.');
        $this->assertTrue($listed[$signedThenNarrowed->public_id]['current']);
        $this->assertCount(1, $listed[$signedThenNarrowed->public_id]['signatures']);
        $included = (array) $this->callOperation('GET', "/api/v1/people/{$person->public_id}?include=agreements", headers: $viewer)->assertStatus(200)->json('included.agreements.items');
        $this->assertNotSame([], $included);
        foreach ($included as $item) {
            $this->assertSame($listed[$item['documentId']]['asked'], $item['asked'], 'The include says it as the list does.');
        }
    }

    public function test_an_agreement_that_holds_memberships_says_it_holds_none_while_it_is_for_a_set(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentView]);
        $agreement = $this->agreement([AgreementRequiredFor::Membership]);
        $path = "/api/v1/documents/{$agreement->public_id}";
        $this->callOperation('GET', $path, headers: $as)->assertStatus(200)->assertJsonPath('signing.holding', true);

        $this->audience($agreement, new PeopleSetChoice(PeopleSetKey::GoodStanding));
        $this->callOperation('GET', $path, headers: $as)->assertStatus(200)->assertJsonPath('signing.holding', false)->assertJsonPath('signing.holdsMembershipsFrom', $this->stored(Document::class)->whereKey($agreement->id)->value('signing_holds_memberships_from'));
    }

    public function test_the_operations_of_agreements_themselves_answer_not_found_and_so_does_a_repeat_with_a_kept_key(): void
    {
        [$admin, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        $agreement = $this->agreement();
        $calls = [
            ['GET', '/api/v1/agreements', null],
            ['POST', '/api/v1/agreements', ['key' => 'agreement'.bin2hex(random_bytes(3)), 'name' => 'Liability release', 'text' => 'The words.']],
            ['PATCH', "/api/v1/agreements/{$agreement->public_id}", ['name' => 'Renamed']],
            ['POST', "/api/v1/agreements/{$agreement->public_id}/versions", ['text' => 'The second text.']],
            ['GET', "/api/v1/agreements/{$agreement->public_id}/versions/1", null],
        ];
        $kept = 'kept-'.$this->unknownId()->value;
        // A kept answer as the code before kept it, written in the window the migrator opens, as no code writes one now.
        $this->app->make(MigrationWindow::class)->during(static fn (): bool => DB::table('idempotency_keys')->insert(['caller' => 'person:'.$admin->public_id, 'operation_id' => 'createAgreement', 'key' => $kept, 'request_fingerprint' => str_repeat('d', 64), 'status' => 201, 'body' => '{}', 'created_at' => now()]));

        foreach ($calls as [$method, $path, $body]) {
            $this->callOperation($method, $path, $body, $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
            $this->callOperation($method, $path, $body, [...$as, 'Idempotency-Key' => $kept])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        }
        $this->assertSame(1, $this->currentOf($agreement)->number);
        $this->assertSame('A sample agreement', $this->currentOf($agreement)->title);
    }

    public function test_anyone_reads_every_version_of_an_agreement_for_everyone_and_the_versions_of_a_document_for_a_set_are_read_as_it_is(): void
    {
        $agreement = $this->agreement();
        $this->repository->publish($agreement, 'The second text.');
        $other = $this->app->make(DocumentFixture::class)->document(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        [, $member] = $this->signedIn();
        [, $viewAll] = $this->signedIn([Permission::MessagesDocumentView]);
        $key = KeysAlone::headers(KeysAlone::make($this->app, $this->people, [Permission::MembersPersonView]));

        foreach ([[], $member, $key] as $headers) {
            $list = $this->callOperation('GET', "/api/v1/documents/{$agreement->public_id}/versions", headers: $headers)->assertStatus(200);
            $this->assertSame([1, 2], array_column((array) $list->json('items'), 'number'));
            $this->assertArrayNotHasKey('madeByPersonId', (array) $list->json('items.0'), 'Who made a version is not given to the public.');
            $first = $this->callOperation('GET', "/api/v1/documents/{$agreement->public_id}/versions/1", headers: $headers)->assertStatus(200);
            $first->assertJsonPath('body', 'The first text.')->assertJsonPath('bodyFormat', 'markdown')->assertJsonPath('documentId', $agreement->public_id);
        }

        $this->callOperation('GET', "/api/v1/documents/{$other->public_id}/versions", headers: $viewAll)->assertStatus(200);
        $this->callOperation('GET', "/api/v1/documents/{$other->public_id}/versions/1", headers: $viewAll)->assertStatus(200)->assertJsonPath('bodyFormat', 'markdown');
        foreach ([$member, []] as $headers) {
            $this->callOperation('GET', "/api/v1/documents/{$other->public_id}/versions", headers: $headers)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
            $this->callOperation('GET', "/api/v1/documents/{$other->public_id}/versions/1", headers: $headers)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
        }
        [$author, $asAuthor] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        $this->publishText($agreement, 'The third text.', $asAuthor)->assertStatus(201);
        foreach ([[], $member, $key] as $headers) {
            $this->callOperation('GET', "/api/v1/documents/{$agreement->public_id}/versions/3", headers: $headers)->assertStatus(200)->assertJsonMissingPath('madeByPersonId');
        }
        $this->callOperation('GET', "/api/v1/documents/{$agreement->public_id}/versions/3", headers: $viewAll)->assertStatus(200)->assertJsonPath('madeByPersonId', $author->public_id);
        $this->callOperation('GET', "/api/v1/documents/{$agreement->public_id}/versions/4")->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', "/api/v1/documents/{$agreement->public_id}")->assertStatus(200)->assertJsonPath('bodyFormat', 'markdown')->assertJsonPath('body', 'The third text.');
    }

    public function test_a_new_version_takes_the_next_number_leaves_the_earlier_untouched_and_earlier_signers_current(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        $agreement = $this->agreement();
        $signer = $this->people->person();
        $this->sign($agreement, $signer);
        $first = $this->currentOf($agreement);

        $this->publishText($agreement, 'The second text.', $as)->assertStatus(201)->assertJsonPath('version', 2);

        $this->assertSame(2, $this->currentOf($agreement)->number);
        $stored = $this->stored(DocumentVersion::class)->whereKey($first->id)->firstOrFail();
        $this->assertSame(['The first text.', $first->created_at->format('Uu')], [$stored->body, $stored->created_at->format('Uu')]);
        $this->assertTrue($this->signatures->isCurrent($signer, $agreement, $this->days()->now()), 'A new version ends nobody\'s currency.');
        $this->assertFalse($this->signatures->isCurrent($this->people->person(), $agreement, $this->days()->now()));
        $this->assertSame(1, DB::table('hook_outbox')->where('name', 'agreement.versionPublished')->whereRaw("details->>'versionNumber' = '2'")->whereRaw("ids->>'documentId' = ?", [$agreement->public_id])->count());
    }

    public function test_an_agreement_required_for_anything_or_that_an_area_lists_is_not_retired_and_one_retired_asks_nobody(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        $holding = $this->agreement([AgreementRequiredFor::Membership]);
        $forSessions = $this->agreement([AgreementRequiredFor::Events]);
        $forAccess = $this->agreement([AgreementRequiredFor::Access]);
        [$listed, $area] = $this->listedOnAnArea();
        $plain = $this->agreement([]);
        $signer = $this->people->person();
        $this->sign($plain, $signer);

        $refused = $this->callOperation('DELETE', "/api/v1/documents/{$holding->public_id}", headers: $this->withTagOf("/api/v1/documents/{$holding->public_id}", $as))->assertStatus(409)->assertJsonPath('error.code', 'documentInUse');
        $this->assertSame('You can\'t delete it while it\'s required for anything. Untick the boxes under Required for first.', $refused->json('error.message'));
        try {
            foreach ([$forSessions, $forAccess] as $required) {
                $this->callOperation('DELETE', "/api/v1/documents/{$required->public_id}", headers: $this->withTagOf("/api/v1/documents/{$required->public_id}", $as))->assertStatus(409)->assertJsonPath('error.code', 'documentInUse');
            }
        } finally {
            // Every class and door of the run would ask them otherwise.
            $this->repository->change($forSessions, [], null);
            $this->repository->change($forAccess, [], null);
        }
        $refused = $this->callOperation('DELETE', "/api/v1/documents/{$listed->public_id}", headers: $this->withTagOf("/api/v1/documents/{$listed->public_id}", $as))->assertStatus(409)->assertJsonPath('error.code', 'documentInUse');
        $this->assertSame("You can't delete it while {$area} requires it. Take it off that area's requirements first.", $refused->json('error.message'));
        $this->assertSame(0, $this->stored(Document::class)->whereKey([$holding->id, $forSessions->id, $forAccess->id, $listed->id])->whereNotNull('retired_at')->count());

        $this->callOperation('DELETE', "/api/v1/documents/{$plain->public_id}", headers: $this->withTagOf("/api/v1/documents/{$plain->public_id}", $as))->assertStatus(200);

        $this->assertNull($this->repository->find($plain->public_id), 'A retired agreement is offered to nobody to sign.');
        [, $viewer] = $this->signedIn([Permission::MembersAgreementSignatureView, Permission::MembersPersonView]);
        $signed = collect((array) $this->callOperation('GET', "/api/v1/people/{$signer->public_id}/agreements?limit=200", headers: $viewer)->assertStatus(200)->json('items'))->firstWhere('documentId', $plain->public_id);
        $this->assertIsArray($signed, 'What a person signed stays on their record.');
        $this->assertCount(1, $signed['signatures']);
        $stranger = $this->people->person();
        $this->assertNull(collect((array) $this->callOperation('GET', "/api/v1/people/{$stranger->public_id}/agreements?limit=200", headers: $viewer)->assertStatus(200)->json('items'))->firstWhere('documentId', $plain->public_id));
    }

    public function test_signing_is_cleared_whether_or_not_anyone_has_signed_and_the_signatures_are_kept(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        $unsigned = $this->agreement([]);
        $signed = $this->agreement([]);
        $voided = $this->agreement([]);
        $this->sign($signed, $this->people->person());
        $void = $this->sign($voided, $this->people->person());
        DB::transaction(static fn (): bool => (new AgreementSignatureVoid(['agreement_signature_id' => $void->id, 'reason' => AgreementSignatureVoidReason::MergedRecord]))->save());

        $this->callOperation('DELETE', "/api/v1/documents/{$unsigned->public_id}/signing", headers: $this->withTagOf("/api/v1/documents/{$unsigned->public_id}", $as))->assertStatus(200)->assertJsonPath('signing', null);
        foreach ([$signed, $voided] as $agreement) {
            $this->callOperation('DELETE', "/api/v1/documents/{$agreement->public_id}/signing", headers: $this->withTagOf("/api/v1/documents/{$agreement->public_id}", $as))->assertStatus(200)->assertJsonPath('signing', null);
            $this->assertFalse($this->stored(Document::class)->whereKey($agreement->id)->value('signing'));
            $this->assertSame(1, $this->stored(AgreementSignature::class)->whereIn('document_version_id', $this->stored(DocumentVersion::class)->select('id')->where('document_id', $agreement->id))->count());
        }
    }

    public function test_signing_is_not_cleared_from_an_agreement_an_area_lists_and_is_from_one_required_for_anything_and_from_one_that_is_neither(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        $holding = $this->agreement([AgreementRequiredFor::Membership, AgreementRequiredFor::Events, AgreementRequiredFor::Access]);
        [$listed, $area] = $this->listedOnAnArea();
        $plain = $this->agreement([]);

        $refused = $this->callOperation('DELETE', "/api/v1/documents/{$listed->public_id}/signing", headers: $this->withTagOf("/api/v1/documents/{$listed->public_id}", $as))->assertStatus(409)->assertJsonPath('error.code', 'documentInUse');
        $this->assertSame("You can't turn off signing while {$area} requires it. Take it off that area's requirements first.", $refused->json('error.message'));
        $this->assertSame(1, $this->stored(Document::class)->whereKey($listed->id)->where('signing', true)->count());
        $this->callOperation('DELETE', "/api/v1/documents/{$holding->public_id}/signing", headers: $this->withTagOf("/api/v1/documents/{$holding->public_id}", $as))->assertStatus(200)->assertJsonPath('signing', null);
        $cleared = $this->stored(Document::class)->whereKey($holding->id)->sole();
        $this->assertSame([null, false, false], [$cleared->signing_holds_memberships_from, $cleared->signing_required_for_events, $cleared->signing_required_for_access], 'Clearing signing ends what it is required for with it.');
        $this->callOperation('DELETE', "/api/v1/documents/{$plain->public_id}/signing", headers: $this->withTagOf("/api/v1/documents/{$plain->public_id}", $as))->assertStatus(200)->assertJsonPath('signing', null);
    }

    /**
     * Set who a document is for, through the documents' own change.
     *
     * @param  Document  $agreement  The document.
     * @param  ?PeopleSetChoice  $audience  The set; null for everyone.
     */
    private function audience(Document $agreement, ?PeopleSetChoice $audience): void
    {
        $this->assertInstanceOf(Document::class, $this->app->make(DocumentRepository::class)->change($agreement, new DocumentChange(true, $audience), null));
    }

    /**
     * An agreement listed on an area of the test's own, inside another of its own so the areas at the top list
     * nothing more, with the area's name.
     *
     * @return array{0: Document, 1: string}
     */
    private function listedOnAnArea(): array
    {
        $agreement = $this->agreement([]);
        $areas = $this->app->make(AreaFixture::class);
        $area = $areas->area('Shop', $areas->area('Building'));
        $this->app->make(SignedAgreementFixture::class)->requireOn((new Area)->newQuery()->whereKey($area->key)->firstOrFail(), $agreement);

        return [$agreement, $area->name];
    }

    /**
     * The organization's days.
     */
    private function days(): MembershipDays
    {
        return $this->app->make(MembershipDays::class);
    }
}
