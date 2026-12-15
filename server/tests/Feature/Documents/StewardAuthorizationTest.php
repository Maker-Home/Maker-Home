<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Contracts\Documents\DocumentLocks;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Models\Documents\Document;
use App\Models\Permissions\RoleGrant;
use App\Services\Audit\MigrationWindow;
use App\Services\Documents\DocumentRowLocks;
use App\Services\Permissions\RoleGrantService;
use App\Support\ActedBy;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Documents\CrossingDocumentLocks;

/**
 * Where a steward's reach over the documents of their area's certifications ends (docs/design.md CNT-7, PRM-5,
 * PRM-11): a document a program carries as well is the admins' alone, so a steward never changes what a program's
 * registrants are handed, and reads it only as their own audience may; a certification moved to another area takes
 * its documents to that area's steward; a steward whose role has ended writes nothing; and a document put in the
 * menu after the write's path was read is refused under the write's lock.
 */
final class StewardAuthorizationTest extends AttachedDocumentsTestCase
{
    /** The writes a steward makes of a document they write, each by its status when taken. */
    private const array WRITES = ['publish' => 201, 'addFile' => 200, 'removeFile' => 204, 'changeAudience' => 200];

    /** The permission a write of a document the caller does not write is refused for, by the write. */
    private const array NOT_THEIRS = ['publish' => 'messages.documentVersion.create', 'addFile' => 'messages.document.edit', 'removeFile' => 'messages.document.edit', 'changeAudience' => 'messages.document.edit'];

    public function test_a_document_a_program_carries_as_well_is_written_by_no_steward_and_read_as_their_audience_may(): void
    {
        $area = $this->newArea();
        $certification = $this->certificationIn($area);
        [, $steward] = $this->stewardOf(HoldingLimitType::Area, $area->public_id);
        $forEveryone = $this->procedure();
        $forHolders = $this->procedure(self::holdersOf($certification));
        $this->carriedBy($certification, [$forEveryone, $forHolders]);
        $this->callOperation('GET', self::pathOf($forEveryone), headers: $steward)->assertStatus(200)->assertJsonPath('yours.mayChange', true);

        $this->carriedByProgram($this->program(), [$forEveryone, $forHolders]);

        foreach (array_keys(self::WRITES) as $write) {
            $this->assertSame([403, 'permissionMissing', self::NOT_THEIRS[$write]], self::outcome($this->write($write, $forEveryone, $steward)), $write);
        }
        $this->assertFalse(DB::table('document_versions')->where('document_id', $forEveryone->id)->where('title', 'Written')->exists(), 'No version is published.');
        $this->callOperation('GET', self::pathOf($forEveryone), headers: $steward)->assertStatus(200)->assertJsonPath('yours.mayChange', false);
        $this->callOperation('GET', self::pathOf($forHolders), headers: $steward)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
    }

    public function test_a_certification_moved_to_another_area_takes_its_documents_to_that_area_s_steward(): void
    {
        $from = $this->newArea();
        $to = $this->newArea();
        $certification = $this->certificationIn($from);
        [, $old] = $this->stewardOf(HoldingLimitType::Area, $from->public_id);
        [, $new] = $this->stewardOf(HoldingLimitType::Area, $to->public_id);
        [, $admin] = $this->signedIn([Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate, Permission::CertificationsCertificationView]);
        $document = $this->procedure();
        $this->carriedBy($certification, [$document]);
        $path = self::pathOf($document);

        $this->assertSame([201, null, null], self::outcome($this->write('publish', $document, $old)), 'Before the move, the old area\'s steward.');
        $this->assertSame([403, 'permissionMissing', self::NOT_THEIRS['publish']], self::outcome($this->write('publish', $document, $new)), 'Before the move, the new area\'s steward.');
        $this->callOperationFromRead('PATCH', '/api/v1/certifications/'.$certification->public_id, ['areaId' => $to->public_id], $admin)->assertStatus(200);

        $this->assertSame([403, 'permissionMissing', self::NOT_THEIRS['publish']], self::outcome($this->write('publish', $document, $old)), 'After the move, the old area\'s steward.');
        $this->assertSame([201, null, null], self::outcome($this->write('publish', $document, $new)), 'After the move, the new area\'s steward.');
        $this->callOperation('GET', $path, headers: $old)->assertJsonPath('yours.mayChange', false);
    }

