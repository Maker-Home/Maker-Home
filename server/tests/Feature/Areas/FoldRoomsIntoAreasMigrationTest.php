<?php

declare(strict_types=1);

namespace Tests\Feature\Areas;

use App\Enums\Catalogue\Area as CatalogueArea;
use App\Enums\Catalogue\Level;
use App\Enums\Events\EventPlaceType;
use App\Models\Areas\Area;
use App\Models\Events\Event;
use App\Models\Permissions\Role;
use App\Services\Areas\Areas;
use App\Services\Audit\AuditedConnection;
use App\Services\Audit\MigrationWindow;
use App\Services\Permissions\RoleService;
use App\Support\Events\EventPlaceInput;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use Carbon\CarbonImmutable;
use Database\Fixtures\AreaFixture;
use Database\Fixtures\EventFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Events\SetUpForEvents;

/**
 * The migration that folds rooms into areas (docs/design.md D305, EVT-25): the tables are put back as they
 * were, inside a transaction that is rolled back, filled as a site would be, and the migration is run on
 * them. A room whose name, without case and outer spaces, is that of exactly one area that is not retired
 * has its events held in that area; a room that matches none, or two, becomes a new area at the top with
 * its name; a retired room becomes a retired area. The place's type room becomes area, the permissions of
 * rooms are taken from keys and roles, the table rooms is dropped and the kept answers of the operations
 * whose shape changed are forgotten. Each area made and each event moved goes through the audit path, as
 * the migration's doing.
 */
final class FoldRoomsIntoAreasMigrationTest extends AreasTestCase
{
    public function test_each_room_and_its_events_come_across_as_the_design_says(): void
    {
        $key = $this->makeKey($this->admin([CatalogueArea::System->value => Level::Manage, CatalogueArea::Events->value => Level::Manage])['headers'], ['events.course.view']);
        $levels = [];
        foreach (CatalogueArea::cases() as $area) {
            $levels[$area->value] = $area === CatalogueArea::Events ? Level::Manage : Level::None;
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('Folded '.$this->ids->next()->value, new AreaLevels($levels), []));
        $this->assertInstanceOf(Role::class, $role);
        $areas = $this->app->make(AreaFixture::class);
        $tail = $this->ids->next()->value;
        $shop = $areas->area('Shop '.$tail);
        $twinOne = $this->app->make(Areas::class)->create('Twin '.$tail, null, null);
        $twinTwo = $this->app->make(Areas::class)->create('Twin '.$tail, null, null);
        $this->assertInstanceOf(Area::class, $twinOne);
        $this->assertInstanceOf(Area::class, $twinTwo);
        $ground = $this->app->make(SetUpForEvents::class);
        $fixture = $this->app->make(EventFixture::class);
        $category = $ground->category();
        $events = [];
        foreach (['match', 'none', 'two', 'retired'] as $index => $case) {
            $events[$case] = $fixture->event('Folded '.$case, [$category], new EventPlaceInput(EventPlaceType::Elsewhere, words: 'Somewhere'), CarbonImmutable::now()->addDays(3 + $index)->toDateTimeImmutable(), publish: false);
        }
        $window = $this->app->make(MigrationWindow::class);
        $now = CarbonImmutable::now();
        $marker = 'fold-'.$this->ids->next()->value;
        $names = ['match' => '  '.mb_strtoupper($shop->name).' ', 'none' => 'Hall '.$tail, 'two' => 'twin '.$tail, 'retired' => 'Unit '.$tail];
        $rooms = [];

        DB::beginTransaction();
        try {
            $window->during(function () use ($now, $key, $role, $marker, $names, $events, &$rooms): void {
                $this->putBackTheRooms();
                foreach ($names as $case => $name) {
                    $rooms[$case] = (int) DB::table('rooms')->insertGetId(['public_id' => $this->ids->next()->value, 'name' => $name, 'retired_at' => $case === 'retired' ? $now->subDay() : null, 'created_at' => $now, 'updated_at' => $now]);
                    DB::table('events')->where('id', $events[$case]->id)->update(['place_type' => 'room', 'room_id' => $rooms[$case], 'place_words' => null]);
                }
                DB::table('role_permissions_apart')->insert(['public_id' => $this->ids->next()->value, 'role_id' => $role->id, 'permission' => 'events.room.manage', 'created_at' => $now, 'updated_at' => $now]);
                DB::table('integration_keys')->where('public_id', $key['id'])->update(['permissions' => json_encode(['events.course.view', 'events.room.view'])]);
                foreach (['createRoom', 'createEvent', 'createPerson'] as $operation) {
                    DB::table('idempotency_keys')->insert(['caller' => 'test', 'operation_id' => $operation, 'key' => $marker, 'request_fingerprint' => 'x', 'status' => 201, 'body' => '{}', 'created_at' => $now]);
                }
                (require database_path('migrations/2026_11_18_040101_fold_rooms_into_areas.php'))->up();
            });

            $areaOf = fn (string $case): Area => $this->stored(Area::class)->whereKey($this->stored(Event::class)->whereKey($events[$case]->id)->sole()->area_id)->sole();
            $this->assertSame($shop->id, $areaOf('match')->public_id, 'A room whose name is that of one area in use, without case and outer spaces, is held in that area.');
            $made = $areaOf('none');
            $this->assertSame([$names['none'], null, null, null], [$made->name, $made->parent_id, $made->ownAddress(), $made->retired_at], 'A room that matches no area becomes an area at the top, with no address.');
            $this->assertNotContains($areaOf('two')->public_id, [$twinOne->public_id, $twinTwo->public_id], 'A room that matches two areas becomes an area of its own.');
            $this->assertSame('twin '.$tail, $areaOf('two')->name, 'The new area takes the room\'s name as it was.');
            $this->assertSame([$names['retired'], true], [$areaOf('retired')->name, $areaOf('retired')->retired_at !== null], 'A retired room becomes a retired area.');
            foreach (array_keys($names) as $case) {
                $this->assertSame(EventPlaceType::Area, $this->stored(Event::class)->whereKey($events[$case]->id)->sole()->place_type, $case);
            }
            $this->assertSame([], DB::table('role_permissions_apart')->where('role_id', $role->id)->pluck('permission')->all());
            $this->assertSame(['events.course.view'], json_decode((string) DB::table('integration_keys')->where('public_id', $key['id'])->value('permissions'), true));
            $this->assertSame(['createPerson'], DB::table('idempotency_keys')->where('key', $marker)->pluck('operation_id')->all());
            $this->assertFalse(Schema::hasTable('rooms'));
            $this->assertFalse(Schema::hasColumn('events', 'room_id'));

            $connection = DB::connection();
            $this->assertInstanceOf(AuditedConnection::class, $connection);
            $types = [];
            foreach ($connection->heldAuditEntries() as $entry) {
                if ($entry->actor->cause === 'migration:roomsIntoAreas') {
                    $types[$entry->recordType][$entry->action->value] = true;
                }
            }
            $this->assertArrayHasKey('created', $types['area'] ?? []);
            $this->assertArrayHasKey('updated', $types['event'] ?? []);
            $this->assertArrayHasKey('updated', $types['integrationKey'] ?? []);
            $this->assertArrayHasKey('deleted', $types['rolePermissionApart'] ?? []);
        } finally {
            DB::rollBack();
        }
        $this->assertTrue(Schema::hasColumn('events', 'area_id'));
    }

