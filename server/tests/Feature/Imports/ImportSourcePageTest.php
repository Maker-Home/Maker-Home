<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Imports\ImportRunType;
use App\Enums\Integrations\PluginState;
use App\Enums\Scheduling\Schedule;
use App\Enums\WorkingTable;
use App\Models\Scheduling\ScheduledJob;
use App\Services\Audit\WorkingStore;
use App\Services\Imports\ImportEngine;
use App\Services\Imports\MoneyImport;
use App\Services\Integrations\PluginAdministration;
use App\Services\Scheduling\ScheduledJobs;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportRunRecord;
use App\Support\Imports\ImportSettings;
use App\Support\Integrations\InstalledPlugin;
use App\Support\People\NewPerson;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * What an import source's page holds (docs/design.md MIG-3, MIG-6, R575, SEC-6), read by readPlugin and
 * listPlugins: to a caller who may view imports and not plugins, the lines the imports part says of the
 * source and the section of its runs with the acts the caller may take, and no setting; to one who may
 * view plugins and not imports, the settings alone; to one who may view neither, nothing, as for a plugin
 * that does not exist. How many records the last run left waiting for a person is worked out as it is
 * read, so a record linked by hand leaves the count and the page keeps its tag.
 */
final class ImportSourcePageTest extends ImportsTestCase
{
    public function test_a_caller_who_may_view_imports_alone_is_shown_the_runs_and_their_lines_and_no_setting(): void
    {
        $source = $this->source();
        $this->held->hold($source->name(), self::personRecord('p1', 'Waiting Sample', [ImportFields::EMAIL => $this->typedEmail('Typed Sample')]));
        $run = $this->importFrom($source);
        [, $as] = $this->signedIn([Permission::SystemPluginView, Permission::SystemImportRunView]);

        $page = $this->callOperation('GET', '/api/v1/plugins/'.$source->id->value, headers: $as);

        $page->assertStatus(200)->assertJsonPath('name', $source->name())->assertJsonPath('capability', 'importSourceInterface');
        $this->assertSame(['details', 'importRuns'], array_column((array) $page->json('sections'), 'type'));
        $this->assertStringNotContainsString('"settings":{', (string) $page->getContent(), 'No setting, state or address of the plugin is shown.');
        $lines = (array) $page->json('sections.0.details.lines');
        $this->assertSame([
            ['Last run', 'Finished, a full run', 'good'],
            ['Now', 'No run is waiting or running', null],
            ['Waiting for a person', '1 record', 'warning'],
            ['Next run', 'An incremental run is due', null],
        ], array_map(static fn (array $line): array => [$line['label'], $line['value'], $line['tone']], $lines));
        $this->assertSame($run->finishedAt?->getTimestamp(), CarbonImmutable::parse((string) $lines[0]['at'])->getTimestamp());
        $page->assertJsonPath('sections.1.importRuns', ['pluginId' => $source->id->value, 'mayStartRuns' => false, 'mayLinkRecords' => false, 'mayUnlinkRecords' => false, 'maySettleGoneRecords' => false, 'mayRefreshPeople' => false, 'waitingForAPerson' => 1]);
        $this->assertSame('no-store', $page->headers->get('Cache-Control'));
    }

    public function test_a_record_linked_by_hand_no_longer_waits_and_the_acts_follow_the_callers_permissions(): void
    {
        $source = $this->source();
        $email = $this->typedEmail('Linked Sample');
        $this->held->hold($source->name(), self::personRecord('p2', 'Linked Sample', [ImportFields::EMAIL => $email]));
        $this->importFrom($source);
        $person = $this->people->person();
        [$adminId, $as] = $this->signedIn([Permission::SystemPluginView, Permission::SystemImportRunView, Permission::SystemImportLinkCreate, Permission::SystemImportLinkDelete, Permission::SystemImportRunCreate, Permission::SystemImportRunSettleGoneRecord, Permission::MembersImportRefreshCreate, Permission::MembersImportRefreshView]);
        $this->permissions->authorize($adminId, $person->public_id);

        $before = $this->callOperation('GET', '/api/v1/plugins/'.$source->id->value, headers: $as)->assertStatus(200);
        $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/importLinks', ['pluginId' => $source->id->value, 'sourceReference' => 'p2'], $as)->assertStatus(201);
        $after = $this->callOperation('GET', '/api/v1/plugins/'.$source->id->value, headers: $as)->assertStatus(200);

        $before->assertJsonPath('sections.0.details.lines.2.value', '1 record')
            ->assertJsonPath('sections.1.importRuns.mayStartRuns', true)->assertJsonPath('sections.1.importRuns.mayLinkRecords', true)->assertJsonPath('sections.1.importRuns.mayUnlinkRecords', true)->assertJsonPath('sections.1.importRuns.maySettleGoneRecords', true)->assertJsonPath('sections.1.importRuns.mayRefreshPeople', true);
        $after->assertJsonPath('sections.0.details.lines.2', ['label' => 'Waiting for a person', 'value' => 'None', 'at' => null, 'tone' => null])
            ->assertJsonPath('sections.1.importRuns.waitingForAPerson', 0);
        $this->assertSame($before->json('etag'), $after->json('etag'), 'The count is worked out as it is read, so the page keeps its tag.');
    }

