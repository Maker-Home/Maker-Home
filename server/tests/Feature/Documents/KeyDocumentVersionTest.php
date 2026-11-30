<?php

declare(strict_types=1);

namespace Tests\Feature\Documents;

use App\Enums\Catalogue\Permission;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Services\Audit\MigrationWindow;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\IntegrationKeys\MadeKey;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key writes a document (docs/design.md CNT-4, API-22, AUD-1): a key given the permission to
 * manage documents makes one, publishes a version, puts a file and removes it, and each version names the key and
 * no person, with the key as its audit entry's actor. A repeat of the same press writes once. The key is given
 * only to a reader who may see integration keys. A person's version, and a personal token's, name the person.
 * Until the migration that keeps the key has run, a key is refused and a person's version is taken.
 */
final class KeyDocumentVersionTest extends SignedDocumentsTestCase
{
    /** The migration that keeps the key that made a version. */
    private const string KEY_MIGRATION = '2026_11_19_653101_record_the_integration_key_that_made_a_document_version.php';

    public function test_a_keys_versions_name_the_key_and_no_person_and_a_repeat_writes_once(): void
    {
        $made = KeysAlone::make($this->app, $this->people, [Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $headers = KeysAlone::headers($made);
        $person = $this->people->person();

        $created = $this->callOperation('POST', '/api/v1/documents', ['title' => 'Made by a key', 'body' => '', 'audience' => null], $headers)->assertStatus(201);
        $path = '/api/v1/documents/'.$created->json('id');
        $headers = $this->withTagOf($path, $headers);
        $first = $this->callOperation('POST', $path.'/versions', ['title' => 'Made by a key', 'body' => "Again.\n"], $headers)->assertStatus(201);
        $second = $this->callOperation('POST', $path.'/versions', ['title' => 'Made by a key', 'body' => "Again.\n"], $headers)->assertStatus(201);
        $this->assertSame($first->json(), $second->json(), 'The repeat answers the first.');
        $put = $this->putFile($path.'/fileNames/hall.png', $this->picture(), ['MH-Integration-Key' => $made->text->text()])->assertStatus(200);
        $this->callOperation('DELETE', $path.'/files/'.$put->json('id'), headers: ['MH-Integration-Key' => $made->text->text()])->assertStatus(204);

        $documentKey = $this->stored(Document::class)->where('public_id', $created->json('id'))->value('id');
        $versions = $this->stored(DocumentVersion::class)->where('document_id', $documentKey)->orderBy('number')->get();
        $this->assertSame([1, 2, 3, 4], $versions->pluck('number')->all(), 'Made, published once, a file put and removed.');
        foreach ($versions as $version) {
            $this->assertSame([null, $made->key->id], [$version->made_by_person_id, $version->made_by_integration_key_id]);
            $this->assertActorIsTheKey($version->public_id, $made);
        }
        $first = $versions->first();
        $this->assertInstanceOf(DocumentVersion::class, $first);
        KeyColumnChecks::assertHeld($this, $this->app, 'document_versions', $first->id, 'made', $person->id);
    }

    public function test_the_key_that_made_a_version_is_given_only_to_a_reader_who_may_see_integration_keys(): void
    {
        $made = KeysAlone::make($this->app, $this->people, [Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $document = $this->documents->document();
        $path = self::pathOf($document);
        $this->publish($path, ['title' => 'By a key', 'body' => "Key.\n"], ['MH-Integration-Key' => $made->text->text()])->assertStatus(201);
        [, $seeing] = $this->signedIn([Permission::MessagesDocumentView, Permission::SystemIntegrationKeyView]);
        [, $unseeing] = $this->signedIn([Permission::MessagesDocumentView]);

        $this->callOperation('GET', $path.'/versions/2', headers: $seeing)->assertStatus(200)
            ->assertJsonPath('madeByPersonId', null)->assertJsonPath('madeByIntegrationKey.id', $made->key->public_id);
        $this->callOperation('GET', $path.'/versions/2', headers: $unseeing)->assertStatus(200)
            ->assertJsonPath('madeByPersonId', null)->assertJsonPath('madeByIntegrationKey.id', $made->key->public_id);
        $listed = (array) $this->callOperation('GET', $path.'/versions', headers: $seeing)->assertStatus(200)->json('items');
        $this->assertSame([null, $made->key->public_id], array_map(static fn (array $row): ?string => $row['madeByIntegrationKey']['id'] ?? null, $listed));
    }

    public function test_a_persons_version_and_a_personal_tokens_name_the_person_and_a_key_without_the_permission_is_refused(): void
    {
        $document = $this->documents->document();
        $path = self::pathOf($document);
        [$admin, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        [$owner, $token] = $this->signedInWithPersonalToken([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate], $this->withFactor());
        $unable = KeysAlone::make($this->app, $this->people, [Permission::MessagesDocumentView]);

        $this->publish($path, ['title' => 'Refused', 'body' => "No.\n"], ['MH-Integration-Key' => $unable->text->text()])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->publish($path, ['title' => 'By a person', 'body' => "One.\n"], $as)->assertStatus(201);
        $this->publish($path, ['title' => 'By a token', 'body' => "Two.\n"], $token)->assertStatus(201);

        $makers = $this->stored(DocumentVersion::class)->where('document_id', $document->id)->where('number', '>', 1)->orderBy('number')->get()
            ->map(static fn (DocumentVersion $version): array => [$version->made_by_person_id, $version->made_by_integration_key_id])->all();
        $this->assertSame([[$admin->id, null], [$owner->id, null]], $makers);
    }

    public function test_while_the_column_is_pending_a_key_is_refused_and_a_persons_version_is_taken(): void
    {
        $made = KeysAlone::make($this->app, $this->people, [Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        [$admin, $as] = $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate]);
        $document = $this->documents->document();
        $path = self::pathOf($document);
        [, $viewer] = $this->signedIn([Permission::MessagesDocumentView, Permission::SystemIntegrationKeyView]);
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE document_versions DROP COLUMN made_by_integration_key_id');
            });
            $this->app->instance(KeyColumns::class, new KeyColumns($this->app->make(ConnectionResolverInterface::class)));

            $this->publish($path, ['title' => 'Key', 'body' => "Pending.\n"], ['MH-Integration-Key' => $made->text->text()])->assertStatus(503)
                ->assertJsonPath('error.code', 'unavailable')->assertJsonPath('error.message', "You can't write documents with an integration key until the update finishes.");
            $this->callOperation('DELETE', $path, headers: $this->withTagOf($path, ['MH-Integration-Key' => $made->text->text()]))->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
            $this->publish($path, ['title' => 'Person', 'body' => "Pending.\n"], $as)->assertStatus(201)->assertJsonPath('version', 2);
            $this->callOperation('GET', $path.'/versions/2', headers: $viewer)->assertStatus(200)
                ->assertJsonPath('madeByPersonId', $admin->public_id)->assertJsonPath('madeByIntegrationKey', null);

            $this->assertSame($admin->id, DB::table('document_versions')->where('document_id', $document->id)->where('number', 2)->value('made_by_person_id'));
            $this->assertNull($this->stored(Document::class)->whereKey($document->id)->sole()->retired_at, 'Nothing of the key\'s is done.');
        } finally {
            DB::rollBack();
        }
    }

    public function test_the_migration_that_keeps_the_key_changes_no_row(): void
    {
        $document = $this->documents->document();
        $this->publish(self::pathOf($document), ['title' => 'Kept', 'body' => "Kept.\n"], $this->signedIn([Permission::MessagesDocumentCreate, Permission::MessagesDocumentDelete, Permission::MessagesDocumentEdit, Permission::MessagesDocumentVersionCreate])[1])->assertStatus(201);
        DB::beginTransaction();
        try {
            $before = DB::table('document_versions')->orderBy('id')->get(['id', 'number', 'title', 'body', 'made_by_person_id'])->map(static fn (object $row): array => (array) $row)->all();
            $entries = DB::table('audit_entries')->count();
            $migration = require base_path('database/migrations/'.self::KEY_MIGRATION);
            $this->app->make(MigrationWindow::class)->during(static function () use ($migration): void {
                DB::statement('ALTER TABLE document_versions DROP COLUMN made_by_integration_key_id');
                $migration->up();
                $migration->up();
            });

            $this->assertSame($before, DB::table('document_versions')->orderBy('id')->get(['id', 'number', 'title', 'body', 'made_by_person_id'])->map(static fn (object $row): array => (array) $row)->all());
            $this->assertSame(0, DB::table('document_versions')->whereNotNull('made_by_integration_key_id')->count());
            $this->assertSame($entries, DB::table('audit_entries')->count());
        } finally {
            DB::rollBack();
        }
    }

    /**
     * That the newest audit entry of a record names the key as its actor, and no person.
     *
     * @param  string  $recordId  The record's public id.
     * @param  MadeKey  $made  The key.
     */
    private function assertActorIsTheKey(string $recordId, MadeKey $made): void
    {
        $entry = DB::table('audit_entries')->where('record_public_id', $recordId)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry, $recordId);
        $this->assertSame(['integrationKey', $made->key->public_id, null], [$entry->actor_type, $entry->actor_integration_key_id, $entry->actor_person_id], $recordId);
    }
}
