<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\ActorContext;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Permissions\RolePermissionApart;
use App\Services\Audit\MigrationWindow;
use App\Services\Permissions\RoleService;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use Database\Fixtures\PersonFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\IntegrationKeys\KeysAlone;
use Tests\TestCase;

/**
 * The migrations of the check-in tablet (docs/design.md EVT-9, HW-11): every integration key, and every
 * role, that carries `events.attendance.take` by name is given `events.checkIn.make` beside it, and nothing
 * else is, the key's other permissions kept in their order, and running it again changes nothing; the kept
 * answers of adding hardware, whose answer gained `pointedAt`, are forgotten, every other operation's kept;
 * and the pointing's columns are added whole and running it again changes nothing.
 */
final class CheckInPermissionMigrationTest extends TestCase
{
    /** The migration that gives the permission, by its file. */
    private const string PERMISSION_MIGRATION = 'database/migrations/2026_11_19_688101_give_checking_in_to_whoever_takes_attendance_by_name.php';

    /** The migration that adds the pointing, by its file. */
    private const string POINTING_MIGRATION = 'database/migrations/2026_11_19_687101_point_hardware_at_an_event.php';

    /** The migration that forgets the kept answers, by its file. */
    private const string ANSWERS_MIGRATION = 'database/migrations/2026_11_19_689101_forget_the_kept_answers_of_adding_hardware_before_pointing.php';

    public function test_a_key_and_a_role_that_carry_attendance_by_name_are_given_checking_in_and_nothing_else_is(): void
    {
        $this->app->make(ActorContext::class)->actAs(FakeActorContext::person());
        DB::beginTransaction();
        try {
            $people = $this->app->make(PersonFixture::class);
            $taking = KeysAlone::make($this->app, $people, [Permission::EventsEventRosterView, Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit]);
            $other = KeysAlone::make($this->app, $people, [Permission::EventsEventRosterView]);
            $roles = $this->app->make(RoleService::class);
            $levels = [];
            foreach (Area::cases() as $area) {
                $levels[$area->value] = Level::None;
            }
            $carrying = $roles->create(new RoleDefinition('Carrying '.bin2hex(random_bytes(4)), new AreaLevels($levels), []));
            $plain = $roles->create(new RoleDefinition('Plain '.bin2hex(random_bytes(4)), new AreaLevels($levels), []));
            // A row of a permission carried by name, as it stood when it was stored apart.
            (new RolePermissionApart)->newQuery()->create(['role_id' => $carrying->id, 'permission' => Permission::EventsAttendanceTake->value]);
            $migration = require base_path(self::PERMISSION_MIGRATION);
            $window = $this->app->make(MigrationWindow::class);

            $window->during(static fn (): mixed => $migration->up());
            $window->during(static fn (): mixed => $migration->up());

            $this->assertSame(['events.eventRoster.view', 'events.event.submitAttendance', 'events.eventAttendance.edit', 'events.eventCheckIn.delete', 'events.eventCheckIn.edit', 'events.checkInSignatureRequest.create', 'events.checkInTablet.create', 'events.checkInTablet.delete', 'events.checkInTablet.view', 'events.eventCheckIn.create', 'events.eventRegistrationSearch.view'], (new IntegrationKey)->newQuery()->whereKey($taking->key->id)->sole()->permissions);
            $this->assertSame(['events.eventRoster.view'], (new IntegrationKey)->newQuery()->whereKey($other->key->id)->sole()->permissions);
            $this->assertSame(['events.event.submitAttendance', 'events.eventAttendance.edit', 'events.eventCheckIn.delete', 'events.eventCheckIn.edit', 'events.checkInSignatureRequest.create', 'events.checkInTablet.create', 'events.checkInTablet.delete', 'events.checkInTablet.view', 'events.eventCheckIn.create', 'events.eventRegistrationSearch.view'], (new RolePermissionApart)->newQuery()->where('role_id', $carrying->id)->orderBy('id')->pluck('permission')->all());
            $this->assertSame([], (new RolePermissionApart)->newQuery()->where('role_id', $plain->id)->pluck('permission')->all());
        } finally {
            DB::rollBack();
        }
    }

    public function test_the_kept_answers_of_adding_hardware_are_removed_and_the_rest_kept(): void
    {
        $tag = bin2hex(random_bytes(6));
        $now = now()->toDateTimeString();
        DB::beginTransaction();
        try {
            $migration = require base_path(self::ANSWERS_MIGRATION);
            $this->app->make(MigrationWindow::class)->during(static function () use ($migration, $tag, $now): void {
                // The kept answers are written as the working store keeps them, inside the window the migrator opens.
                foreach (['addHardware', 'createArea', 'checkInRegistration'] as $operation) {
                    DB::table('idempotency_keys')->insert(['caller' => 'person:'.$tag, 'operation_id' => $operation, 'key' => "kept-{$operation}-{$tag}", 'request_fingerprint' => str_repeat('d', 64), 'status' => 201, 'body' => '{}', 'created_at' => $now]);
                }
                $migration->up();
            });

            $this->assertSame(['checkInRegistration', 'createArea'], DB::table('idempotency_keys')->where('caller', 'person:'.$tag)->orderBy('operation_id')->pluck('operation_id')->all());
        } finally {
            DB::rollBack();
        }
    }

    public function test_the_pointing_is_added_whole_and_running_again_changes_nothing(): void
    {
        DB::beginTransaction();
        try {
            $migration = require base_path(self::POINTING_MIGRATION);
            $window = $this->app->make(MigrationWindow::class);
            $window->during(static function () use ($migration): void {
                DB::statement('ALTER TABLE hardware DROP COLUMN pointed_event_id, DROP COLUMN pointed_at, DROP COLUMN pointed_by_person_id, DROP COLUMN pointed_by_integration_key_id');
                $migration->up();
                $migration->up();
            });

            $columns = DB::table('information_schema.columns')->whereRaw('table_schema = current_schema()')->where('table_name', 'hardware')->where('column_name', 'like', 'pointed%')->orderBy('column_name')->pluck('column_name')->all();
            $this->assertSame(['pointed_at', 'pointed_by_integration_key_id', 'pointed_by_person_id', 'pointed_event_id'], $columns);
            $checks = DB::table('pg_constraint')->whereIn('conname', ['hardware_one_pointed_by', 'hardware_pointed_whole'])->count();
            $this->assertSame(2, $checks);
        } finally {
            DB::rollBack();
        }
    }
}
