<?php

declare(strict_types=1);

namespace Tests\Feature\SearchedRecords;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use App\Models\Permissions\Role;
use App\Models\SignIn\Client;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Ledger\LedgerReader;
use App\Services\Permissions\RoleService;
use App\Services\SignIn\ClientService;
use App\Support\ActedBy;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use App\Support\PublicId;
use App\Support\Search\SearchDocument;
use Tests\ApiTestCase;

/**
 * Searching plans, roles, registered clients and plugins (docs/design.md ADM-13, ADM-14), through the
 * whole API layer: each found by name by a caller who may view its type, a plugin with its state, past once
 * off; nothing for a caller who may not view the type, and nothing of a retired role or a removed client,
 * whatever the copy holds; an integration key found by no search, where a client of the same name is; and a
 * write through the API, once the queue is drained, leaving the document a rebuild would.
 */
final class SystemRecordsSearchTest extends SearchedRecordsTestCase
{
    /** What an admin who may view every one of these types holds. */
    private const array VIEW = [Permission::MembersPlanView, Permission::SystemRoleView, Permission::SystemIntegrationKeyView, Permission::SystemClientView, Permission::SystemPluginFaultView, Permission::SystemPluginSettingView];

    public function test_each_type_is_found_by_name_by_a_caller_who_may_view_it_and_a_plugin_that_no_longer_works_is_past(): void
    {
        [, $admin] = $this->signedIn(self::VIEW);
        $word = $this->word('Corbel');
        $plan = $this->fixture->plan();
        $this->callOperation('POST', '/api/v1/plans', $this->planBody('Family '.$word), $this->signedIn([Permission::MembersPlanCreate, Permission::MembersPlanEdit])[1])->assertStatus(201);
        $role = $this->role('Greeter '.$word);
        $client = $this->app->make(ClientService::class)->register('Kiosk '.$word, ['https://kiosk.example.org/back'])->client;
        foreach (self::GROUPS as $group) {
            $this->rebuilt($group);
        }

        $planLines = $this->linesOf(SearchGroup::Plans, $word, $admin);
        $this->assertSame([['text' => 'Family '.$word, 'marks' => [['start' => 7, 'length' => strlen($word)]]]], ApiTestCase::withoutTags(array_column($planLines, 'title')));
        $this->assertSame([], $this->linesOf(SearchGroup::Plans, (string) $plan->public_id.'x', $admin), 'A plan is found by name alone.');
        $this->assertSame([$role->public_id], array_column($this->linesOf(SearchGroup::Roles, $word, $admin), 'id'));
        $this->assertSame([[$client->public_id, 'Works', false]], array_map(static fn (array $line): array => [$line['id'], $line['detail']['text'] ?? null, $line['past']], $this->linesOf(SearchGroup::Clients, $word, $admin)));
        $plugin = $this->linesOf(SearchGroup::Plugins, $this->plugin->name(), $admin);
        $this->assertSame([[$this->plugin->id->value, 'On', false]], array_map(static fn (array $line): array => [$line['id'], $line['detail']['text'] ?? null, $line['past']], $plugin));
        $this->assertContains($this->plugin->id->value, array_column($this->linesOf(SearchGroup::Plugins, 'sends messages', $admin), 'id'), 'Found by what it does.');
    }

