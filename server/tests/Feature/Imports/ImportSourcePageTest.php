<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\Permission;
use App\Support\Imports\ImportFields;
use App\Support\People\NewPerson;

/**
 * What an import source's page holds, read by readPlugin and listPlugins, to each caller as far as they may view
 * imports and plugins (MIG-3, INT-6, SEC-6).
 */
final class ImportSourcePageTest extends ImportsTestCase
{
    public function test_a_caller_who_may_view_imports_alone_is_shown_the_runs_and_no_setting(): void
    {
        $source = $this->source();
        $this->held->hold($source->name(), self::personRecord('p1', 'Waiting Sample', [ImportFields::EMAIL => $this->typedEmail('Typed Sample')]));
        $this->importFrom($source);
        [, $as] = $this->signedIn([Permission::SystemPluginView, Permission::SystemImportRunView]);

        $page = $this->callOperation('GET', '/api/v1/plugins/'.$source->id->value, headers: $as);

        $page->assertStatus(200)->assertJsonPath('name', $source->name())->assertJsonPath('capability', 'importSourceInterface');
        $this->assertSame(['importRuns'], array_column((array) $page->json('sections'), 'type'));
        $this->assertStringNotContainsString('"settings":{', (string) $page->getContent(), 'No setting, state or address of the plugin is shown.');
        $page->assertJsonPath('sections.0.importRuns', ['pluginId' => $source->id->value, 'mayStartRuns' => false, 'mayLinkRecords' => false, 'mayUnlinkRecords' => false, 'mayRefreshPeople' => false, 'waitingForAPerson' => 1]);
        $this->assertSame('no-store', $page->headers->get('Cache-Control'));
    }

    public function test_a_record_linked_by_hand_no_longer_waits_and_the_acts_follow_the_callers_permissions(): void
    {
        $source = $this->source();
        $email = $this->typedEmail('Linked Sample');
        $this->held->hold($source->name(), self::personRecord('p2', 'Linked Sample', [ImportFields::EMAIL => $email]));
        $this->importFrom($source);
        $person = $this->people->person();
        [$adminId, $as] = $this->signedIn([Permission::SystemPluginView, Permission::SystemImportRunView, Permission::SystemImportLinkCreate, Permission::SystemImportLinkDelete, Permission::SystemImportRunCreate, Permission::MembersImportRefreshCreate, Permission::MembersImportRefreshView]);
        $this->permissions->authorize($adminId, $person->public_id);

        $before = $this->callOperation('GET', '/api/v1/plugins/'.$source->id->value, headers: $as)->assertStatus(200);
        $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/importLinks', ['pluginId' => $source->id->value, 'sourceReference' => 'p2'], $as)->assertStatus(201);
        $after = $this->callOperation('GET', '/api/v1/plugins/'.$source->id->value, headers: $as)->assertStatus(200);

        $before->assertJsonPath('sections.0.importRuns.waitingForAPerson', 1)
            ->assertJsonPath('sections.0.importRuns.mayStartRuns', true)->assertJsonPath('sections.0.importRuns.mayLinkRecords', true)->assertJsonPath('sections.0.importRuns.mayUnlinkRecords', true)->assertJsonPath('sections.0.importRuns.mayRefreshPeople', true);
        $after->assertJsonPath('sections.0.importRuns.waitingForAPerson', 0);
        $this->assertSame($before->json('etag'), $after->json('etag'), 'The count is worked out as it is read, so the page keeps its tag.');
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
