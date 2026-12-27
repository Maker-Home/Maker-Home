<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Enums\Catalogue\Permission;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Certifications\CertificationDocument;
use App\Models\Documents\Document;
use App\Services\Documents\AttachedDocuments;
use App\Services\Documents\DocumentRepository;
use App\Support\ActedBy;
use App\Support\PeopleSets\PeopleSetChoice;
use Illuminate\Support\Facades\DB;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * The documents a program and a certification carry, set whole by the record's change and answered to each reader
 * as far as they may read each (CNT-7).
 */
final class AttachedDocumentsTest extends AttachedDocumentsTestCase
{
    public function test_a_program_carries_documents_in_order_replaced_whole_and_emptied(): void
    {
        $program = $this->program();
        [, $admin] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView]);
        $path = '/api/v1/programs/'.$program->public_id;
        [$one, $two, $three] = [$this->procedure(), $this->procedure(), $this->procedure()];

        $this->callOperationFromRead('PATCH', $path, ['documentIds' => [$two->public_id, $one->public_id]], $admin)->assertStatus(200)
            ->assertJsonPath('documents.*.id', [$two->public_id, $one->public_id])->assertJsonPath('documents.0.mustBeSigned', false)
            ->assertJsonPath('documents.0.title', $this->current($two)->title);
        $this->callOperationFromRead('PATCH', $path, ['documentIds' => [$three->public_id, $two->public_id]], $admin)->assertStatus(200)
            ->assertJsonPath('documents.*.id', [$three->public_id, $two->public_id]);
        $this->callOperation('GET', $path, headers: $admin)->assertStatus(200)->assertJsonPath('documents.*.id', [$three->public_id, $two->public_id]);
        $this->callOperationFromRead('PATCH', $path, ['documentIds' => []], $admin)->assertStatus(200)->assertJsonPath('documents', []);

        $this->assertSame(0, $this->rowsOf('program_documents', $two->id));
    }

    public function test_a_program_is_made_with_its_documents_in_order_and_without_asking_for_reviews(): void
    {
        [, $admin] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView]);
        [$one, $two] = [$this->procedure(), $this->procedure()];
        $body = ['type' => 'class', 'name' => 'Safety class '.$this->unknownId()->value, 'reviewsAsked' => false, 'documentIds' => [$two->public_id, $one->public_id]];

        $made = $this->callOperationFromRead('POST', '/api/v1/programs', $body, [...$admin, 'Idempotency-Key' => 'program-'.self::idempotencyKey()])->assertStatus(201)
            ->assertJsonPath('reviewsAsked', false)->assertJsonPath('documents.*.id', [$two->public_id, $one->public_id]);

        $this->callOperation('GET', '/api/v1/programs/'.$made->json('id'), headers: $admin)->assertStatus(200)
            ->assertJsonPath('reviewsAsked', false)->assertJsonPath('documents.*.id', [$two->public_id, $one->public_id]);
    }

    public function test_a_certification_carries_documents_in_order_replaced_whole_and_emptied_and_each_change_is_audited(): void
    {
        $certification = $this->certificationIn(null);
        [, $admin] = $this->signedIn([Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate, Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate, Permission::CertificationsCertificationView]);
        $path = '/api/v1/certifications/'.$certification->public_id;
        [$one, $two] = [$this->procedure(), $this->procedure()];

        $this->callOperationFromRead('PATCH', $path, ['documentIds' => [$one->public_id, $two->public_id]], $admin)->assertStatus(200)
            ->assertJsonPath('documents.*.id', [$one->public_id, $two->public_id]);
        $ties = DB::table('certification_documents')->where('certification_id', $certification->id)->pluck('public_id')->all();
        $this->callOperationFromRead('PATCH', $path, ['documentIds' => [$two->public_id, $one->public_id]], $admin)->assertStatus(200)
            ->assertJsonPath('documents.*.id', [$two->public_id, $one->public_id]);
        $this->callOperationFromRead('PATCH', $path, ['documentIds' => []], $admin)->assertStatus(200)->assertJsonPath('documents', []);

        $actions = DB::table('audit_entries')->where('record_type', 'certificationDocument')->where('operation_id', 'changeCertification')->whereIn('record_public_id', $ties)->orderBy('id')->pluck('action')->all();
        $this->assertSame(['created', 'created', 'updated', 'updated', 'deleted', 'deleted'], $actions);
    }

    public function test_a_certification_is_made_with_its_documents_in_order_and_one_refused_makes_nothing(): void
    {
        [, $admin] = $this->signedIn([Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate, Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate, Permission::CertificationsCertificationView]);
        [$one, $two] = [$this->procedure(), $this->procedure()];
        $name = 'Track saw '.$this->unknownId()->value;

        $made = $this->callOperationFromRead('POST', '/api/v1/certifications', ['name' => $name, 'documentIds' => [$two->public_id, $one->public_id]], [...$admin, 'Idempotency-Key' => 'certification-'.self::idempotencyKey()])
            ->assertStatus(201)->assertJsonPath('documents.*.id', [$two->public_id, $one->public_id]);
        $this->callOperation('GET', '/api/v1/certifications/'.$made->json('id'), headers: $admin)->assertStatus(200)->assertJsonPath('documents.*.id', [$two->public_id, $one->public_id]);

        $refused = $name.' again';
        $this->callOperationFromRead('POST', '/api/v1/certifications', ['name' => $refused, 'documentIds' => [$one->public_id, $this->unknownId()->value]], [...$admin, 'Idempotency-Key' => 'certification-'.self::idempotencyKey()])
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->assertSame(0, DB::table('certifications')->where('name', $refused)->count(), 'A certification whose documents are refused is not made.');
    }

    public function test_a_list_of_twenty_one_a_repeat_an_unknown_and_a_retired_document_are_refused_and_nothing_is_changed(): void
    {
        $program = $this->program();
        [, $admin] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView]);
        $path = '/api/v1/programs/'.$program->public_id;
        $kept = $this->procedure();
        $this->carriedByProgram($program, [$kept]);
        $retired = $this->procedure();
        $this->app->make(DocumentRepository::class)->retire($retired, ActedBy::system(), null);
        $many = [];
        for ($made = 0; $made <= AttachedDocuments::MOST; $made++) {
            $many[] = $this->procedure()->public_id;
        }

        $this->callOperationFromRead('PATCH', $path, ['documentIds' => $many], $admin)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->callOperationFromRead('PATCH', $path, ['documentIds' => [$kept->public_id, $kept->public_id]], $admin)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->callOperationFromRead('PATCH', $path, ['documentIds' => [$this->unknownId()->value]], $admin)->assertStatus(422)
            ->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['documentIds.0']]]);
        $this->callOperationFromRead('PATCH', $path, ['documentIds' => [$kept->public_id, $retired->public_id]], $admin)->assertStatus(422)
            ->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['documentIds.1']]]);

        $this->callOperation('GET', $path, headers: $admin)->assertJsonPath('documents.*.id', [$kept->public_id]);
    }

    public function test_a_reader_of_a_program_or_a_certification_is_given_the_documents_they_may_read_and_its_manager_every_one(): void
    {
        $program = $this->program();
        $certification = $this->certificationIn(null);
        $forHolders = $this->procedure(self::holdersOf($certification));
        $forEveryone = $this->procedure();
        $this->carriedByProgram($program, [$forHolders, $forEveryone]);
        $this->carriedBy($certification, [$forEveryone, $forHolders]);
        [, $member] = $this->memberSignedIn(fn (): mixed => $this->fixture->inGoodStanding());
        [$holder, $asHolder] = $this->memberSignedIn(fn (): mixed => $this->fixture->inGoodStanding());
        $this->grantNow($holder, $certification);
        [, $viewer] = $this->signedIn([Permission::CertificationsCertificationView]);
        [, $programs] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView]);
        [, $certifications] = $this->signedIn([Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate, Permission::CertificationsCertificationView]);
        $programPath = '/api/v1/programs/'.$program->public_id;
        $certificationPath = '/api/v1/certifications/'.$certification->public_id;

        // A document for another audience shows nothing of itself to the reader (CNT-2, POR-18).
        $this->callOperation('GET', $programPath, headers: $member)->assertStatus(200)->assertJsonPath('documents.*.id', [$forEveryone->public_id]);
        $this->callOperation('GET', $programPath, headers: $asHolder)->assertStatus(200)->assertJsonPath('documents.*.id', [$forHolders->public_id, $forEveryone->public_id]);
        $this->callOperation('GET', $certificationPath, headers: $viewer)->assertStatus(200)->assertJsonPath('documents.*.id', [$forEveryone->public_id]);
        $listed = $this->callOperation('GET', '/api/v1/certifications?limit=100', headers: $viewer)->assertStatus(200);
        $this->assertSame([$forEveryone->public_id], array_column((array) collect((array) $listed->json('items'))->firstWhere('id', $certification->public_id)['documents'], 'id'));
        // Whoever manages the record sets its list, and is given it whole.
        $this->callOperation('GET', $programPath, headers: $programs)->assertStatus(200)->assertJsonPath('documents.*.id', [$forHolders->public_id, $forEveryone->public_id]);
        $this->callOperation('GET', $certificationPath, headers: $certifications)->assertStatus(200)->assertJsonPath('documents.*.id', [$forEveryone->public_id, $forHolders->public_id]);
    }

    public function test_a_manager_naming_a_document_they_may_not_read_is_refused_as_an_id_that_names_nothing(): void
    {
        $program = $this->program();
        $certification = $this->certificationIn(null);
        $kept = $this->procedure();
        $this->carriedByProgram($program, [$kept]);
        $this->carriedBy($certification, [$kept]);
        $hidden = $this->procedure(new PeopleSetChoice(PeopleSetKey::RoleHolders, $this->role()->public_id));
        [, $programs] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView]);
        [, $certifications] = $this->signedIn([Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate, Permission::CertificationsCertificationView]);
        $programPath = '/api/v1/programs/'.$program->public_id;
        $certificationPath = '/api/v1/certifications/'.$certification->public_id;

        foreach ([[$programPath, $programs], [$certificationPath, $certifications]] as [$path, $manager]) {
            $unknown = $this->callOperationFromRead('PATCH', $path, ['documentIds' => [$kept->public_id, $this->unknownId()->value]], $manager)->assertStatus(422);
            $refused = $this->callOperationFromRead('PATCH', $path, ['documentIds' => [$kept->public_id, $hidden->public_id]], $manager)->assertStatus(422);

            // An unreadable document before a made-up id is refused at its own place, so the place tells nothing of whether it exists.
            $hiddenFirst = $this->callOperationFromRead('PATCH', $path, ['documentIds' => [$hidden->public_id, $this->unknownId()->value]], $manager)->assertStatus(422);
            $madeUpFirst = $this->callOperationFromRead('PATCH', $path, ['documentIds' => [$this->unknownId()->value, $this->unknownId()->value]], $manager)->assertStatus(422);

            $this->assertSame($unknown->json('error'), $refused->json('error'), $path);
            $this->assertSame($madeUpFirst->json('error'), $hiddenFirst->json('error'), $path);
            $refused->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['documentIds.1']]]);
            $hiddenFirst->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['documentIds.0']]]);
            $this->assertSame(['documentIds.0'], array_keys((array) $hiddenFirst->json('error.fields')), $path);
            $this->callOperation('GET', $path, headers: $manager)->assertJsonPath('documents.*.id', [$kept->public_id]);
        }
    }

    public function test_the_lists_of_programs_and_certifications_keep_to_what_carries_a_document_and_the_documents_list_to_one_record_in_its_order(): void
    {
        $program = $this->program();
        $certification = $this->certificationIn(null);
        [$one, $two, $three] = [$this->procedure(), $this->procedure(), $this->procedure()];
        $this->carriedByProgram($program, [$three, $one]);
        $this->carriedBy($certification, [$two, $one]);
        [, $member] = $this->signedIn();
        [, $reader] = $this->signedIn([Permission::CertificationsCertificationView, Permission::EventsProgramView]);

        $this->callOperation('GET', '/api/v1/programs?documentId='.$one->public_id, headers: $reader)->assertStatus(200)->assertJsonPath('items.*.id', [$program->public_id]);
        $this->callOperation('GET', '/api/v1/programs?documentId='.$two->public_id, headers: $reader)->assertStatus(200)->assertJsonPath('items', []);
        $this->callOperation('GET', '/api/v1/certifications?documentId='.$one->public_id, headers: $reader)->assertStatus(200)->assertJsonPath('items.*.id', [$certification->public_id]);
        $this->callOperation('GET', '/api/v1/certifications?documentId='.$three->public_id, headers: $reader)->assertStatus(200)->assertJsonPath('items', []);
        $this->callOperation('GET', '/api/v1/certifications?documentId='.$this->unknownId()->value, headers: $reader)->assertStatus(200)->assertJsonPath('items', []);
        $this->callOperation('GET', '/api/v1/programs?documentId='.$this->unknownId()->value, headers: $member)->assertStatus(200)->assertJsonPath('items', []);
        $this->assertArrayNotHasKey('programs', (array) $this->callOperation('GET', self::pathOf($one), headers: $member)->assertStatus(200)->json());
        $this->callOperation('GET', '/api/v1/documents?programId='.$program->public_id, headers: $member)->assertStatus(200)->assertJsonPath('items.*.id', [$three->public_id, $one->public_id]);
        $this->callOperation('GET', '/api/v1/documents?certificationId='.$certification->public_id, headers: $member)->assertStatus(200)->assertJsonPath('items.*.id', [$two->public_id, $one->public_id]);
        $this->callOperation('GET', '/api/v1/documents?certificationId='.$certification->public_id.'&limit=1', headers: $member)->assertStatus(200)->assertJsonPath('items.*.id', [$two->public_id]);
        $this->callOperation('GET', '/api/v1/documents?programId='.$this->unknownId()->value, headers: $member)->assertStatus(200)->assertJsonPath('items', []);
        // A document the caller may not read lists nothing, as a program's documents are cut to the caller.
        $holders = $this->procedure(self::holdersOf($certification));
        $this->carriedByProgram($program, [$holders]);
        $this->carriedBy($certification, [$holders]);
        [, $everyDocument] = $this->signedIn([Permission::CertificationsCertificationView, Permission::EventsProgramView, Permission::MessagesDocumentView]);
        $this->callOperation('GET', '/api/v1/programs?documentId='.$holders->public_id, headers: $reader)->assertStatus(200)->assertJsonPath('items', []);
        $this->callOperation('GET', '/api/v1/certifications?documentId='.$holders->public_id, headers: $reader)->assertStatus(200)->assertJsonPath('items', []);
        $this->callOperation('GET', '/api/v1/programs?documentId='.$holders->public_id, headers: $everyDocument)->assertStatus(200)->assertJsonPath('items.*.id', [$program->public_id]);
        $this->callOperation('GET', '/api/v1/certifications?documentId='.$holders->public_id, headers: $everyDocument)->assertStatus(200)->assertJsonPath('items.*.id', [$certification->public_id]);
    }

    public function test_a_document_a_program_or_a_certification_carries_is_not_retired(): void
    {
        [, $admin] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $program = $this->program();
        $certification = $this->certificationIn(null);
        $handout = $this->procedure();
        $procedure = $this->procedure();
        $this->carriedByProgram($program, [$handout]);
        $this->carriedBy($certification, [$procedure]);

        $this->callOperationFromRead('DELETE', self::pathOf($handout), headers: $this->withTagOf(self::pathOf($handout), $admin))->assertStatus(409)
            ->assertJsonPath('error.code', 'documentInUse')->assertJsonPath('error.message', "You can't delete it while {$program->name} carries it. Take it off there first.");
        $this->callOperationFromRead('DELETE', self::pathOf($procedure), headers: $this->withTagOf(self::pathOf($procedure), $admin))->assertStatus(409)
            ->assertJsonPath('error.message', "You can't delete it while {$certification->name} carries it. Take it off there first.");

        $this->carriedBy($certification, []);
        $this->callOperationFromRead('DELETE', self::pathOf($procedure), headers: $this->withTagOf(self::pathOf($procedure), $admin))->assertStatus(200);
    }

    public function test_a_document_made_from_a_certification_is_added_last_once_for_a_repeat_and_twenty_at_most(): void
    {
        $certification = $this->certificationIn(null);
        $carried = [];
        for ($made = 1; $made < AttachedDocuments::MOST; $made++) {
            $carried[] = $this->procedure();
        }
        $this->carriedBy($certification, $carried);
        [, $admin] = $this->signedIn([Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate, Permission::CertificationsCertificationView]);
        $path = '/api/v1/certifications/'.$certification->public_id.'/documents';
        $headers = [...$admin, 'Idempotency-Key' => 'document-'.self::idempotencyKey()];

        $first = $this->callOperationFromRead('POST', $path, ['title' => 'Procedure', 'body' => "Check the guard.\n", 'audience' => null], $headers)->assertStatus(201);
        $again = $this->callOperationFromRead('POST', $path, ['title' => 'Procedure', 'body' => "Check the guard.\n", 'audience' => null], $headers)->assertStatus(201);
        $over = $this->callOperationFromRead('POST', $path, ['title' => 'One too many', 'body' => ''], [...$admin, 'Idempotency-Key' => 'document-'.self::idempotencyKey()]);

        $this->assertSame($first->json('id'), $again->json('id'));
        $first->assertJsonPath('audience', null);
        $this->assertSame(AttachedDocuments::MOST, $this->stored(CertificationDocument::class)->where('certification_id', $certification->id)->count());
        $this->assertSame(AttachedDocuments::MOST, (int) $this->stored(CertificationDocument::class)->where('certification_id', $certification->id)->where('document_id', $this->stored(Document::class)->where('public_id', $first->json('id'))->value('id'))->value('position'));
        $over->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonPath('error.message', 'A certification carries twenty documents at most.')->assertJsonStructure(['error' => ['fields' => ['certificationId']]]);
        $this->assertFalse(DB::table('document_versions')->where('title', 'One too many')->exists(), 'Nothing is made where it is refused.');
    }

    public function test_a_document_made_from_a_certification_with_a_description_answers_it_on_its_summary(): void
    {
        $certification = $this->certificationIn(null);
        [, $admin] = $this->signedIn([Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate, Permission::CertificationsCertificationView]);

        $made = $this->callOperationFromRead('POST', '/api/v1/certifications/'.$certification->public_id.'/documents', ['title' => 'Track saw procedure', 'description' => 'How to set up and stop the saw.', 'body' => ''], [...$admin, 'Idempotency-Key' => 'document-'.self::idempotencyKey()])
            ->assertStatus(201)->assertJsonPath('description', 'How to set up and stop the saw.');

        $this->callOperation('GET', '/api/v1/certifications/'.$certification->public_id, headers: $admin)->assertStatus(200)
            ->assertJsonPath('documents.0.id', $made->json('id'))->assertJsonPath('documents.0.description', 'How to set up and stop the saw.');
    }

    public function test_a_key_makes_a_document_from_a_certification_and_its_version_names_the_key(): void
    {
        $certification = $this->certificationIn(null);
        $key = KeysAlone::make($this->app, $this->people, [Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate, Permission::CertificationsCertificationView]);

        $made = $this->callOperationFromRead('POST', '/api/v1/certifications/'.$certification->public_id.'/documents', ['title' => 'By a key', 'body' => ''], KeysAlone::headers($key))->assertStatus(201);

        $document = $this->stored(Document::class)->where('public_id', $made->json('id'))->sole();
        $version = $this->current($document);
        $this->assertNull($version->made_by_person_id);
        $this->assertSame($key->key->id, $version->made_by_integration_key_id);
    }
}
