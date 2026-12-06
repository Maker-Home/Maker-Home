<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Contracts\People\PersonMerger;
use App\Enums\Catalogue\Permission;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Http\Requests\Documents\DocumentFields;
use App\Models\Documents\DocumentVersion;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Audit\MigrationWindow;
use App\Services\Documents\DocumentInMenuColumn;
use App\Support\PeopleSets\PeopleSetChoice;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Group;

/**
 * The documents on a database whose migration that keeps the audience on the document is pending
 * (docs/design.md CNT-7; docs/codingStandards.md, Code survives a pending migration): the columns are put back
 * as they were, on the versions, inside the migration window, and the documents part is asked again, as a
 * server just started would ask. A member of the audience reads the document and one outside it does not; a
 * published version, and a new document's first, carries the audience, so no document becomes readable by
 * everyone; every document not retired answers that it is listed, and the list's filter keeps it so; changing the audience or the listing is refused, naming
 * the field. A file put and a merge of people, in a process that has not asked yet, carry the audience and move
 * a maker. Then the migration runs, and the document is for the same people.
 *
 * Its test takes seconds, so it is in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class DocumentPropertiesPendingTest extends DocumentsTestCase
{
    #[Group('slow')]
    public function test_while_the_migration_is_pending_the_audience_is_read_and_carried_from_the_versions_and_a_change_of_it_is_refused(): void
    {
        [, $member] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        [, $lapsed] = $this->memberSignedIn(fn (): Membership => $this->fixture->lapsed());
        [, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        [, $viewer] = $this->signedIn([Permission::MessagesDocumentView]);
        $document = $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        $open = $this->documents->document();
        $retired = $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        $this->callOperation('DELETE', '/api/v1/documents/'.$retired->public_id, headers: $this->withTagOf('/api/v1/documents/'.$retired->public_id, $as))->assertStatus(200);
        $path = '/api/v1/documents/'.$document->public_id;
        $maker = $this->people->person();
        $kept = $this->people->person();
        $byMaker = $this->documents->document(new PeopleSetChoice(PeopleSetKey::GoodStanding), 'Made by hand.', $maker);

        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE document_versions ADD COLUMN audience_set text, ADD COLUMN audience_record text');
                DB::statement('UPDATE document_versions SET audience_set = documents.audience_set, audience_record = documents.audience_record FROM documents WHERE documents.id = document_versions.document_id');
                DB::statement('ALTER TABLE documents DROP COLUMN audience_set, DROP COLUMN audience_record, DROP COLUMN in_menu');
            });
            $this->guardedAgain();

            $this->callOperation('GET', $path, headers: $member)->assertStatus(200)->assertJsonPath('audience.set', 'goodStanding')->assertJsonPath('inMenu', true);
            $this->callOperation('GET', $path, headers: $lapsed)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
            $ours = [$document->public_id, $open->public_id, $retired->public_id];
            $this->assertSame([$document->public_id, $open->public_id], $this->ofOurs('/api/v1/documents?inMenu=true', $viewer, $ours), 'Every document not retired is in the menu.');
            $this->assertSame([$retired->public_id], $this->ofOurs('/api/v1/documents?inMenu=false&retired=true', $viewer, $ours));
            $this->assertSame([$open->public_id], $this->ofOurs('/api/v1/documents?inMenu=true', [], $ours));
            $this->publish($path, ['title' => 'Pending', 'body' => "Written while pending.\n"], $as)->assertStatus(201)->assertJsonPath('version', 2)->assertJsonPath('audience.set', 'goodStanding');
            $this->assertSame('goodStanding', DB::table('document_versions')->where('document_id', $document->id)->where('number', 2)->value('audience_set'), 'The new version carries the audience.');
            $this->callOperation('GET', $path)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
            $this->callOperation('GET', $path, headers: $lapsed)->assertStatus(403);

            $refused = $this->callOperation('PATCH', $path, ['audience' => null], $this->withTagOf($path, $as))->assertStatus(400);
            $this->assertSame(DocumentFields::PENDING, $refused->json('error.fields.audience'));
            $this->callOperation('PATCH', $path, ['inMenu' => false], $this->withTagOf($path, $as))->assertStatus(400)->assertJsonPath('error.fields.inMenu', DocumentFields::PENDING);
            $create = ['title' => 'Made while pending', 'body' => '', 'audience' => ['set' => 'goodStanding']];
            $this->callOperation('POST', '/api/v1/documents', [...$create, 'inMenu' => false], [...$as, 'Idempotency-Key' => 'document-'.$this->unknownId()->value])
                ->assertStatus(400)->assertJsonPath('error.fields.inMenu', DocumentFields::PENDING);
            $made = $this->callOperation('POST', '/api/v1/documents', $create, [...$as, 'Idempotency-Key' => 'document-'.$this->unknownId()->value])->assertStatus(201)->assertJsonPath('inMenu', true);
            $this->assertSame('goodStanding', DB::table('document_versions')->join('documents', 'documents.id', '=', 'document_versions.document_id')
                ->where('documents.public_id', $made->json('id'))->value('document_versions.audience_set'), 'A new document\'s first version carries its audience.');

            $this->freshProcess();
            $this->putFile($path.'/fileNames/plan.png', $this->picture(), $as)->assertStatus(200);
            $this->assertSame('goodStanding', DB::table('document_versions')->where('document_id', $document->id)->where('number', 3)->value('audience_set'), 'A file put while pending carries the audience onto its version.');
            $this->freshProcess();
            $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $maker), 'A merge while pending moves a document\'s maker through the audit path.');
            $this->assertSame($kept->id, DB::table('document_versions')->where('document_id', $byMaker->id)->value('made_by_person_id'));

            $migration = require base_path('database/migrations/2026_11_19_484101_keep_a_documents_audience_on_the_document.php');
            $this->app->make(MigrationWindow::class)->during(static function () use ($migration): void {
                $migration->up();
            });
            $this->guardedAgain();

            $this->assertSame(['goodStanding', true], array_values((array) DB::table('documents')->where('id', $document->id)->first(['audience_set', 'in_menu'])));
            $this->callOperation('GET', $path, headers: $member)->assertStatus(200)->assertJsonPath('version', 3);
            $this->callOperation('GET', $path, headers: $lapsed)->assertStatus(403);
            $this->callOperation('GET', '/api/v1/documents/'.$made->json('id'), headers: $lapsed)->assertStatus(403);
        } finally {
            DB::rollBack();
            $this->guardedAgain();
        }
    }

    /**
     * The documents of some that a list answers a caller, following its cursor, in the order of the ids given.
     *
     * @param  string  $path  The list's path, with its filter.
     * @param  array<string, string>  $headers  The caller's headers.
     * @param  list<string>  $ours  The documents' ids.
     * @return list<string>
     */
    private function ofOurs(string $path, array $headers, array $ours): array
    {
        $found = [];
        $cursor = null;
        do {
            $response = $this->callOperation('GET', $path.'&limit=200'.($cursor === null ? '' : '&cursor='.$cursor), headers: $headers)->assertStatus(200);
            foreach ((array) $response->json('items') as $item) {
                $found[] = (string) ((array) $item)['id'];
            }
            $next = $response->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
        } while ($cursor !== null);

        return array_values(array_intersect($ours, $found));
    }

    /**
     * Start as a process that has not asked the database yet: the guard is new and unasked, and no version
     * has been told the versions keep the audience.
     */
    private function freshProcess(): void
    {
        $this->app->instance(DocumentInMenuColumn::class, new DocumentInMenuColumn($this->app->make(ConnectionResolverInterface::class)));
        (new \ReflectionProperty(DocumentVersion::class, 'keepsAudience'))->setValue(null, false);
    }

    /**
     * Ask the database again whether the document keeps its audience, as a server just started would.
     */
    private function guardedAgain(): void
    {
        $this->app->instance(DocumentInMenuColumn::class, new DocumentInMenuColumn($this->app->make(ConnectionResolverInterface::class)));
        $this->app->make(DocumentInMenuColumn::class)->isThere();
        // A route keeps the controller it made, the reads made for tags above among them, so each is made again
        // and asks the column afresh, as a new process would.
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $route->flushController();
        }
    }
}
