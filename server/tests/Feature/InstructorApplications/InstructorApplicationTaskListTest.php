<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorApplications;

use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\SignIn\SignInFactor;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\Tasks\TaskListSettings;
use App\Support\ActedBy;
use App\Support\Permissions\RoleDefinition;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use Tests\ApiTestCase;

/**
 * The events role's task list of instructor applications (docs/design.md EVT-41, QUE-2, QUE-3, SEC-10): each
 * open application is an item about its person, since it was made, oldest first, naming the program; it
 * leaves when it is accepted, declined or withdrawn, with nothing stored to say it is there. A holder who
 * may not see the person's name is not given the item.
 */
final class InstructorApplicationTaskListTest extends InstructorApplicationsTestCase
{
    public function test_an_open_application_is_an_item_naming_the_program_until_it_is_accepted_declined_or_withdrawn(): void
    {
        $declaration = $this->declaration();
        $this->assertSame(['Instructor applications', ['Events']], [$declaration->name, $declaration->startingRoles]);
        [$accepted, $person, , $program] = $this->opened();
        [$declined] = $this->opened();
        [$withdrawn, , $asWithdrawing] = $this->opened();
        [, $admin] = $this->sessionsAdmin();
        $holder = $this->holder([...self::everyPermissionOf([Area::Events]), Permission::MembersPersonView]);
        $notNaming = $this->holder(self::everyPermissionOf([Area::Events]));

        $items = $this->items($holder);
        $this->assertSame(['type' => 'instructorApplication', 'id' => $accepted], ApiTestCase::withoutTags($items[$accepted]['record']));
        $this->assertSame(['id' => $person->public_id, 'name' => $person->display_name], ApiTestCase::withoutTags($items[$accepted]['person']));
        $this->assertSame(['programName' => $program->name], ApiTestCase::withoutTags($items[$accepted]['instructorApplication']));
        $this->assertSame([$accepted, $declined, $withdrawn], array_values(array_intersect(array_keys($items), [$accepted, $declined, $withdrawn])), 'Oldest first.');
        $this->assertArrayHasKey($accepted, $this->items($notNaming), 'A holder of the list who may not see people is given the item by the task list\'s permission.');

        $this->accept($accepted, $admin)->assertStatus(200);
        $this->decline($declined, ['reason' => 'Not this term.'], $admin)->assertStatus(200);
        $this->withdraw($withdrawn, $asWithdrawing)->assertStatus(200);

        $left = $this->items($holder);
        foreach ([$accepted, $declined, $withdrawn] as $ended) {
            $this->assertArrayNotHasKey($ended, $left);
            $this->assertNull($declaration->reader()->find($this->applicationRecord($ended)->publicId()));
        }
    }

    /**
     * Every item of the task list the caller lists, by its id, in the order given.
     *
     * @param  array<string, string>  $headers  The caller's headers.
     * @return array<string, array<string, mixed>>
     */
    private function items(array $headers): array
    {
        $response = $this->callOperation('GET', '/api/v1/taskLists/instructorApplications/tasks?limit=200', headers: $headers)->assertStatus(200);
        $this->assertRespondsAsDeclared($response);
        $items = [];
        foreach ((array) $response->json('items') as $item) {
            $item = (array) $item;
            $items[(string) $item['id']] = $item;
        }

        return $items;
    }

    /**
     * The headers of a person signed in with a second factor just proven, holding a role of this test's own
     * of exactly these permissions, the task list given to that role.
     *
     * @param  list<Permission>  $permissions  The role's permissions.
     * @return array<string, string>
     */
    private function holder(array $permissions): array
    {
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Role '.$this->unknownId()->value, $permissions));
        $person = $this->people->withSignIn();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->grantRole($person, $role, null, ActedBy::system()));
        $made = $this->callers->signedIn($person);
        $this->app->make(SignInSessionRepository::class)->verifyFactor($made['session'], SignInFactor::AuthenticatorCode);
        $settings = $this->app->make(TaskListSettings::class);
        $taskList = $settings->of($this->declaration());
        $this->assertNotInstanceOf(Refusal::class, $settings->change($taskList, [...array_map(fn (PublicId $id): ?Role => $this->app->make(RoleService::class)->find($id->value), $taskList->roleIds), $role], null));

        return $made['headers'];
    }

    /**
     * The task list of instructor applications, as declared.
     */
    private function declaration(): TaskListDeclaration
    {
        $taskList = $this->app->make(TaskListDeclarations::class)->find(TaskListKey::InstructorApplications);
        $this->assertNotNull($taskList);

        return $taskList;
    }
}
