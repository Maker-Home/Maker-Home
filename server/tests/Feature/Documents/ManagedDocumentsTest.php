<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Memberships\Membership;
use App\Models\Permissions\Role;
use App\Services\Permissions\RoleService;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;

/**
 * The admins who look after documents read any document and its files (docs/design.md CNT-1, CNT-3): a document as it
 * stands with its files, and a file's bytes, whoever the document is for and whether or not the admin is in
 * its audience, while the member's reads still refuse them as outside it; and the list of every document
 * says which documents are shown to nobody since the role their audience names was retired (CNT-2).
 */
final class ManagedDocumentsTest extends DocumentsTestCase
{
    public function test_an_admin_with_no_membership_reads_a_members_document_and_its_file_that_the_members_reads_refuse_them(): void
    {
        [, $admin] = $this->signedIn([Permission::MessagesDocumentViewAll]);
        $document = $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding), 'For members.');
        $bytes = $this->picture();
        [$file] = $this->documents->file($document, 'plan.png', $bytes);

        $this->callOperation('GET', '/api/v1/documents/'.$document->public_id, headers: $admin)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
        $this->callOperation('GET', '/api/v1/documents/'.$document->public_id.'/files/'.$file->public_id, headers: $admin)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');

        $read = $this->callOperation('GET', '/api/v1/managedDocuments/'.$document->public_id, headers: $admin)->assertStatus(200)
            ->assertJsonPath('body', 'For members.')->assertJsonPath('audience.set', 'goodStanding')
            ->assertJsonPath('files.0.id', $file->public_id)->assertJsonPath('files.0.name', 'plan.png');
        $this->assertSame('no-store', $read->headers->get('Cache-Control'));
        $served = $this->callOperation('GET', '/api/v1/managedDocuments/'.$document->public_id.'/files/'.$file->public_id, headers: $admin)->assertStatus(200);
        $this->assertSame($bytes, $served->streamedContent());
        $this->assertStringStartsWith('attachment;', (string) $served->headers->get('Content-Disposition'));
        $this->assertSame('no-store', $served->headers->get('Cache-Control'));
    }

    public function test_an_admin_reads_a_document_for_everyone_and_a_retired_document_with_no_files_and_an_unknown_file_is_not_found(): void
    {
        [, $admin] = $this->signedIn([Permission::MessagesDocumentViewAll, Permission::MessagesDocumentManage]);
        $open = $this->documents->document(null, 'For everyone.');
        [$openFile] = $this->documents->file($open);
        $other = $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        [$otherFile] = $this->documents->file($other);
        $retired = $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        [$retiredFile] = $this->documents->file($retired);
        $this->callOperation('DELETE', '/api/v1/documents/'.$retired->public_id, headers: $admin)->assertStatus(200);

        $this->callOperation('GET', '/api/v1/managedDocuments/'.$open->public_id, headers: $admin)->assertStatus(200)->assertJsonPath('audience', null)->assertJsonPath('files.0.id', $openFile->public_id);
        $this->callOperation('GET', '/api/v1/managedDocuments/'.$open->public_id.'/files/'.$openFile->public_id, headers: $admin)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/managedDocuments/'.$retired->public_id, headers: $admin)->assertStatus(200)->assertJsonPath('files', []);
        $this->assertNotNull($this->callOperation('GET', '/api/v1/managedDocuments/'.$retired->public_id, headers: $admin)->json('retiredAt'));
        $this->callOperation('GET', '/api/v1/managedDocuments/'.$retired->public_id.'/files/'.$retiredFile->public_id, headers: $admin)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', '/api/v1/managedDocuments/'.$open->public_id.'/files/'.$otherFile->public_id, headers: $admin)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', '/api/v1/managedDocuments/'.$other->public_id.'/files/'.$openFile->public_id, headers: $admin)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', '/api/v1/managedDocuments/'.$this->unknownId()->value, headers: $admin)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_a_member_without_the_permission_to_see_every_document_is_refused_the_admins_reads(): void
    {
        [, $good] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        $document = $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        [$file] = $this->documents->file($document);

        $this->callOperation('GET', '/api/v1/managedDocuments/'.$document->public_id, headers: $good)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/managedDocuments/'.$document->public_id.'/files/'.$file->public_id, headers: $good)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/managedDocuments/'.$document->public_id)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
    }

    public function test_the_list_of_every_document_says_which_audience_names_a_role_since_retired_and_such_a_role_is_not_chosen_again(): void
    {
        [, $admin] = $this->signedIn([Permission::MessagesDocumentViewAll, Permission::MessagesDocumentManage]);
        $role = $this->emptyRole();
        $kept = $this->emptyRole();
        $forRetired = $this->documents->document(new PeopleSetChoice(PeopleSetKey::RoleHolders, $role->public_id));
        $forKept = $this->documents->document(new PeopleSetChoice(PeopleSetKey::RoleHolders, $kept->public_id));
        $open = $this->documents->document();
        $this->assertTrue($this->app->make(RoleService::class)->retire($role, null));

        $listed = [];
        $cursor = null;
        do {
            $answer = $this->callOperation('GET', '/api/v1/managedDocuments?limit=200'.($cursor === null ? '' : '&cursor='.$cursor), headers: $admin)->assertStatus(200);
            foreach ((array) $answer->json('items') as $item) {
                $item = (array) $item;
                $listed[(string) $item['id']] = $item['audienceInUse'];
            }
            $next = $answer->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
        } while ($cursor !== null);

        $this->assertSame([false, true, true], [$listed[$forRetired->public_id] ?? null, $listed[$forKept->public_id] ?? null, $listed[$open->public_id] ?? null]);
        $this->callOperation('PATCH', '/api/v1/documents/'.$forKept->public_id, ['audience' => ['set' => 'roleHolders', 'recordId' => $role->public_id]], $admin)
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['audience']]]);
    }

    /**
     * A role of the test's own that gives nothing, held by nobody.
     */
    private function emptyRole(): Role
    {
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = Level::None;
        }

        return $this->app->make(RoleService::class)->create(new RoleDefinition('Readers '.$this->ids->next()->value, new AreaLevels($levels), []));
    }
}