    public function test_a_caller_who_may_not_view_a_type_finds_none_of_it_and_a_retired_role_or_a_removed_client_gives_no_line_whatever_the_copy_holds(): void
    {
        [, $admin] = $this->signedIn(self::VIEW);
        [$memberPerson, $member] = $this->signedIn();
        [$eventsAdminPerson, $eventsAdmin] = $this->signedIn([Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $word = $this->word('Dormer');
        $this->callOperation('POST', '/api/v1/plans', $this->planBody('Student '.$word), $this->signedIn([Permission::MembersPlanCreate, Permission::MembersPlanEdit])[1])->assertStatus(201);
        $role = $this->role('Steward '.$word);
        $retired = $this->role('Retired steward '.$word);
        $this->assertTrue($this->app->make(RoleService::class)->retire($retired, ActedBy::system()));
        $client = $this->app->make(ClientService::class)->register('Signage '.$word, ['https://signage.example.org/back'])->client;
        $removed = $this->app->make(ClientService::class)->register('Removed signage '.$word, ['https://removed.example.org/back'])->client;
        $this->app->make(ClientService::class)->remove($removed);
        foreach (self::GROUPS as $group) {
            $this->rebuilt($group);
        }
        $this->plant(SearchGroup::Roles, new SearchDocument($retired->public_id, ['name' => 'Retired steward '.$word]));
        $this->plant(SearchGroup::Clients, new SearchDocument($removed->public_id, ['name' => 'Removed signage '.$word]));
        foreach ([SearchGroup::Plans, SearchGroup::Roles, SearchGroup::Clients] as $group) {
            $this->assertNotSame([], $this->linesOf($group, $word, $admin), "The copy of {$group->value} holds the very words.");
        }
        $this->assertNotSame([], $this->linesOf(SearchGroup::Plugins, $this->plugin->name(), $admin));

        foreach (['a member' => $member, 'an admin who looks after events alone' => $eventsAdmin] as $who => $caller) {
            foreach ([SearchGroup::Plans, SearchGroup::Roles, SearchGroup::Clients] as $group) {
                $this->assertFindsNothing($group, $word, $caller, "No {$group->value} for {$who}.");
            }
            $this->assertFindsNothing(SearchGroup::Plugins, $this->plugin->name(), $caller, "No plugin for {$who}.");
        }
        $planId = (string) ($this->linesOf(SearchGroup::Plans, $word, $admin)[0]['id'] ?? '');
        foreach ([$memberPerson, $eventsAdminPerson] as $person) {
            foreach ([[SearchGroup::Plans, $planId], [SearchGroup::Roles, $role->public_id], [SearchGroup::Clients, $client->public_id], [SearchGroup::Plugins, $this->plugin->id->value]] as [$group, $id]) {
                $this->assertSourceRefuses($group, $person, $id, $group->value);
            }
        }
        $this->assertSame([$role->public_id], array_column($this->linesOf(SearchGroup::Roles, $word, $admin), 'id'), 'No line of a retired role.');
        $this->assertSame([$client->public_id], array_column($this->linesOf(SearchGroup::Clients, $word, $admin), 'id'), 'No line of a removed client.');
    }

    public function test_an_integration_key_is_not_among_the_results_and_a_client_of_the_same_name_is(): void
    {
        [$maker, $admin] = $this->signedIn(self::VIEW);
        $word = $this->word('Gable');
        $key = $this->key('Gate '.$word, $maker->publicId());
        $client = $this->app->make(ClientService::class)->register('Gate '.$word, ['https://gate.example.org/back'])->client;
        foreach (self::GROUPS as $group) {
            $this->rebuilt($group);
        }

        $items = (array) $this->search($word, $admin)->assertStatus(200)->json('items');

        $this->assertSame(['clients'], array_column($items, 'group'), 'A caller who may view keys and clients finds the client alone.');
        $this->assertSame([$client->public_id], array_column($this->linesOf(SearchGroup::Clients, $word, $admin), 'id'));
        $this->assertStringNotContainsString($key->key->public_id, (string) json_encode($items));
    }

    public function test_a_write_through_the_api_then_a_drained_queue_leaves_each_document_a_rebuild_would(): void
    {
        [, $admin] = $this->signedIn([...self::VIEW, Permission::SystemGlobalAdmin, Permission::SystemClientCreate, Permission::SystemClientDelete, Permission::SystemClientEdit, Permission::SystemPluginDisable, Permission::SystemPluginEnable, Permission::SystemPluginTest, Permission::MembersPlanCreate, Permission::MembersPlanEdit]);
        $word = $this->word('Purlin');
        $role = $this->role('Role '.$this->word('before'));
        $client = $this->app->make(ClientService::class)->register('Client '.$this->word('before'), ['https://client.example.org/back'])->client;
        $second = $this->placeInUse();
        foreach (self::GROUPS as $group) {
            $this->rebuilt($group);
        }

        $plan = $this->callOperation('POST', '/api/v1/plans', $this->planBody('Plan '.$word), $admin)->assertStatus(201)->json('id');
        $this->callOperation('PATCH', '/api/v1/roles/'.$role->public_id, ['name' => 'Role '.$word], $this->withTagOf('/api/v1/roles/'.$role->public_id, $admin))->assertStatus(200);
        $this->callOperation('PATCH', '/api/v1/clients/'.$client->public_id, ['name' => 'Client '.$word], $this->withTagOf('/api/v1/clients/'.$client->public_id, $admin))->assertStatus(200);
        $this->callOperationFromRead('PUT', '/api/v1/plugins/'.$second->id->value.'/state', ['state' => 'off'], $admin)->assertStatus(200);
        $this->drain();

        foreach ([[SearchGroup::Plans, (string) $plan], [SearchGroup::Roles, $role->public_id], [SearchGroup::Clients, $client->public_id], [SearchGroup::Plugins, $second->id->value]] as [$group, $id]) {
            $this->assertNotNull($this->held($group, $id), "The {$group->value} document is held.");
            $this->assertHeldAsRebuilt($group, $id, "The {$group->value} document is what a rebuild would write.");
        }
        foreach ([SearchGroup::Plans, SearchGroup::Roles, SearchGroup::Clients] as $group) {
            $this->assertCount(1, $this->linesOf($group, $word, $admin), "The new name finds the {$group->value} record.");
        }
        $this->assertSame([['Off', true]], array_map(static fn (array $line): array => [$line['detail']['text'] ?? null, $line['past']], $this->linesOf(SearchGroup::Plugins, $second->name(), $admin)), 'A plugin turned off is past, and says so.');
    }

    /**
     * The body of a plan to make through the API.
     *
     * @param  string  $name  Its name.
     * @return array<string, mixed>
     */
    private function planBody(string $name): array
    {
        return ['name' => $name, 'price' => ['amount' => 4500, 'currency' => $this->app->make(LedgerReader::class)->currency()], 'term' => 'monthly', 'peopleCovered' => 1, 'gracePeriodSeconds' => 864000, 'needsApproval' => false, 'publicCanBuy' => true];
    }

    /**
     * A role of this test's own that gives nothing.
     *
     * @param  string  $name  Its name.
     */
    private function role(string $name): Role
    {
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = Level::None;
        }

        return $this->app->make(RoleService::class)->create(new RoleDefinition($name, new AreaLevels($levels), []));
    }

    /**
     * An integration key that may read the organization's facts.
     *
     * @param  string  $name  What it is called.
     * @param  PublicId  $madeBy  Who made it.
     */
    private function key(string $name, PublicId $madeBy): MadeKey
    {
        return $this->app->make(IntegrationKeyService::class)->make($name, [Permission::MembersPlanView], null, null, $madeBy);
    }
}