    public function test_the_next_run_is_the_soonest_the_mirror_of_this_source_is_scheduled_for(): void
    {
        $source = $this->source();
        $other = $this->source();
        $this->settings->set(ImportSettings::INCREMENTAL_RUN_MINUTES, 1440);
        $this->importFrom($source);
        $scheduled = $this->app->make(ScheduledJobs::class);
        [$hourly, $elsewhere] = DB::transaction(static fn (): array => [
            $scheduled->schedule('imports.mirror', Schedule::Hourly, null, ['pluginId' => $source->id->value, 'dryRun' => false], ActedBy::system()),
            $scheduled->schedule('imports.mirror', Schedule::Minutely, null, ['pluginId' => $other->id->value], ActedBy::system()),
        ]);
        $this->assertInstanceOf(ScheduledJob::class, $hourly);
        $this->assertInstanceOf(ScheduledJob::class, $elsewhere);
        [, $as] = $this->signedIn([Permission::SystemPluginView, Permission::SystemImportRunView]);

        $page = $this->callOperation('GET', '/api/v1/plugins/'.$source->id->value, headers: $as)->assertStatus(200);

        $page->assertJsonPath('sections.0.details.lines.3.label', 'Next run')
            ->assertJsonPath('sections.0.details.lines.3.value', 'A full run a person scheduled is due');
        $due = CarbonImmutable::parse((string) $page->json('sections.0.details.lines.3.at'));
        $now = CarbonImmutable::now();
        $this->assertTrue($due > $now && $due <= $now->addHour(), 'An hourly mirror is due within the hour.');
        $this->assertSame(0, $due->minute);
    }

    public function test_the_next_run_is_the_one_the_import_schedule_starts_next_and_of_its_type(): void
    {
        $source = $this->source();
        $other = $this->source();
        $full = $this->importFrom($source);
        $leftOver = $this->importFrom($other);
        // A full run that leaves documents to bring needs a source larger than a run's share; its line is written as the run writes it.
        $this->app->make(WorkingStore::class)->write(WorkingTable::ImportComparisonRows, static fn (Builder $rows): bool => $rows->insert(['import_run_id' => $leftOver->id, 'position' => 99, 'measure' => MoneyImport::INVOICES_TO_BRING, 'source_figure' => 3, 'here_figure' => 0, 'created_at' => now(), 'updated_at' => now()]));
        [, $as] = $this->signedIn([Permission::SystemPluginView, Permission::SystemImportRunView]);
        $next = fn (InstalledPlugin $of): array => (array) $this->callOperation('GET', '/api/v1/plugins/'.$of->id->value, headers: $as)->assertStatus(200)->json('sections.0.details.lines.3');

        $incremental = $next($source);
        $leftToBring = $next($other);
        $this->travel(8)->days();
        $daysPassed = $next($source);
        $administration = $this->app->make(PluginAdministration::class);
        $turnedOff = $this->actors->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction(static fn (): mixed => $administration->changeState($source, PluginState::Off)));
        $this->assertInstanceOf(InstalledPlugin::class, $turnedOff);
        $off = $next($source);

