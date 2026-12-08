<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\RenewalMethod;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Certifications\Certification;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\Certifications\Certifications;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Certifications\CertificationFacts;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Permissions\RoleDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\Documents\CountingPermissionAnswer;

/**
 * The operations on documents (docs/design.md CNT-1 to CNT-4): making a document and publishing its text keeps
 * every version with who made it; a document for a set of people is read by the people in it and refused to anyone else
 * with its audience named, and its files with it; a document for everyone is read by anyone; each answered as it
 * declares, refusing a field it does not declare and an id it does not know, never stored along the way.
 */
final class DocumentOperationsTest extends DocumentsTestCase
{
    public function test_a_document_is_made_as_its_first_version_under_the_admin_audited_and_answered_as_declared(): void
    {
        [$admin, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate, Permission::MessagesDocumentView]);

        $response = $this->callOperation('POST', '/api/v1/documents', ['title' => 'Workshop rules', 'body' => "# Before you start\r\n\r\n- Sign in.", 'audience' => ['set' => 'goodStanding']], [...$as, 'Idempotency-Key' => 'document-'.$this->unknownId()->value]);

        $response->assertStatus(201);
        $this->assertSame(['id', 'etag', 'title', 'version', 'changedAt', 'audience', 'inMenu', 'signing', 'retiredAt', 'yours', 'audienceInUse', 'linkAddress', 'bodyFormat', 'body', 'pdf', 'files', 'courses', 'certifications'], array_keys((array) $response->json()));
        $response->assertJsonPath('title', 'Workshop rules')->assertJsonPath('body', "# Before you start\n\n- Sign in.")
            ->assertJsonPath('audience', ['set' => 'goodStanding', 'record' => null])->assertJsonPath('inMenu', true)->assertJsonPath('version', 1)->assertJsonPath('retiredAt', null)->assertJsonPath('files', [])
            ->assertJsonPath('yours.mayChange', true)->assertJsonPath('audienceInUse', true);
        $id = (string) $response->json('id');
        $entry = DB::table('audit_entries')->where('record_type', 'document')->where('record_public_id', $id)->sole();
        $this->assertSame(['created', $admin->public_id, 'createDocument'], [$entry->action, $entry->actor_person_id, $entry->operation_id]);
        $this->callOperation('GET', "/api/v1/documents/{$id}/versions", headers: $as)->assertStatus(200)
            ->assertJsonPath('items.0.number', 1)->assertJsonPath('items.0.madeByPersonId', $admin->public_id)->assertJsonCount(1, 'items');
    }

    public function test_a_document_is_made_once_under_one_idempotency_key_and_not_at_all_without_one(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $body = ['title' => 'Once '.$this->unknownId()->value, 'body' => 'Text.', 'audience' => null];
        $headers = [...$as, 'Idempotency-Key' => 'document-'.$this->unknownId()->value];

        $this->callOperation('POST', '/api/v1/documents', $body, $as)->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');
        $first = $this->callOperation('POST', '/api/v1/documents', $body, $headers)->assertStatus(201);
        $second = $this->callOperation('POST', '/api/v1/documents', $body, $headers)->assertStatus(201);

        $this->assertSame($first->json('id'), $second->json('id'));
        $this->assertSame(1, DB::table('document_versions')->where('title', $body['title'])->count());
    }

    public function test_a_published_version_keeps_the_version_before_it_and_the_same_text_again_makes_none(): void
    {
        [$admin, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate, Permission::MessagesDocumentView]);
        $document = $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding), "The first words.\n");
        $path = '/api/v1/documents/'.$document->public_id;
        $title = $this->current($document)->title;

        $this->publish($path, ['title' => $title, 'body' => "The second words.\r\nAnd a line."], $as)->assertStatus(201)
            ->assertJsonPath('version', 2)->assertJsonPath('body', "The second words.\nAnd a line.")->assertJsonPath('audience.set', 'goodStanding');
        $this->publish($path, ['title' => $title, 'body' => "The second words.\nAnd a line."], $as)->assertStatus(201)->assertJsonPath('version', 2);

        $this->callOperation('GET', $path.'/versions/1', headers: $as)->assertStatus(200)
            ->assertJsonPath('body', "The first words.\n")->assertJsonPath('madeByPersonId', null)->assertJsonMissingPath('audience');
        $this->callOperation('GET', $path.'/versions/2', headers: $as)->assertStatus(200)
            ->assertJsonPath('body', "The second words.\nAnd a line.")->assertJsonPath('madeByPersonId', $admin->public_id);
        $this->callOperation('GET', $path.'/versions', headers: $as)->assertStatus(200)->assertJsonCount(2, 'items')
            ->assertJsonPath('items.0.number', 1)->assertJsonPath('items.1.number', 2);
        $this->assertSame(2, $this->rowsOf('document_versions', $document->id));
    }

    public function test_a_document_is_for_the_holders_of_a_certification_and_never_for_an_event_s_registrants_the_instructors_or_a_course_s_completers(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $certification = DB::transaction(fn (): Certification => $this->app->make(Certifications::class)->create(new CertificationFacts('Certification '.$this->unknownId()->value, '', null, null, 0, 0, [RenewalMethod::Grant], null, null, true)));
        $body = ['title' => 'For holders', 'body' => 'Text.'];
        $made = fn (array $audience): TestResponse => $this->callOperation('POST', '/api/v1/documents', [...$body, 'audience' => $audience], [...$as, 'Idempotency-Key' => 'document-'.$this->unknownId()->value]);
        $unknown = $made(['set' => 'nobodyAtAll'])->assertStatus(400);

        foreach (['eventRegistrants' => ['set' => 'eventRegistrants', 'recordId' => $this->unknownId()->value], 'instructors' => ['set' => 'instructors'], 'completedCourse' => ['set' => 'completedCourse', 'recordId' => $this->unknownId()->value]] as $set => $audience) {
            $refused = $made($audience)->assertStatus(400);
            $this->assertSame([$unknown->json('error.code'), ['audience.set']], [$refused->json('error.code'), array_keys((array) $refused->json('error.fields'))], "A document is refused {$set} as a set not known.");
        }
        $made(['set' => 'certificationHolders', 'recordId' => $certification->public_id])->assertStatus(201)
            ->assertJsonPath('audience.set', 'certificationHolders')->assertJsonPath('audience.record.id', $certification->public_id)->assertJsonPath('audience.record.name', $certification->name);
    }

    public function test_an_input_the_document_does_not_take_is_refused_and_changes_nothing(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $headers = [...$as, 'Idempotency-Key' => 'document-'.$this->unknownId()->value];
        $body = ['title' => 'Refused', 'body' => 'Text.', 'audience' => null];
        $document = $this->documents->document();
        $before = DB::table('documents')->count();

        $this->callOperation('POST', '/api/v1/documents', [...$body, 'version' => 3], $headers)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['version']]]);
        $this->callOperation('POST', '/api/v1/documents', [...$body, 'title' => ''], $headers)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['title']]]);
        $this->callOperation('POST', '/api/v1/documents', [...$body, 'body' => "Bell \x07 rings."], $headers)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['body']]]);
        $this->callOperation('POST', '/api/v1/documents', [...$body, 'audience' => ['set' => 'onPlan']], $headers)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['audience']]]);
        $this->callOperation('POST', '/api/v1/documents', [...$body, 'audience' => ['set' => 'goodStanding', 'recordId' => $this->unknownId()->value]], $headers)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['audience']]]);
        $this->callOperation('POST', '/api/v1/documents', [...$body, 'audience' => ['set' => 'roleHolders', 'recordId' => $this->unknownId()->value]], $headers)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['audience']]]);
        $this->callOperation('PATCH', '/api/v1/documents/'.$document->public_id, [], $this->withTagOf('/api/v1/documents/'.$document->public_id, $as))->assertStatus(400);
        $this->callOperation('PATCH', '/api/v1/documents/'.$document->public_id, ['audience' => ['set' => 'onPlan', 'recordId' => $this->unknownId()->value]], $this->withTagOf('/api/v1/documents/'.$document->public_id, $as))->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');

        $this->assertSame($before, DB::table('documents')->count());
        $this->assertSame(1, $this->rowsOf('document_versions', $document->id));
    }

    public function test_a_members_document_is_read_by_a_member_and_refused_to_a_lapsed_member_with_its_audience_named(): void
    {
        [, $good] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        [, $lapsed] = $this->memberSignedIn(fn (): Membership => $this->fixture->lapsed());
        $document = $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding), 'For members.');
        $path = '/api/v1/documents/'.$document->public_id;

        $this->callOperation('GET', $path, headers: $good)->assertStatus(200)->assertJsonPath('body', 'For members.')->assertJsonPath('audience.set', 'goodStanding');
        $refused = $this->callOperation('GET', $path, headers: $lapsed)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
        $this->assertStringContainsString('members in good standing', (string) $refused->json('error.message'));
        $this->callOperation('GET', $path)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes')->assertJsonPath('error.audience.set', 'goodStanding');

        $this->assertContains($document->public_id, $this->listed('/api/v1/documents', $good));
        $this->assertNotContains($document->public_id, $this->listed('/api/v1/documents', $lapsed));
        $this->assertNotContains($document->public_id, $this->listed('/api/v1/documents', []));
    }

    public function test_a_personal_token_reads_a_document_for_a_set_its_person_is_in_and_is_refused_one_they_are_not_in(): void
    {
        $holder = $this->stored(Person::class)->whereKey($this->fixture->inGoodStanding()->person_id)->firstOrFail();
        [, $personal] = $this->signedInWithPersonalToken(person: $holder);
        $document = $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        [$file] = $this->documents->file($document);
        $open = $this->documents->document();

        [, $outside] = $this->signedInWithPersonalToken();

        // A personal token reads as its person does (API-18): the set its person is in, and no other.
        $this->callOperation('GET', '/api/v1/documents/'.$document->public_id, headers: $personal)->assertStatus(200);
        $listed = $this->listed('/api/v1/documents', $personal);
        $this->assertContains($open->public_id, $listed);
        $this->assertContains($document->public_id, $listed);
        $this->callOperation('GET', '/api/v1/documents/'.$open->public_id, headers: $personal)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/documents/'.$document->public_id.'/files/'.$file->public_id, headers: $personal)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/documents/'.$document->public_id, headers: $outside)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
        $this->assertNotContains($document->public_id, $this->listed('/api/v1/documents', $outside));
        $this->callOperation('GET', '/api/v1/documents/'.$document->public_id.'/files/'.$file->public_id, headers: $outside)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
    }

    public function test_a_document_for_a_role_is_read_by_its_holders_alone(): void
    {
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Readers '.$this->ids->next()->value, []));
        $another = $this->app->make(RoleService::class)->create(new RoleDefinition('Others '.$this->ids->next()->value, []));
        [$holder, $asHolder] = $this->signedIn();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($holder, $role, null, ActedBy::system()));
        [$outsider, $other] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        // The outsider holds a role too, another one: holding a role is not holding this one.
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($outsider, $another, null, ActedBy::system()));
        $document = $this->documents->document(new PeopleSetChoice(PeopleSetKey::RoleHolders, $role->public_id));

        $this->callOperation('GET', '/api/v1/documents/'.$document->public_id, headers: $asHolder)->assertStatus(200)->assertJsonPath('audience.record.id', $role->public_id)->assertJsonPath('audience.record.name', $role->name);
        $this->callOperation('GET', '/api/v1/documents/'.$document->public_id, headers: $other)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
        $this->assertContains($document->public_id, $this->listed('/api/v1/documents', $asHolder));
        $this->assertNotContains($document->public_id, $this->listed('/api/v1/documents', $other));
    }

    public function test_a_members_documents_file_is_refused_the_same_way_and_has_no_guessable_address(): void
    {
        [, $good] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        [, $lapsed] = $this->memberSignedIn(fn (): Membership => $this->fixture->lapsed());
        $document = $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        $bytes = $this->picture();
        [$file] = $this->documents->file($document, 'plan.png', $bytes);
        [$otherFile] = $this->documents->file($this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding)));
        $path = '/api/v1/documents/'.$document->public_id.'/files/'.$file->public_id;

        $read = $this->callOperation('GET', $path, headers: $good)->assertStatus(200);
        $this->assertSame($bytes, $read->streamedContent());
        $this->assertSame('image/png', $read->headers->get('Content-Type'));
        $this->assertStringStartsWith('attachment; filename=plan.png', (string) $read->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $read->headers->get('X-Content-Type-Options'));
        $this->callOperation('GET', $path, headers: $lapsed)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
        $this->callOperation('GET', $path)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
        $this->callOperation('GET', '/api/v1/documents/'.$document->public_id.'/files/'.$otherFile->public_id, headers: $good)->assertStatus(404)->assertJsonPath('error.code', 'notFound');

        $this->assertMatchesRegularExpression('/^[0-9A-Za-z]{22}$/', $file->public_id, 'The address holds a random id, never a count or the name.');
        $this->callOperation('GET', '/api/v1/documents/'.$document->public_id, headers: $good)->assertStatus(200)
            ->assertJsonPath('files.0.id', $file->public_id)->assertJsonPath('files.0.name', 'plan.png')->assertJsonPath('files.0.type', 'png')->assertJsonPath('files.0.sizeBytes', strlen($bytes));
    }

    public function test_a_document_for_everyone_is_read_and_listed_by_anyone_signed_in_or_not(): void
    {
        [, $good] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        $document = $this->documents->document(null, 'For everyone.');
        $bytes = $this->picture();
        [$file] = $this->documents->file($document, 'map.png', $bytes);
        $path = '/api/v1/documents/'.$document->public_id;

        foreach ([[], $good] as $caller) {
            $this->assertContains($document->public_id, $this->listed('/api/v1/documents', $caller));
            $this->callOperation('GET', $path, headers: $caller)->assertStatus(200)->assertJsonPath('body', 'For everyone.')->assertJsonPath('audience', null)->assertJsonPath('yours.mayChange', false);
            $this->assertSame($bytes, $this->callOperation('GET', $path.'/files/'.$file->public_id, headers: $caller)->assertStatus(200)->streamedContent());
        }
    }

    public function test_a_documents_text_with_markup_is_kept_as_written_and_answered_only_as_json_text(): void
    {
        $body = "# Notice\n<script>alert(1)</script> <b>bold</b> & <img src=x onerror=alert(2)>";
        $document = $this->documents->document(null, $body);

        $response = $this->callOperation('GET', '/api/v1/documents/'.$document->public_id)->assertStatus(200);

        $this->assertSame($body, $response->json('body'));
        $this->assertStringStartsWith('application/json', (string) $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'), 'No browser guesses that the answer is a page.');
        $raw = (string) $response->getContent();
        foreach (['<', '>', '&'] as $markup) {
            $this->assertStringNotContainsString($markup, $raw, 'The answer\'s bytes hold no markup character as it is.');
        }
        $this->assertStringContainsString('\u003Cscript\u003E', $raw);
        $this->assertStringContainsString('\u0026', $raw);
        $this->assertSame($body, $this->stored(DocumentVersion::class)->where('document_id', $document->id)->value('body'));
    }

    public function test_a_file_put_again_at_its_name_keeps_its_id_a_file_not_taken_is_refused_and_a_removed_file_is_gone(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $document = $this->documents->document();
        $path = '/api/v1/documents/'.$document->public_id.'/files/';
        $names = '/api/v1/documents/'.$document->public_id.'/fileNames/';
        $first = $this->picture();
        $second = $this->picture();

        $put = $this->putFile($names.'hall.png', $first, $as)->assertStatus(200)->assertJsonPath('name', 'hall.png')->assertJsonPath('type', 'png');
        $id = (string) $put->json('id');
        $this->putFile($names.'hall.png', $second, $this->withTagOf('/api/v1/documents/'.$document->public_id, $as))->assertStatus(200)->assertJsonPath('id', $id)->assertJsonPath('sizeBytes', strlen($second));
        $this->assertSame($second, $this->callOperation('GET', '/api/v1/documents/'.$document->public_id.'/files/'.$id)->streamedContent());
        $this->assertSame(2, DB::table('stored_files')->where('purpose', 'documentFile')->where('owner_id', $document->id)->count(), 'The file it replaced stays with the version that held it.');

        $this->putFile($names.'program.bin', "MZ\x90\x00\x03\x00\x00\x00".random_bytes(200), $as)->assertStatus(422)->assertJsonPath('error.code', 'fileRefused');
        $markup = $this->putFile($names.'notes.html', '<html><script>alert(1)</script></html>', $as)->assertStatus(200)->assertJsonPath('type', 'text');
        $served = $this->callOperation('GET', '/api/v1/documents/'.$document->public_id.'/files/'.$markup->json('id'))->assertStatus(200);
        $this->assertStringStartsWith('text/plain', (string) $served->headers->get('Content-Type'), 'Markup in a file is served as the text it is, never as a page.');
        $this->assertStringStartsWith('attachment;', (string) $served->headers->get('Content-Disposition'));
        $this->callOperation('DELETE', $path.$markup->json('id'), headers: $as)->assertStatus(204);
        $this->putFile($names.'..', $first, $as)->assertStatus(404);
        $this->putFile($names.'hall.png?name=other', $first, $as)->assertStatus(400);

        $this->callOperation('DELETE', $path.$id, headers: $as)->assertStatus(204);
        $this->callOperation('GET', '/api/v1/documents/'.$document->public_id.'/files/'.$id)->assertStatus(404);
        $this->assertSame(0, $this->rowsOf('document_files', $document->id));
        $this->assertSame(3, DB::table('stored_files')->where('purpose', 'documentFile')->where('owner_id', $document->id)->count(), 'What a version held stays with it.');
    }

    public function test_retiring_a_document_takes_its_files_off_keeps_its_versions_and_shows_it_to_nobody(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate, Permission::MessagesDocumentView]);
        [, $good] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        $document = $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        $open = $this->documents->document();
        $this->documents->file($document);
        $this->documents->file($open);
        $path = '/api/v1/documents/'.$document->public_id;

        $retired = $this->callOperation('DELETE', $path, headers: $this->withTagOf($path, $as))->assertStatus(200)->assertJsonPath('files', []);
        $this->assertNotNull($retired->json('retiredAt'));
        $this->callOperation('DELETE', $path, headers: $this->withTagOf($path, $as))->assertStatus(200)->assertJsonPath('retiredAt', $retired->json('retiredAt'));
        $this->callOperation('DELETE', '/api/v1/documents/'.$open->public_id, headers: $this->withTagOf('/api/v1/documents/'.$open->public_id, $as))->assertStatus(200);

        $this->assertSame(0, DB::table('document_files')->whereIn('document_id', [$document->id, $open->id])->count());
        $this->assertSame(2, DB::table('stored_files')->where('purpose', 'documentFile')->whereIn('owner_id', [$document->id, $open->id])->count(), 'What a version held stays with it.');
        $this->callOperation('GET', $path, headers: $good)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/documents/'.$open->public_id)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertNotContains($document->public_id, $this->listed('/api/v1/documents', $good));
        $this->assertNotContains($open->public_id, $this->listed('/api/v1/documents', []));
        $this->callOperation('PATCH', $path, ['inMenu' => false], $this->withTagOf($path, $as))->assertStatus(409)->assertJsonPath('error.code', 'documentRetired');
        $this->publish($path, ['title' => 'Back again', 'body' => ''], $as)->assertStatus(409)->assertJsonPath('error.code', 'documentRetired');
        $this->putFile($path.'/fileNames/late.png', $this->picture(), $as)->assertStatus(409)->assertJsonPath('error.code', 'documentRetired');
        $this->callOperation('GET', $path.'/versions/1', headers: $as)->assertStatus(200);
        $this->assertNotContains($document->public_id, $this->listed('/api/v1/documents', $as), 'The list leaves a retired document out.');
        $this->assertContains($document->public_id, $this->listed('/api/v1/documents?retired=true', $as), 'And gives it with the retired ones.');
        $this->assertSame(1, $this->stored(Document::class)->whereKey($document->id)->count());
    }

    public function test_the_operations_are_refused_without_their_permission_and_the_admins_with_a_personal_token(): void
    {
        $document = $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        [, $member] = $this->signedIn();
        $create = ['title' => 'Taken over', 'body' => '', 'audience' => null];

        $this->callOperation('POST', '/api/v1/documents', $create, [...$member, 'Idempotency-Key' => 'document-'.$this->unknownId()->value])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('PATCH', '/api/v1/documents/'.$document->public_id, ['inMenu' => false], $this->withTagOf('/api/v1/documents/'.$document->public_id, $member))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('DELETE', '/api/v1/documents/'.$document->public_id, headers: $this->withTagOf('/api/v1/documents/'.$document->public_id, $member))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/documents/'.$document->public_id.'/versions', headers: $member)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
        $this->putFile('/api/v1/documents/'.$document->public_id.'/fileNames/a.png', $this->picture(), $member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertSame(1, $this->rowsOf('document_versions', $document->id));
        $this->assertSame(0, $this->rowsOf('document_files', $document->id));
    }

    public function test_an_unknown_document_version_or_file_is_not_found(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate, Permission::MessagesDocumentView]);
        [, $good] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        $document = $this->documents->document();
        $unknown = $this->unknownId()->value;

        foreach (['/api/v1/documents/'.$unknown, '/api/v1/documents/'.$document->public_id.'/files/'.$unknown] as $path) {
            $this->callOperation('GET', $path)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        }
        $this->callOperation('GET', '/api/v1/documents/'.$unknown, headers: $good)->assertStatus(404);
        $this->callOperation('PATCH', '/api/v1/documents/'.$unknown, ['inMenu' => false], $this->withTagOf('/api/v1/documents/'.$unknown, $as))->assertStatus(404);
        $this->publish('/api/v1/documents/'.$unknown, ['title' => 'No page', 'body' => ''], $as)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/documents/'.$document->public_id.'/versions/2', headers: $as)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/documents/'.$document->public_id.'/versions/0', headers: $as)->assertStatus(404);
        $this->callOperation('DELETE', '/api/v1/documents/'.$document->public_id.'/files/'.$unknown, headers: $as)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/documents?cursor=madeUp')->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['cursor']]]);
        $this->callOperation('GET', '/api/v1/documents?cursor=madeUp', headers: $good)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['cursor']]]);
    }

    public function test_a_document_for_a_plan_is_read_by_the_members_on_that_plan_and_not_by_those_on_another(): void
    {
        $plan = $this->fixture->plan();
        $otherPlan = $this->fixture->plan();
        [, $onPlan] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding($plan));
        [, $onOther] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding($otherPlan));
        $document = $this->documents->document(new PeopleSetChoice(PeopleSetKey::OnPlan, $plan->public_id), 'For one plan.');

        $this->callOperation('GET', '/api/v1/documents/'.$document->public_id, headers: $onPlan)->assertStatus(200)->assertJsonPath('audience.record.id', $plan->public_id)->assertJsonPath('audience.record.name', $plan->name);
        $this->callOperation('GET', '/api/v1/documents/'.$document->public_id, headers: $onOther)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
        $this->assertContains($document->public_id, $this->listed('/api/v1/documents', $onPlan));
        $this->assertNotContains($document->public_id, $this->listed('/api/v1/documents', $onOther));
    }

    public function test_a_public_document_made_for_a_set_is_refused_to_a_visitor_with_its_file_and_is_theirs_again_when_made_public_again(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        [, $good] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        $document = $this->documents->document(null, 'Open words.');
        $bytes = $this->picture();
        [$file] = $this->documents->file($document, 'open.png', $bytes);
        $path = '/api/v1/documents/'.$document->public_id;

        $this->callOperation('PATCH', $path, ['audience' => ['set' => 'goodStanding']], $this->withTagOf($path, $as))->assertStatus(200);

        $this->callOperation('GET', $path)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
        $this->callOperation('GET', $path.'/files/'.$file->public_id)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
        $this->assertNotContains($document->public_id, $this->listed('/api/v1/documents', []));
        $this->callOperation('GET', $path, headers: $good)->assertStatus(200)->assertJsonPath('audience.set', 'goodStanding');
        $this->assertSame($bytes, $this->callOperation('GET', $path.'/files/'.$file->public_id, headers: $good)->assertStatus(200)->streamedContent());
        $this->assertContains($document->public_id, $this->listed('/api/v1/documents', $good));

        $this->callOperation('PATCH', $path, ['audience' => null], $this->withTagOf($path, $as))->assertStatus(200);

        $this->callOperation('GET', $path)->assertStatus(200)->assertJsonPath('body', 'Open words.');
        $this->assertSame($bytes, $this->callOperation('GET', $path.'/files/'.$file->public_id)->assertStatus(200)->streamedContent());
        $this->assertContains($document->public_id, $this->listed('/api/v1/documents', []));
        $this->assertContains($document->public_id, $this->listed('/api/v1/documents', $good));
    }

    public function test_an_outsider_is_refused_a_members_document_file_alike_whether_the_id_names_a_file_and_a_member_is_told_it_is_not_found(): void
    {
        [, $good] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        [, $lapsed] = $this->memberSignedIn(fn (): Membership => $this->fixture->lapsed());
        $document = $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        [$file] = $this->documents->file($document);
        [$elsewhere] = $this->documents->file($this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding)));
        $path = '/api/v1/documents/'.$document->public_id.'/files/';

        $named = $this->callOperation('GET', $path.$file->public_id, headers: $lapsed)->assertStatus(403);
        foreach ([$this->unknownId()->value, $elsewhere->public_id] as $notHere) {
            $refused = $this->callOperation('GET', $path.$notHere, headers: $lapsed)->assertStatus(403);
            $this->assertSame($named->json('error'), $refused->json('error'), 'The outsider cannot tell a file of the page from an id that names none.');
            $this->callOperation('GET', $path.$notHere, headers: $good)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        }
        [, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $this->callOperation('DELETE', $path.$this->unknownId()->value, headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_a_document_may_have_an_empty_body_made_and_changed_through_the_operations(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);

        $made = $this->callOperation('POST', '/api/v1/documents', ['title' => 'Only files', 'body' => '', 'audience' => null], [...$as, 'Idempotency-Key' => 'document-'.$this->unknownId()->value])
            ->assertStatus(201)->assertJsonPath('body', '');
        $path = '/api/v1/documents/'.$made->json('id');
        $this->publish($path, ['title' => 'Only files', 'body' => "Some words.\n"], $as)->assertStatus(201)->assertJsonPath('version', 2);
        $this->publish($path, ['title' => 'Only files', 'body' => '   '], $as)->assertStatus(201)->assertJsonPath('body', '   ')->assertJsonPath('version', 3);
        $this->publish($path, ['title' => 'Only files', 'body' => ''], $as)->assertStatus(201)->assertJsonPath('body', '')->assertJsonPath('version', 4);
        $this->publish($path, ['title' => '', 'body' => ''], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['title']]]);
    }

    public function test_a_title_that_ends_in_a_line_feed_or_holds_a_control_of_direction_is_refused_through_the_operation(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $headers = [...$as, 'Idempotency-Key' => 'document-'.$this->unknownId()->value];
        $before = DB::table('documents')->count();

        foreach (["Title\n", "Pay \u{202E}fdp.exe", "Next \u{85}line"] as $title) {
            $this->callOperation('POST', '/api/v1/documents', ['title' => $title, 'body' => 'Text.', 'audience' => null], $headers)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['title']]]);
        }
        $this->callOperation('POST', '/api/v1/documents', ['title' => 'Body', 'body' => "Line \u{2028} split", 'audience' => null], $headers)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['body']]]);

        $this->assertSame($before, DB::table('documents')->count());
    }

    public function test_a_version_written_from_a_tag_the_document_has_moved_past_is_refused_and_changes_nothing(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $document = $this->documents->document(null, "The first words.\n");
        $path = '/api/v1/documents/'.$document->public_id;
        $text = static fn (string $body): array => ['title' => 'Two admins', 'body' => $body];
        $read = $this->withTagOf($path, $as);

        $this->publish($path, $text("One admin's words.\n"), $read)->assertStatus(201)->assertJsonPath('version', 2);
        $refused = $this->publish($path, $text("Another admin's words.\n"), $read)->assertStatus(412)->assertJsonPath('error.code', 'changedSinceRead');
        $this->assertSame('Someone changed this since you opened it. Open it again and make your change there.', $refused->json('error.message'));
        $second = $this->withTagOf($path, $as);
        $this->putFile($path.'/fileNames/plan.png', $this->picture(), $as)->assertStatus(200);
        $this->publish($path, $text("Another admin's words.\n"), $second)->assertStatus(412)->assertJsonPath('error.code', 'changedSinceRead');

        $this->assertSame(3, $this->rowsOf('document_versions', $document->id), 'A file added makes a version of its own, and nothing refused makes one.');
        $this->assertSame("One admin's words.\n", $this->callOperation('GET', '/api/v1/documents/'.$document->public_id)->json('body'));
        $this->publish($path, $text("Another admin's words.\n"), $as)->assertStatus(201)->assertJsonPath('version', 4);
    }

    public function test_a_refusal_that_a_document_is_for_another_set_is_not_counted_as_a_refused_permission(): void
    {
        [$lapsedMember, $lapsed] = $this->memberSignedIn(fn (): Membership => $this->fixture->lapsed());
        $document = $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        [$file] = $this->documents->file($document);

        for ($tries = 0; $tries < 3; $tries++) {
            $this->callOperation('GET', '/api/v1/documents/'.$document->public_id, headers: $lapsed)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
            $this->callOperation('GET', '/api/v1/documents/'.$document->public_id.'/files/'.$file->public_id, headers: $lapsed)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
        }
        $this->assertSame(0, $this->refusalsCounted($lapsedMember));

        $this->callOperation('GET', '/api/v1/documents/'.$document->public_id.'/versions', headers: $lapsed)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
        $this->assertSame(0, $this->refusalsCounted($lapsedMember), 'Its versions are refused as the document is.');
    }

    public function test_the_list_of_a_callers_documents_asks_once_for_each_audience_and_not_once_for_each_document(): void
    {
        [, $good] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        $plan = $this->fixture->plan();
        for ($made = 0; $made < 4; $made++) {
            $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding));
            $this->documents->document(new PeopleSetChoice(PeopleSetKey::OnPlan, $plan->public_id));
        }
        $counting = new CountingPermissionAnswer($this->app->make(PermissionAnswer::class));
        $this->app->instance(PermissionAnswer::class, $counting);

        $this->callOperation('GET', '/api/v1/documents?limit=200', headers: $good)->assertStatus(200);

        $this->assertContains('goodStanding/', $counting->audiencesAsked);
        $this->assertSame(array_values(array_unique($counting->audiencesAsked)), $counting->audiencesAsked, 'No audience is asked about twice.');
    }

    /**
     * How many refusals of a permission are counted against a person.
     *
     * @param  Person  $person  The person.
     */
    private function refusalsCounted(Person $person): int
    {
        return (int) DB::table('security_events')->where('type', 'permissionRefused')->where('subject', 'person:'.$person->public_id)->sum('count');
    }

    /**
     * The ids of every document a list answers a caller, following its cursor.
     *
     * @param  string  $path  The list's path.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return list<string>
     */
    private function listed(string $path, array $headers): array
    {
        $ids = [];
        $cursor = null;
        do {
            $response = $this->callOperation('GET', $path.(str_contains($path, '?') ? '&' : '?').'limit=200'.($cursor === null ? '' : '&cursor='.$cursor), headers: $headers)->assertStatus(200);
            foreach ((array) $response->json('items') as $item) {
                $ids[] = (string) ((array) $item)['id'];
            }
            $next = $response->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
        } while ($cursor !== null);

        return $ids;
    }
}