    /**
     * Put the tables back as they stood before the migration: the rooms, an event's room in place of its
     * area, and the check of a place that names a room. An event other tests left in an area is put
     * elsewhere, since the rooms it stood in before are not known.
     */
    private function putBackTheRooms(): void
    {
        DB::statement('ALTER TABLE events DROP CONSTRAINT events_place_whole');
        DB::table('events')->where('place_type', 'area')->update(['place_type' => 'elsewhere', 'area_id' => null, 'place_words' => 'Somewhere']);
        DB::statement('ALTER TABLE events DROP COLUMN area_id');
        DB::statement('CREATE TABLE rooms (id bigserial PRIMARY KEY, public_id text NOT NULL UNIQUE, name text NOT NULL, retired_at timestamptz(6), created_at timestamptz(6), updated_at timestamptz(6))');
        DB::statement('CREATE INDEX rooms_name_id_index ON rooms (name, id)');
        DB::statement('ALTER TABLE events ADD COLUMN room_id bigint, ADD CONSTRAINT events_room_id_foreign FOREIGN KEY (room_id) REFERENCES rooms (id)');
        DB::statement('CREATE INDEX events_room_id_index ON events (room_id)');
        DB::statement("ALTER TABLE events ADD CONSTRAINT events_place_whole CHECK ((place_type IS NULL AND room_id IS NULL AND online_link IS NULL AND place_words IS NULL) OR (place_type = 'room' AND room_id IS NOT NULL AND online_link IS NULL AND place_words IS NULL) OR (place_type = 'online' AND room_id IS NULL AND online_link IS NOT NULL AND place_words IS NULL) OR (place_type = 'elsewhere' AND room_id IS NULL AND online_link IS NULL AND place_words IS NOT NULL))");
    }
}