        $this->assertSame(['Next run', 'Not on a schedule', null], [$off['label'], $off['value'], $off['at']], 'A source that is off is not scheduled.');
        $this->assertSame('An incremental run is due', $incremental['value']);
        $this->assertSame(CarbonImmutable::instance($full->startedAt ?? $full->createdAt)->addMinutes(15)->getTimestamp(), CarbonImmutable::parse((string) $incremental['at'])->getTimestamp());
        $this->assertSame('A full run is due', $leftToBring['value'], 'A full run that left invoices to bring is followed by another.');
        $this->assertSame(CarbonImmutable::instance($leftOver->startedAt ?? $leftOver->createdAt)->addMinutes(15)->getTimestamp(), CarbonImmutable::parse((string) $leftToBring['at'])->getTimestamp());
        $this->assertSame('A full run is due', $daysPassed['value']);
    }

    public function test_where_a_person_scheduled_a_mirror_beside_the_import_schedule_the_sooner_is_shown_and_named(): void
    {
        $source = $this->source();
        $this->settings->set(ImportSettings::INCREMENTAL_RUN_MINUTES, 1440);
        $this->importFrom($source);
        $scheduled = $this->app->make(ScheduledJobs::class);
        $hourly = DB::transaction(static fn (): mixed => $scheduled->schedule('imports.mirror', Schedule::Hourly, null, ['pluginId' => $source->id->value], ActedBy::system()));
        $this->assertInstanceOf(ScheduledJob::class, $hourly);
        [, $as] = $this->signedIn([Permission::SystemPluginView, Permission::SystemImportRunView]);

        $mirrorSooner = $this->callOperation('GET', '/api/v1/plugins/'.$source->id->value, headers: $as)->assertStatus(200);
        $this->settings->set(ImportSettings::INCREMENTAL_RUN_MINUTES, 1);
        $this->travel(10)->minutes();
        $scheduleSooner = $this->callOperation('GET', '/api/v1/plugins/'.$source->id->value, headers: $as)->assertStatus(200);

        $mirrorSooner->assertJsonPath('sections.0.details.lines.3.value', 'A full dry run a person scheduled is due');
        $scheduleSooner->assertJsonPath('sections.0.details.lines.3.value', 'An incremental run is due');
    }

    public function test_the_last_run_says_its_type(): void
    {
        $source = $this->source();
        $this->importFrom($source);
        $incremental = $this->app->make(ImportEngine::class)->runNow($source, false, null, $this->ids->next(), ImportRunType::Incremental);
        $this->assertInstanceOf(ImportRunRecord::class, $incremental);
        [, $as] = $this->signedIn([Permission::SystemPluginView, Permission::SystemImportRunView]);

        $page = $this->callOperation('GET', '/api/v1/plugins/'.$source->id->value, headers: $as)->assertStatus(200);

        $page->assertJsonPath('sections.0.details.lines.0.value', 'Finished, an incremental run');
    }

    public function test_a_caller_who_may_view_plugins_alone_is_shown_the_settings_and_not_the_runs(): void
    {
        $source = $this->source();
        [, $as] = $this->signedIn([Permission::SystemPluginView, Permission::SystemPluginFaultView, Permission::SystemPluginSettingView]);

        $page = $this->callOperation('GET', '/api/v1/plugins/'.$source->id->value, headers: $as);

        $page->assertStatus(200)->assertJsonCount(1, 'sections')->assertJsonPath('sections.0.type', 'settings')->assertJsonPath('sections.0.settings.state', 'inUse');
    }

    public function test_a_caller_who_may_view_neither_is_refused_naming_the_permission_to_see_its_settings_and_is_listed_none(): void
    {
        $source = $this->source();
        [, $as] = $this->signedIn([Permission::SystemPluginView]);
        $this->askTheDoubleForAuthorization();

        $page = $this->callOperation('GET', '/api/v1/plugins/'.$source->id->value, headers: $as);
        $missing = $this->callOperation('GET', '/api/v1/plugins/'.$this->ids->next()->value, headers: $as);
        $listed = $this->callOperation('GET', '/api/v1/plugins?capability=importSourceInterface&limit=200', headers: $as);

        $page->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::SystemPluginSettingView->value);
        $missing->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $listed->assertStatus(200)->assertJsonPath('items', []);
    }

    public function test_the_list_gives_a_caller_who_may_view_imports_alone_the_section_of_the_runs_and_no_state_to_filter_by(): void
    {
        $source = $this->source();
        [, $as] = $this->signedIn([Permission::SystemPluginView, Permission::SystemImportRunView]);

        $listed = $this->callOperation('GET', '/api/v1/plugins?capability=importSourceInterface&limit=200', headers: $as)->assertStatus(200);
        $byState = $this->callOperation('GET', '/api/v1/plugins?capability=importSourceInterface&state=inUse&limit=200', headers: $as)->assertStatus(200);

        $mine = collect((array) $listed->json('items'))->firstWhere('id', $source->id->value);
        $this->assertIsArray($mine);
        $this->assertSame(['importRuns'], array_column($mine['sections'], 'type'), 'A list gives no lines, and this caller no settings.');
        $this->assertSame([], $byState->json('items'), 'A plugin\'s state is a part of its settings, which this caller may not see.');
    }

    /**
     * The email address of a person who typed it and never confirmed it, so a record that gives it
     * matches nobody and waits for a person.
     *
     * @param  string  $name  Their name.
     */
    private function typedEmail(string $name): string
    {
        $records = $this->app->make(PersonRepository::class);
        $person = $records->create(new NewPerson(legalName: $name, email: 'typed-'.$this->tail().'@example.org'));

        return (string) $records->getEmail($person)?->value;
    }
}
