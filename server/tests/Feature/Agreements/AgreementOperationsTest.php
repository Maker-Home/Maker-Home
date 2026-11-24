<?php

declare(strict_types=1);

namespace Tests\Feature\Agreements;

use App\Enums\Agreements\AgreementSignatureVoidReason;
use App\Enums\Catalogue\Permission;
use App\Models\Agreements\AgreementSignatureVoid;
use App\Models\Areas\Area;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Services\Audit\MigrationWindow;
use App\Services\Memberships\MembershipDays;
use Database\Fixtures\AreaFixture;
use Database\Fixtures\DocumentFixture;
use Database\Fixtures\SignedAgreementFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * Agreements as documents that must be signed (docs/design.md CNT-7, AGR-1, AGR-3, MEM-6, D183): the five
 * operations of agreements themselves are gone, so each, and a repeat of one with a key kept from before,
 * is answered as a path the API does not have; anyone reads every version of an agreement, as what people
 * sign, and the versions of any other document only a caller who reads every document; a new version of
 * an agreement takes the next number, leaves the earlier as it was and its signers current, and is
 * announced; an agreement that holds memberships or that an area lists is not retired, and one retired asks
 * nobody while what was signed stays on the record; and once anyone has signed it, a voided signature among
 * them, or while an area lists it, signing is not cleared from it.
 */
final class AgreementOperationsTest extends AgreementsTestCase
{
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

