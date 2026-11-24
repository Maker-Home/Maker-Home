<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Permissions\RolePermissionApart;
use App\Services\Audit\MigrationWindow;
use App\Services\Permissions\RoleService;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Events\InstructorClassActsTestCase;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * The migration that keeps a picture for whoever held `events.event.manage` by name (docs/design.md EVT-11,
 * EVT-38): a key that names it alone sets a general event's picture and a course's picture after it, and
 * running it twice gives a key, and a role that carries the old permission by name, each new one once.
 */
final class PictureTextPermissionMigrationTest extends InstructorClassActsTestCase
{
    /** The migration, by its file. */
    private const string MIGRATION = 'database/migrations/2026_11_19_710101_give_event_and_course_text_to_whoever_manages_events_by_name.php';

    public function test_a_key_that_names_managing_events_alone_sets_an_events_picture_and_a_courses_picture_after_it(): void
    {
        [$event] = $this->taughtEvent();
        $course = $this->courseOf($this->aClass());
        DB::beginTransaction();
        try {
            $key = KeysAlone::make($this->app, $this->people, [Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit]);
            $this->migrate(1);

            $this->setPicture($event, KeysAlone::headers($key))->assertStatus(200);
            $this->setCoursePicture($course, KeysAlone::headers($key))->assertStatus(200);
        } finally {
            DB::rollBack();
        }
    }

    public function test_running_it_twice_gives_each_permission_once(): void
    {
        DB::beginTransaction();
        try {
            $key = KeysAlone::make($this->app, $this->people, [Permission::EventsEventRosterView, Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit]);
            $levels = [];
            foreach (Area::cases() as $area) {
                $levels[$area->value] = Level::None;
            }
            $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Carrying '.bin2hex(random_bytes(4)), new AreaLevels($levels), []));
            // A row of a permission carried by name, as it stood when it was stored apart.
            (new RolePermissionApart)->newQuery()->create(['role_id' => $role->id, 'permission' => Permission::EventsEventManage->value]);

            $this->migrate(2);

            $this->assertSame(['events.eventRoster.view', 'events.event.cancel', 'events.event.create', 'events.event.edit', 'events.event.markPosted', 'events.event.publish', 'events.event.repeat', 'events.eventArea.view', 'events.eventChangeRequestList.view', 'events.eventPublisher.edit', 'events.eventText.edit', 'events.courseText.edit'], (new IntegrationKey)->newQuery()->whereKey($key->key->id)->sole()->permissions);
            $this->assertSame(['events.event.cancel', 'events.event.create', 'events.event.edit', 'events.event.markPosted', 'events.event.publish', 'events.event.repeat', 'events.eventArea.view', 'events.eventChangeRequestList.view', 'events.eventPublisher.edit', 'events.eventText.edit', 'events.courseText.edit'], (new RolePermissionApart)->newQuery()->where('role_id', $role->id)->orderBy('id')->pluck('permission')->all());
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Run the migration some times, inside the window the migrator opens.
     *
     * @param  int  $times  How many times.
     */
    private function migrate(int $times): void
    {
        $migration = require base_path(self::MIGRATION);
        $window = $this->app->make(MigrationWindow::class);
        for ($run = 0; $run < $times; $run++) {
            $window->during(static fn (): mixed => $migration->up());
        }
    }
}
