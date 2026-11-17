<?php

/*
 * Rooms are folded into areas (docs/design.md D305, EVT-25, EVT-29, R396, R397). An event is held in an
 * area, the one record for a place of the organization, and a room is no record of its own.
 *
 * events gains area_id, the area an event is held in, null for a place that is no area, referring to its
 * area and acting on nothing. The place's type room becomes area. Every room is moved as it stands, and
 * nothing asks anyone's judgment:
 * - where exactly one area that is not retired, among the areas there were before this change, has the
 *   room's name, compared without case and outer spaces, the room's events are held in that area;
 * - otherwise an area is made with the room's name, inside no other area, with no address, in service,
 *   and retired at the moment the room was where the room was retired, and the room's events are held in
 *   it.
 * Each area made, and each event moved, is written through its own audit path, as the system's doing. The
 * old facts are read first and room_id dropped, so each event is then written in its new shape. The two
 * permissions of rooms are taken from every key, and from every role that carries one apart. The table
 * rooms is dropped last, with its index, and the answers kept for a repeat of the operations whose shape
 * changed are forgotten.
 *
 * Like every column of a record table, area_id has no default (R51).
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Models\Areas\Area;
use App\Models\Events\Event;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Permissions\RolePermissionApart;
use App\Support\Audit\Actor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:roomsIntoAreas';

    /** The columns of an area's own address. */
    private const array ADDRESS_COLUMNS = ['address_line_1', 'address_line_2', 'address_line_3', 'address_city', 'address_region', 'address_postal_code', 'address_country'];

    /** The two permissions of rooms. */
    private const array PERMISSIONS = ['events.room.view', 'events.room.manage'];

    /** The operations whose kept answers hold the shape of before. */
    private const array KEPT_ANSWERS = ['createRoom', 'createEvent', 'publishEvent', 'cancelEvent', 'repeatEvent'];

    /**
     * Add the area of an event, move every room and its events, then drop the rooms.
     */
    public function up(): void
    {
        $rooms = array_values(DB::table('rooms')->orderBy('id')->get(['id', 'name', 'retired_at'])->all());
        $eventsOfRooms = DB::table('events')->whereNotNull('room_id')->orderBy('id')->pluck('room_id', 'id')->all();
        $areasInUse = array_values(DB::table('areas')->whereNull('retired_at')->orderBy('id')->get(['id', 'name'])->all());

        DB::statement('ALTER TABLE events DROP CONSTRAINT events_place_whole');
        Schema::table('events', function (Blueprint $table): void {
            $table->foreignId('area_id')->nullable()->constrained('areas');
            $table->index('area_id');
            $table->dropForeign(['room_id']);
            $table->dropIndex(['room_id']);
            $table->dropColumn('room_id');
        });
        DB::table('events')->where('place_type', 'room')->update(['place_type' => 'area']);

        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, function () use ($rooms, $eventsOfRooms, $areasInUse): void {
            $areaOfRoom = $this->roomsAsAreas($rooms, $areasInUse);
            foreach ($eventsOfRooms as $key => $room) {
                $event = (new Event)->newQuery()->whereKey((int) $key)->sole();
                $event->area_id = $areaOfRoom[(int) $room];
                $event->save();
            }
            $this->permissions();
        });

        DB::statement("ALTER TABLE events ADD CONSTRAINT events_place_whole CHECK ((place_type IS NULL AND area_id IS NULL AND online_link IS NULL AND place_words IS NULL) OR (place_type = 'area' AND area_id IS NOT NULL AND online_link IS NULL AND place_words IS NULL) OR (place_type = 'online' AND area_id IS NULL AND online_link IS NOT NULL AND place_words IS NULL) OR (place_type = 'elsewhere' AND area_id IS NULL AND online_link IS NULL AND place_words IS NOT NULL))");
        Schema::drop('rooms');
        DB::table('idempotency_keys')->whereIn('operation_id', self::KEPT_ANSWERS)->delete();
    }

    /**
     * The area of each room: the one area in use of the same name, or one made for it.
     *
     * @param  list<object>  $rooms  The rooms' rows.
     * @param  list<object>  $areasInUse  The rows of the areas not retired, as they stood before this change.
     * @return array<int, int> The row key of each room's area, by the room's row key.
     */
    private function roomsAsAreas(array $rooms, array $areasInUse): array
    {
        $byName = [];
        foreach ($areasInUse as $area) {
            /** @var object{id: int|string, name: string} $area */
            $byName[self::compared($area->name)][] = (int) $area->id;
        }
        $areaOfRoom = [];
        foreach ($rooms as $room) {
            /** @var object{id: int|string, name: string, retired_at: ?string} $room */
            $same = $byName[self::compared($room->name)] ?? [];
            if (count($same) === 1) {
                $areaOfRoom[(int) $room->id] = $same[0];

                continue;
            }
            $area = new Area([
                'name' => $room->name,
                'parent_id' => null,
                ...array_fill_keys(self::ADDRESS_COLUMNS, null),
                'out_of_service_reason' => null,
                'out_of_service_since' => null,
                'out_of_service_by_person_id' => null,
                'retired_at' => $room->retired_at,
            ]);
            $area->save();
            $areaOfRoom[(int) $room->id] = $area->id;
        }

        return $areaOfRoom;
    }

    /**
     * A name as two names are compared: without case and outer spaces.
     *
     * @param  string  $name  The name.
     */
    private static function compared(string $name): string
    {
        return mb_strtolower(trim($name));
    }

    /**
     * Take the permissions of rooms from every key, and from every role that carries one apart.
     */
    private function permissions(): void
    {
        foreach ((new IntegrationKey)->newQuery()->orderBy('id')->get() as $key) {
            if (array_intersect($key->permissions, self::PERMISSIONS) === []) {
                continue;
            }
            $key->permissions = array_values(array_diff($key->permissions, self::PERMISSIONS));
            $key->save();
        }
        foreach ((new RolePermissionApart)->newQuery()->whereIn('permission', self::PERMISSIONS)->orderBy('id')->get() as $apart) {
            $apart->delete();
        }
    }
};
