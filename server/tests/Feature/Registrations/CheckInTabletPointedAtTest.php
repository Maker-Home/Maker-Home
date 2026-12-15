<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\Permission;
use App\Services\Audit\MigrationWindow;
use App\Services\Hardware\PointedSessions;
use App\Services\IntegrationKeys\KeyColumns;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;

/**
 * The class a check-in tablet reaches, in the hardware's answer (docs/design.md HW-11, HW-7): `pointedAt`
 * names the class and its title in the read of a piece, in the list and in the tablet's read of its own
 * state, while it reaches the class, and is null while it is idle and for a reader; and while the migration
 * that adds the pointing is pending, every piece reads as reaching nothing and the reads still answer.
 */
final class CheckInTabletPointedAtTest extends CheckInTabletTestCase
{
    public function test_each_read_names_the_class_while_the_tablet_reaches_it_and_null_while_idle_and_for_a_reader(): void
    {
        $at = $this->classAtItsStart();
        $tablet = $this->hardwareOf();
        $idle = $this->hardwareOf();
        $reader = $this->hardwareOf(HardwareType::Reader);
        [, $admin] = $this->signedIn([Permission::AccessHardwareView, Permission::AccessHardwareReleaseView]);
        $this->point($at['event'], $tablet['hardware']->public_id, $at['teacher'])->assertStatus(200);
        $named = ['sessionId' => $at['event']->public_id, 'title' => $this->programOf($at['event'])->name];

        $this->callOperation('GET', '/api/v1/hardware/'.$tablet['hardware']->public_id, headers: $admin)->assertStatus(200)->assertJsonPath('pointedAt', $named);
        $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: $this->asHardware($tablet))->assertStatus(200)
            ->assertJsonPath('hardware.pointedAt.sessionId', $named['sessionId'])->assertJsonPath('hardware.pointedAt.title', $named['title']);
        $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: $this->asHardware($idle))->assertStatus(200)->assertJsonPath('hardware.pointedAt', null);
        $this->callOperation('GET', '/api/v1/hardware/'.$reader['hardware']->public_id, headers: $admin)->assertStatus(200)->assertJsonPath('pointedAt', null);
        $listed = array_column((array) $this->callOperation('GET', '/api/v1/hardware?type=checkInTablet&state=online', headers: $admin)->assertStatus(200)->json('items'), 'pointedAt', 'id');
        $this->assertSame($named, $listed[$tablet['hardware']->public_id] ?? 'missing');
        $this->assertArrayHasKey($idle['hardware']->public_id, $listed);
        $this->assertNull($listed[$idle['hardware']->public_id]);
        $this->release($at['event'], $tablet['hardware']->public_id, $at['teacher'])->assertStatus(204);
        $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: $this->asHardware($tablet))->assertStatus(200)->assertJsonPath('hardware.pointedAt', null);
    }

    public function test_while_the_pointing_is_pending_every_piece_reaches_nothing_and_the_reads_answer(): void
    {
        $at = $this->classAtItsStart();
        $tablet = $this->hardwareOf();
        [, $admin] = $this->signedIn([Permission::AccessHardwareView, Permission::AccessHardwareReleaseView]);
        $this->point($at['event'], $tablet['hardware']->public_id, $at['teacher'])->assertStatus(200);

        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE hardware DROP COLUMN pointed_session_id, DROP COLUMN pointed_at, DROP COLUMN pointed_by_person_id, DROP COLUMN pointed_by_integration_key_id');
            });
            $pending = new PointedSessions($this->app->make(ConnectionResolverInterface::class), $this->app->make(ClockInterface::class), new KeyColumns($this->app->make(ConnectionResolverInterface::class)));

            $this->assertNull($pending->sessionKeyReachedBy($tablet['hardware']->id), 'A tablet reaches nothing.');
            $this->assertSame([], $pending->reachedBy([$tablet['hardware']->fresh() ?? $tablet['hardware']]));
            $this->callOperation('GET', '/api/v1/hardware/'.$tablet['hardware']->public_id, headers: $admin)->assertStatus(200)->assertJsonPath('pointedAt', null);
            $this->callOperation('GET', '/api/v1/hardware?type=checkInTablet', headers: $admin)->assertStatus(200);
        } finally {
            DB::rollBack();
        }
    }
}
