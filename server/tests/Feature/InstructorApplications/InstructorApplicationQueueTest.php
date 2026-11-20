<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorApplications;

use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\QueueKey;
use App\Enums\SignIn\SignInFactor;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Services\Queues\QueueSettings;
use App\Support\ActedBy;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use App\Support\Queues\QueueDeclaration;
use App\Support\Queues\QueueDeclarations;
use App\Support\Refusal;
use Tests\ApiTestCase;

/**
 * The events role's queue of instructor applications (docs/design.md EVT-41, QUE-2, QUE-3, SEC-10): each
 * open application is an item about its person, since it was made, oldest first, naming the course; it
 * leaves when it is accepted, declined or withdrawn, with nothing stored to say it is there. A holder who
 * may not see the person's name is not given the item.
 */
final class InstructorApplicationQueueTest extends InstructorApplicationsTestCase
{
    public function test_an_open_application_is_an_item_naming_the_course_until_it_is_accepted_declined_or_withdrawn(): void
    {
        $declaration = $this->declaration();
        $this->assertSame(['Instructor applications', ['Events']], [$declaration->name, $declaration->startingRoles]);
        [$accepted, $person, , $course] = $this->opened();
        [$declined] = $this->opened();
        [$withdrawn, , $asWithdrawing] = $this->opened();
        [, $admin] = $this->eventsAdmin();
        $holder = $this->holder([Area::Events->value => Level::Manage, Area::Members->value => Level::View]);
        $notNaming = $this->holder([Area::Events->value => Level::Manage]);

        $items = $this->items($holder);
        $this->assertSame(['type' => 'instructorApplication', 'id' => $accepted], ApiTestCase::withoutTags($items[$accepted]['record']));
        $this->assertSame(['id' => $person->public_id, 'name' => $person->display_name], ApiTestCase::withoutTags($items[$accepted]['person']));
        $this->assertSame(['courseName' => $course->name], ApiTestCase::withoutTags($items[$accepted]['instructorApplication']));
        $this->assertSame([$accepted, $declined, $withdrawn], array_values(array_intersect(array_keys($items), [$accepted, $declined, $withdrawn])), 'Oldest first.');
        $this->assertArrayNotHasKey($accepted, $this->items($notNaming), 'A holder who may not see the person\'s name is not given the item.');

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
     * Every item of the queue the caller lists, by its id, in the order given.
     *
     * @param  array<string, string>  $headers  The caller's headers.
     * @return array<string, array<string, mixed>>
     */
    private function items(array $headers): array
    {
        $response = $this->callOperation('GET', '/api/v1/queues/instructorApplications/items?limit=200', headers: $headers)->assertStatus(200);
        $this->assertAnswersAsDeclared($response);
        $items = [];
        foreach ((array) $response->json('items') as $item) {
            $item = (array) $item;
            $items[(string) $item['id']] = $item;
        }

        return $items;
    }

    /**
     * The headers of a person signed in with a second factor just proven, holding a role of this test's own
     * at these levels, the queue given to that role.
     *
     * @param  array<string, Level>  $levels  Area value to level; every other area at none.
     * @return array<string, string>
     */
    private function holder(array $levels): array
    {
        $all = [];
        foreach (Area::cases() as $area) {
            $all[$area->value] = $levels[$area->value] ?? Level::None;
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Role '.$this->unknownId()->value, new AreaLevels($all), []));
        $person = $this->people->withSignIn();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($person, $role, null, ActedBy::system()));
        $made = $this->callers->signedIn($person);
        $this->app->make(SignInSessions::class)->prove($made['session'], SignInFactor::AuthenticatorCode);
        $settings = $this->app->make(QueueSettings::class);
        $queue = $settings->of($this->declaration());
        $this->assertNotInstanceOf(Refusal::class, $settings->change($queue, [...$queue->roleIds, $role->publicId()], null));

        return $made['headers'];
    }

    /**
     * The queue of instructor applications, as declared.
     */
    private function declaration(): QueueDeclaration
    {
        $queue = $this->app->make(QueueDeclarations::class)->find(QueueKey::InstructorApplications);
        $this->assertNotNull($queue);

        return $queue;
    }
}
