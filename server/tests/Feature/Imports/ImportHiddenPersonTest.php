<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\PermissionAnswer;
use App\Contracts\ReauthenticationVerifier;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\Imports\ImportLink;
use App\Models\People\Person;
use App\Support\Integrations\InstalledPlugin;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api\HidingPermissionAnswer;
use Tests\Support\Api\ScriptedReauthentications;

/**
 * The operations of the imports tag about the person their path names, called by a caller who reaches
 * that person and may not see their name (docs/design.md R129, SEC-10): refreshing them from the import,
 * reading that refresh, linking a record to them and undoing their link. Each answers exactly as for an
 * id that names nobody, before its input and its reauthentication are looked at, and leaves no run, link,
 * job, audit entry or hook behind. A run names the person it brought up to date and the person who
 * started it only to a caller who may see their names.
 */
final class ImportHiddenPersonTest extends ImportsTestCase
{
    public function test_each_operation_about_a_person_the_caller_may_not_name_is_answered_as_for_an_unknown_id_and_leaves_nothing(): void
    {
        $source = $this->source();
        [$adminId, $as] = $this->signedIn([Permission::MembersImportRefreshCreate, Permission::MembersImportRefreshView, Permission::SystemImportLinkCreate, Permission::SystemImportLinkDelete, Permission::SystemImportRunCreate, Permission::SystemImportRunSettleGoneRecord]);
        $this->held->hold($source->name(), self::personRecord('h1', 'Hidden Sample'), self::personRecord('h2', 'Second Sample'));
        $run = $this->importFrom($source);
        $hidden = $this->linked($source, 'h1');
        $this->permissions->reach($adminId, $hidden->public_id);
        $hiding = new HidingPermissionAnswer($this->permissions);
        $hiding->hide($hidden->publicId(), VisibilityClass::Name);
        $this->app->instance(PermissionAnswer::class, $hiding);
        $unknown = $this->ids->next()->value;
        $calls = [
            'refreshPersonFromImport' => ['POST', '/importRefreshes', null],
            'readPersonImportRefresh' => ['GET', '/importRefreshes/'.$run->publicId->value, null],
            'linkImportedRecord' => ['POST', '/importLinks', ['pluginId' => $source->id->value, 'sourceReference' => 'h2']],
            'unlinkImportedRecord' => ['DELETE', '/importLinks/'.$source->id->value, null],
        ];
        foreach ($calls as $operation => [$method, $tail, $body]) {
            $rows = $this->rowCounts();
            $this->reauthentications(false);
            $bad = $method === 'GET' || $method === 'DELETE' ? [$tail.'?undeclared=1', null] : [$tail, ['undeclared' => true]];

            $noReauthentication = $this->callOperation($method, '/api/v1/people/'.$hidden->public_id.$bad[0], $bad[1], $as);
            $nobody = $this->callOperation($method, '/api/v1/people/'.$unknown.$bad[0], $bad[1], $as);
            $this->reauthentications(true);
            $proven = $this->callOperation($method, '/api/v1/people/'.$hidden->public_id.$tail, $body, $as);

            $this->assertSame($nobody->assertStatus(403)->getContent(), $noReauthentication->getContent(), "{$operation} answers bad input without a reauthentication about a hidden person as for nobody.");
            $this->assertSame($nobody->getContent(), $proven->getContent(), "{$operation} answers a hidden person as for nobody.");
            $this->assertSame($rows, $this->rowCounts(), "{$operation} leaves no run, link, job, audit entry or hook.");
        }
        $this->assertNull($this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('source_reference', 'h1')->sole()->end_type, 'The link still holds.');
    }

    public function test_a_run_names_the_person_it_refreshed_and_who_started_it_only_to_a_caller_who_may_see_their_names(): void
    {
        $source = $this->source();
        [$adminId, $as] = $this->signedIn([Permission::MembersImportRefreshCreate, Permission::MembersImportRefreshView]);
        [, $reader] = $this->signedIn([Permission::SystemImportRunView]);
        $this->held->hold($source->name(), self::personRecord('r1', 'Refreshed Sample'));
        $this->importFrom($source);
        $refreshed = $this->linked($source, 'r1');
        $this->permissions->reach($adminId, $refreshed->public_id);
        $runId = (string) $this->callOperation('POST', '/api/v1/people/'.$refreshed->public_id.'/importRefreshes', null, $as)->assertStatus(202)->json('id');
        $hiding = new HidingPermissionAnswer($this->permissions);
        $hiding->hide($refreshed->publicId(), VisibilityClass::Name);
        $hiding->hide($adminId, VisibilityClass::Name);
        $this->app->instance(PermissionAnswer::class, $hiding);

        $read = $this->callOperation('GET', '/api/v1/importRuns/'.$runId, headers: $reader)->assertStatus(200);
        $listed = $this->callOperation('GET', '/api/v1/importRuns?pluginId='.$source->id->value, headers: $reader)->assertStatus(200);

        $this->assertSame([null, null], [$read->json('personId'), $read->json('startedByPersonId')], 'Neither person is named to a caller who may not see their names.');
        $run = array_values(array_filter((array) $listed->json('items'), static fn (mixed $item): bool => is_array($item) && $item['id'] === $runId))[0];
        $this->assertSame([null, null], [$run['personId'], $run['startedByPersonId']]);
    }

    /**
     * The person an import made from a source's record.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $outsideId  The source's id for the record.
     */
    private function linked(InstalledPlugin $source, string $outsideId): Person
    {
        $link = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('source_reference', $outsideId)->sole();

        return $this->stored(Person::class)->whereKey($link->localId())->sole();
    }

    /**
     * Bind a reauthentication that is given or not, for the rest of the test.
     *
     * @param  bool  $given  Whether the reauthentication is given.
     */
    private function reauthentications(bool $given): void
    {
        $reauthentications = new ScriptedReauthentications;
        $reauthentications->given = $given;
        $this->app->instance(ReauthenticationVerifier::class, $reauthentications);
    }

    /**
     * How many rows the tables hold that a call about a person leaves behind.
     *
     * @return array<string, int> By table.
     */
    private function rowCounts(): array
    {
        $counts = [];
        foreach (['import_runs', 'import_links', 'people', 'jobs', 'hook_outbox', 'idempotency_keys', 'audit_entries'] as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        return $counts;
    }
}