    public function test_anyone_reads_every_version_of_an_agreement_and_only_a_reader_of_every_document_the_versions_of_another(): void
    {
        $agreement = $this->agreement();
        $this->book->publish($agreement, 'The second text.');
        $other = $this->app->make(DocumentFixture::class)->document();
        [, $member] = $this->signedIn();
        [, $viewAll] = $this->signedIn([Permission::MessagesDocumentView]);
        $key = KeysAlone::headers(KeysAlone::make($this->app, $this->people, [Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]));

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
            $this->callOperation('GET', "/api/v1/documents/{$other->public_id}/versions", headers: $headers)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'messages.document.view');
            $this->callOperation('GET', "/api/v1/documents/{$other->public_id}/versions/1", headers: $headers)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'messages.document.view');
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
        $this->assertSame(1, DB::table('hook_outbox')->where('name', 'agreement.versionPublished')->whereRaw("facts->>'versionNumber' = '2'")->whereRaw("ids->>'documentId' = ?", [$agreement->public_id])->count());
    }

    public function test_an_agreement_that_holds_memberships_or_an_area_lists_is_not_retired_and_one_retired_asks_nobody(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        $holding = $this->agreement(holdsMemberships: true);
        [$listed, $area] = $this->listedOnAnArea();
        $plain = $this->agreement(holdsMemberships: false);
        $signer = $this->people->person();
        $this->sign($plain, $signer);

        $refused = $this->callOperation('DELETE', "/api/v1/documents/{$holding->public_id}", headers: $this->withTagOf("/api/v1/documents/{$holding->public_id}", $as))->assertStatus(409)->assertJsonPath('error.code', 'documentInUse');
        $this->assertSame('You can\'t delete it while it holds memberships. Stop holding memberships first.', $refused->json('error.message'));
        $refused = $this->callOperation('DELETE', "/api/v1/documents/{$listed->public_id}", headers: $this->withTagOf("/api/v1/documents/{$listed->public_id}", $as))->assertStatus(409)->assertJsonPath('error.code', 'documentInUse');
        $this->assertSame("You can't delete it while {$area} requires it. Take it off that area's requirements first.", $refused->json('error.message'));
        $this->assertSame(0, $this->stored(Document::class)->whereKey([$holding->id, $listed->id])->whereNotNull('retired_at')->count());

        $this->callOperation('DELETE', "/api/v1/documents/{$plain->public_id}", headers: $this->withTagOf("/api/v1/documents/{$plain->public_id}", $as))->assertStatus(200);

        $this->assertNull($this->book->find($plain->public_id), 'A retired agreement is offered to nobody to sign.');
        [, $viewer] = $this->signedIn([Permission::MembersAgreementSignatureView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $signed = collect((array) $this->callOperation('GET', "/api/v1/people/{$signer->public_id}/agreements?limit=200", headers: $viewer)->assertStatus(200)->json('items'))->firstWhere('documentId', $plain->public_id);
        $this->assertIsArray($signed, 'What a person signed stays on their record.');
        $this->assertCount(1, $signed['signatures']);
        $stranger = $this->people->person();
        $this->assertNull(collect((array) $this->callOperation('GET', "/api/v1/people/{$stranger->public_id}/agreements?limit=200", headers: $viewer)->assertStatus(200)->json('items'))->firstWhere('documentId', $plain->public_id));
    }

    public function test_signing_is_cleared_while_nobody_has_signed_and_refused_once_anyone_has_a_voided_signature_among_them(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        $unsigned = $this->agreement(holdsMemberships: false);
        $signed = $this->agreement(holdsMemberships: false);
        $voided = $this->agreement(holdsMemberships: false);
        $this->sign($signed, $this->people->person());
        $void = $this->sign($voided, $this->people->person());
        DB::transaction(static fn (): bool => (new AgreementSignatureVoid(['agreement_signature_id' => $void->id, 'reason' => AgreementSignatureVoidReason::MergedRecord]))->save());

        $this->callOperation('DELETE', "/api/v1/documents/{$unsigned->public_id}/signing", headers: $this->withTagOf("/api/v1/documents/{$unsigned->public_id}", $as))->assertStatus(200)->assertJsonPath('signing', null);
        foreach ([$signed, $voided] as $agreement) {
            $refused = $this->callOperation('DELETE', "/api/v1/documents/{$agreement->public_id}/signing", headers: $this->withTagOf("/api/v1/documents/{$agreement->public_id}", $as))->assertStatus(409)->assertJsonPath('error.code', 'documentHasSignatures');
            $this->assertSame('People have signed it, so it stays an agreement. Delete it instead to stop offering it.', $refused->json('error.message'));
            $this->assertTrue($this->stored(Document::class)->whereKey($agreement->id)->value('signing'));
        }
    }

    public function test_signing_is_not_cleared_from_an_agreement_an_area_lists_and_is_from_one_that_holds_memberships_and_from_one_that_does_neither(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentSigningDelete, Permission::MessagesDocumentSigningEdit]);
        $holding = $this->agreement(holdsMemberships: true);
        [$listed, $area] = $this->listedOnAnArea();
        $plain = $this->agreement(holdsMemberships: false);

        $refused = $this->callOperation('DELETE', "/api/v1/documents/{$listed->public_id}/signing", headers: $this->withTagOf("/api/v1/documents/{$listed->public_id}", $as))->assertStatus(409)->assertJsonPath('error.code', 'documentInUse');
        $this->assertSame("You can't turn off signing while {$area} requires it. Take it off that area's requirements first.", $refused->json('error.message'));
        $this->assertSame(1, $this->stored(Document::class)->whereKey($listed->id)->where('signing', true)->count());
        $this->callOperation('DELETE', "/api/v1/documents/{$holding->public_id}/signing", headers: $this->withTagOf("/api/v1/documents/{$holding->public_id}", $as))->assertStatus(200)->assertJsonPath('signing', null);
        $this->assertNull($this->stored(Document::class)->whereKey($holding->id)->value('signing_holds_memberships_from'), 'Clearing signing ends the hold with it.');
        $this->callOperation('DELETE', "/api/v1/documents/{$plain->public_id}/signing", headers: $this->withTagOf("/api/v1/documents/{$plain->public_id}", $as))->assertStatus(200)->assertJsonPath('signing', null);
    }

    /**
     * An agreement listed on an area of the test's own, inside another of its own so the areas at the top list
     * nothing more, with the area's name.
     *
     * @return array{0: Document, 1: string}
     */
    private function listedOnAnArea(): array
    {
        $agreement = $this->agreement(holdsMemberships: false);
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