    public function test_a_steward_whose_role_has_ended_writes_nothing(): void
    {
        $area = $this->newArea();
        $certification = $this->certificationIn($area);
        [$person, $steward] = $this->stewardOf(HoldingLimitType::Area, $area->public_id);
        $document = $this->procedure();
        $this->carriedBy($certification, [$document]);
        $this->callOperation('GET', self::pathOf($document), headers: $steward)->assertStatus(200)->assertJsonPath('yours.mayChange', true);

        $grant = $this->stored(RoleGrant::class)->where('person_id', $person->id)->sole();
        $this->assertTrue(DB::transaction(fn (): mixed => $this->app->make(RoleGrantService::class)->end($grant, ActedBy::system())));

        foreach (array_keys(self::WRITES) as $write) {
            $this->assertSame([403, 'permissionMissing', self::NOT_THEIRS[$write]], self::outcome($this->write($write, $document, $steward)), $write);
        }
        $this->assertFalse(DB::table('document_versions')->where('document_id', $document->id)->where('title', 'Written')->exists(), 'No version is published.');
    }

    public function test_a_document_put_in_the_menu_after_the_path_was_read_is_refused_to_the_steward_under_the_lock(): void
    {
        $area = $this->newArea();
        $certification = $this->certificationIn($area);
        [, $steward] = $this->stewardOf(HoldingLimitType::Area, $area->public_id);
        $document = $this->procedure();
        $this->carriedBy($certification, [$document]);
        $headers = $this->withTagOf(self::pathOf($document), $steward);
        $window = $this->app->make(MigrationWindow::class);
        $this->swap(DocumentLocks::class, new CrossingDocumentLocks($this->app->make(DocumentRowLocks::class), static function () use ($window, $document): void {
            $window->during(static fn (): int => DB::table('documents')->where('id', $document->id)->update(['in_menu' => true]));
        }));

        $refused = $this->publish(self::pathOf($document), ['title' => 'Written', 'body' => "A new text.\n"], $headers);

        $this->assertSame([403, 'permissionMissing', self::NOT_THEIRS['publish']], self::outcome($refused));
        $this->assertSame(1, $this->current($this->stored(Document::class)->whereKey($document->id)->sole())->number, 'No version is published.');
    }

    /**
     * Make one write of a document, with what the write asks besides the caller's headers: the document's tag, and
     * for a file's removal a file it holds, put there past the operations.
     *
     * @param  string  $write  The write.
     * @param  Document  $document  The document.
     * @param  array<string, string>  $headers  The caller's headers.
     * @return TestResponse<Response>
     */
    private function write(string $write, Document $document, array $headers): TestResponse
    {
        $path = self::pathOf($document);

        return match ($write) {
            'publish' => $this->publish($path, ['title' => 'Written', 'body' => 'A new text '.$this->ids->next()->value."\n"], $headers),
            'addFile' => $this->putFile($path.'/fileNames/added.png', $this->picture(), $headers),
            'removeFile' => $this->callOperation('DELETE', $path.'/files/'.$this->documents->file($document)[0]->public_id, headers: $headers),
            'changeAudience' => $this->callOperation('PATCH', $path, ['audience' => ['set' => 'goodStanding']], $this->withTagOf($path, $headers)),
            default => throw new \LogicException("No write {$write}."),
        };
    }

    /**
     * What a call answered: its status, and for a refusal its code and the permission it names.
     *
     * @param  TestResponse<Response>  $response  The answer.
     * @return array{0: int, 1: ?string, 2: ?string}
     */
    private static function outcome(TestResponse $response): array
    {
        $status = $response->getStatusCode();
        if ($status < 400) {
            return [$status, null, null];
        }

        return [$status, $response->json('error.code'), $response->json('error.permission')];
    }
}
