<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\IntegrationKeys\IntegrationKeyType;
use App\Models\Imports\ImportLink;
use App\Models\People\Person;
use App\Services\Audit\MigrationWindow;
use App\Services\Imports\ImportEngine;
use App\Services\Imports\ImportRuns;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\Api\Caller;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\Integrations\InstalledPlugin;
use App\Support\PublicId;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key starts an import run and brings a person up to date from their source (docs/design.md
 * MIG-3, MIG-29, API-22): a key given the permission starts each, the run names the key and no person, and
 * the key is given in the answer only to a reader who may see integration keys. A run a key started is not
 * one on a schedule. A key without the permission is refused and starts nothing. A person's run names the
 * person, and so does one by a personal token and one by the frontend's key beside a person's token. Until
 * the migration that keeps the key has run, a key is refused and a person's run is started. The check holds
 * a run to one starter.
 */
final class KeyImportRunTest extends ImportsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_a_key_starts_a_run_and_the_run_names_the_key_and_no_person(): void
    {
        $source = $this->source();
        $made = KeysAlone::make($this->app, $this->people, [Permission::SystemImportLinkCreate, Permission::SystemImportLinkDelete, Permission::SystemImportRunCreate, Permission::SystemImportRunSettleGoneRecord]);
        $headers = $this->asKey($made, Permission::SystemImportLinkCreate, Permission::SystemImportLinkDelete, Permission::SystemImportRunCreate, Permission::SystemImportRunSettleGoneRecord, Permission::SystemIntegrationKeyView);

        $started = $this->callOperation('POST', '/api/v1/importRuns', ['pluginId' => $source->id->value], $headers)->assertStatus(202)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('startedByPersonId', null)->assertJsonPath('startedByIntegrationKey.id', $made->key->public_id);

        $row = DB::table('import_runs')->where('public_id', $started->json('id'))->sole();
        $this->assertSame([null, $made->key->id], [$row->started_by_person, (int) $row->started_by_integration_key_id]);
        $run = $this->runs()->find((string) $started->json('id'));
        $this->assertNotNull($run);
        $this->assertFalse($run->unattended(), 'A run a key started is not one on a schedule.');
        [, $reader] = $this->signedIn([Permission::SystemImportRunView]);
        $this->callOperation('GET', '/api/v1/importRuns/'.$started->json('id'), headers: $reader)->assertStatus(200)
            ->assertJsonPath('startedByPersonId', null)->assertJsonPath('startedByIntegrationKey.id', $made->key->public_id);
        $this->callOperation('POST', '/api/v1/importRuns', ['pluginId' => $source->id->value], $headers)->assertStatus(409)->assertJsonPath('error.code', 'runInProgress');
    }

    public function test_what_a_keys_run_writes_is_the_systems_act_caused_by_the_run(): void
    {
        $source = $this->source();
        $made = KeysAlone::make($this->app, $this->people, [Permission::SystemImportLinkCreate, Permission::SystemImportLinkDelete, Permission::SystemImportRunCreate, Permission::SystemImportRunSettleGoneRecord]);
        $reference = 'k'.bin2hex(random_bytes(4));
        $this->held->hold($source->name(), self::personRecord($reference, 'Kelp Sample'));

        $runId = (string) $this->callOperation('POST', '/api/v1/importRuns', ['pluginId' => $source->id->value, 'dryRun' => false], $this->asKey($made, Permission::SystemImportRunCreate))->assertStatus(202)->json('id');
        $this->app->make(ImportEngine::class)->run($runId);

        $link = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('source_reference', $reference)->sole();
        $person = $this->stored(Person::class)->whereKey($link->localId())->sole();
        $entry = DB::table('audit_entries')->where('record_public_id', $person->public_id)->orderBy('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame(['system', null, null, null, 'importRun:'.$runId], [$entry->actor_type, $entry->actor_person_id, $entry->actor_integration_key_id, $entry->for_person_id, $entry->cause]);
    }

    public function test_a_key_brings_a_person_up_to_date_and_the_run_names_the_key(): void
    {
        $source = $this->source();
        $nova = $this->linked($source);
        $made = KeysAlone::make($this->app, $this->people, [Permission::MembersImportRefreshCreate, Permission::MembersImportRefreshView]);
        $headers = $this->asKey($made, Permission::MembersImportRefreshCreate);
        $this->permissions->reach($made->key->publicId(), $nova->public_id);

        $started = $this->callOperation('POST', '/api/v1/people/'.$nova->public_id.'/importRefreshes', null, $headers)->assertStatus(202)->assertJsonPath('personId', $nova->public_id);

        $row = DB::table('import_runs')->where('public_id', $started->json('id'))->sole();
        $this->assertSame([null, $made->key->id], [$row->started_by_person, (int) $row->started_by_integration_key_id]);
    }

    public function test_a_key_without_the_permission_is_refused_and_starts_nothing(): void
    {
        $source = $this->source();
        $nova = $this->linked($source);
        $made = KeysAlone::make($this->app, $this->people, [Permission::SystemImportRunView]);
        $headers = $this->asKey($made, Permission::SystemImportRunView);
        $this->permissions->reach($made->key->publicId(), $nova->public_id);
        $runs = $this->rows('import_runs');

        $this->callOperation('POST', '/api/v1/importRuns', ['pluginId' => $source->id->value], $headers)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', '/api/v1/people/'.$nova->public_id.'/importRefreshes', null, $headers)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertSame($runs, $this->rows('import_runs'));
    }

    public function test_a_person_a_personal_token_and_the_frontends_key_beside_a_persons_token_each_name_the_person(): void
    {
        $key = KeysAlone::make($this->app, $this->people, [Permission::SystemImportRunView]);
        $callers = [
            'signed in' => fn (PublicId $person): Caller => new Caller(CredentialType::Token, $person, $this->ids->next(), [TokenScope::Everything]),
            'personal token' => fn (PublicId $person): Caller => new Caller(CredentialType::PersonalToken, $person, $this->ids->next(), [TokenScope::Everything]),
            'beside the frontend\'s key' => fn (PublicId $person): Caller => new Caller(CredentialType::Token, $person, $this->ids->next(), [TokenScope::Everything], $key->key->publicId()),
        ];
        foreach ($callers as $which => $caller) {
            $source = $this->source();
            $person = $this->people->person();
            $this->callers->accept($person->public_id, $caller($person->publicId()));
            $this->permissions->hold($person->publicId(), Permission::SystemImportRunCreate);

            $started = $this->callOperation('POST', '/api/v1/importRuns', ['pluginId' => $source->id->value], ['Authorization' => 'Bearer '.$person->public_id])->assertStatus(202)
                ->assertJsonPath('startedByPersonId', $person->public_id);

            $row = DB::table('import_runs')->where('public_id', $started->json('id'))->sole();
            $this->assertSame([$person->public_id, null], [$row->started_by_person, $row->started_by_integration_key_id], $which);
        }
    }

    public function test_while_the_column_is_pending_a_key_is_refused_and_a_persons_run_is_started(): void
    {
        $source = $this->source();
        $other = $this->source();
        $made = KeysAlone::make($this->app, $this->people, [Permission::SystemImportLinkCreate, Permission::SystemImportLinkDelete, Permission::SystemImportRunCreate, Permission::SystemImportRunSettleGoneRecord]);
        $headers = $this->asKey($made, Permission::SystemImportRunCreate);
        [$adminId, $as] = $this->signedIn([Permission::SystemImportLinkCreate, Permission::SystemImportLinkDelete, Permission::SystemImportRunCreate, Permission::SystemImportRunSettleGoneRecord]);
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE import_runs DROP COLUMN started_by_integration_key_id');
            });
            $this->app->instance(KeyColumns::class, new KeyColumns($this->app->make(ConnectionResolverInterface::class)));
            $this->app->forgetInstance(ImportRuns::class);
            $runs = $this->rows('import_runs');

            $this->callOperation('POST', '/api/v1/importRuns', ['pluginId' => $source->id->value], $headers)->assertStatus(503)->assertJsonPath('error.code', 'unavailable')
                ->assertJsonPath('error.message', "You can't start import runs with an integration key until the update finishes.");
            $this->assertSame($runs, $this->rows('import_runs'));

            $this->callOperation('POST', '/api/v1/importRuns', ['pluginId' => $other->id->value], $as)->assertStatus(202)->assertJsonPath('startedByPersonId', $adminId->value);
        } finally {
            DB::rollBack();
            $this->app->forgetInstance(KeyColumns::class);
            $this->app->forgetInstance(ImportRuns::class);
        }
    }

    public function test_the_check_holds_a_run_to_one_starter(): void
    {
        $source = $this->source();
        $made = KeysAlone::make($this->app, $this->people, [Permission::SystemImportLinkCreate, Permission::SystemImportLinkDelete, Permission::SystemImportRunCreate, Permission::SystemImportRunSettleGoneRecord]);
        $started = $this->callOperation('POST', '/api/v1/importRuns', ['pluginId' => $source->id->value], $this->asKey($made, Permission::SystemImportRunCreate))->assertStatus(202);

        $someone = $this->people->person()->public_id;
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function () use ($started, $someone): void {
                DB::table('import_runs')->where('public_id', $started->json('id'))->update(['started_by_person' => $someone]);
            });
            $this->fail('The check refuses a run started by a person and a key.');
        } catch (QueryException $refused) {
            $this->assertStringContainsString('import_runs_one_started_by', $refused->getMessage());
        } finally {
            DB::rollBack();
        }
    }

    /**
     * The headers of a call by a key alone, the key holding some permissions in this part's fake.
     *
     * @param  MadeKey  $made  The key.
     * @param  Permission  ...$permissions  What it holds.
     * @return array<string, string>
     */
    private function asKey(MadeKey $made, Permission ...$permissions): array
    {
        $keyId = $made->key->publicId();
        $this->callers->accept('key-'.$keyId->value, new Caller(CredentialType::IntegrationKey, null, null, [], $keyId, IntegrationKeyType::General));
        $this->permissions->hold($keyId, ...$permissions);

        return ['Authorization' => 'Bearer key-'.$keyId->value];
    }

    /**
     * A person a whole run of a source brought in, and so linked to it.
     *
     * @param  InstalledPlugin  $source  The source.
     */
    private function linked(InstalledPlugin $source): Person
    {
        $reference = 'k'.bin2hex(random_bytes(4));
        $this->held->hold($source->name(), self::personRecord($reference, 'Nova Sample'));
        $this->importFrom($source);
        $link = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('source_reference', $reference)->sole();

        return $this->stored(Person::class)->whereKey($link->localId())->sole();
    }
}
