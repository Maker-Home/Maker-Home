<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\Permission;
use App\Models\Sessions\Session;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\Sessions\SessionSettings;
use Illuminate\Support\Facades\DB;

/**
 * What a check-in tablet reads of its class in its own read of itself (docs/design.md HW-11, EVT-9), the
 * clock stopped: while it reaches the class, `pointedAt` also gives the session's start and end and when
 * check-in opens and closes, a private class's included; once the window closes it reads idle; and no
 * other caller is given them: not a person who sees hardware, not another tablet's own read, which names
 * its own class alone, and not another key that sees hardware.
 */
final class CheckInTabletOwnReadTest extends CheckInTabletTestCase
{
    public function test_the_tablets_own_read_gives_its_class_times_and_check_in_window_inside_the_window_alone(): void
    {
        [$mine, $theirs] = $this->classesAtTheirStart(2);
        $tablet = $this->hardwareOf();
        $other = $this->hardwareOf();
        $this->point($mine['event'], $tablet['hardware']->public_id, $mine['teacher'])->assertStatus(200);
        $this->point($theirs['event'], $other['hardware']->public_id, $theirs['teacher'])->assertStatus(200);
        $session = $this->stored(Session::class)->whereKey($mine['event']->id)->sole();
        $closes = $session->ends_at->addSeconds($session->access_ends_after_seconds);

        $read = $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: $this->asHardware($tablet))->assertStatus(200);
        $pointed = (array) $read->json('hardware.pointedAt');
        $this->assertSame(['sessionId', 'title', 'startsAt', 'endsAt', 'checkIn'], array_keys($pointed));
        $this->assertSame($mine['event']->public_id, $pointed['sessionId']);
        $this->assertSame($session->starts_at->getTimestamp(), strtotime((string) $pointed['startsAt']));
        $this->assertSame($session->ends_at->getTimestamp(), strtotime((string) $pointed['endsAt']));
        $this->assertSame($session->starts_at->subMinutes(SessionSettings::DEFAULT_EARLY_CHECK_IN_MINUTES)->getTimestamp(), strtotime((string) $pointed['checkIn']['opensAt']));
        $this->assertSame($closes->getTimestamp(), strtotime((string) $pointed['checkIn']['closesAt']));
        $this->assertSame($theirs['event']->public_id, $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: $this->asHardware($other))->assertStatus(200)->json('hardware.pointedAt.sessionId'));

        $this->travelTo($closes);
        $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: $this->asHardware($tablet))->assertStatus(200)->assertJsonPath('hardware.pointedAt', null);
    }

    public function test_a_tablet_pointed_at_a_private_class_reads_its_times(): void
    {
        $at = $this->classAtItsStart();
        $tablet = $this->hardwareOf();
        $this->point($at['event'], $tablet['hardware']->public_id, $at['teacher'])->assertStatus(200);
        $session = $this->stored(Session::class)->whereKey($at['event']->id)->firstOrFail();
        DB::transaction(static function () use ($session): void {
            $session->forceFill(['private' => true, 'published_at' => null]);
            $session->save();
        });

        $read = $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: $this->asHardware($tablet))->assertStatus(200)
            ->assertJsonPath('hardware.pointedAt.sessionId', $at['event']->public_id);
        $this->assertSame($session->starts_at->getTimestamp(), strtotime((string) $read->json('hardware.pointedAt.startsAt')));
        $this->assertNotNull($read->json('hardware.pointedAt.checkIn.opensAt'));
    }

    public function test_a_person_and_another_key_who_see_hardware_are_given_the_class_by_id_and_title_alone(): void
    {
        $at = $this->classAtItsStart();
        $tablet = $this->hardwareOf();
        $reader = $this->hardwareOf(HardwareType::Reader);
        $this->point($at['event'], $tablet['hardware']->public_id, $at['teacher'])->assertStatus(200);
        [, $admin] = $this->signedIn([Permission::AccessHardwareView, Permission::AccessHardwareReleaseView]);
        $maker = $this->people->person();
        $this->grantPermissionsTo($maker, [Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::AccessHardwareView, Permission::AccessHardwareReleaseView]);
        $made = DB::transaction(fn (): MadeKey => $this->app->make(IntegrationKeyService::class)->make('Hardware key '.$this->unknownId()->value, [Permission::AccessHardwareView, Permission::AccessHardwareReleaseView], null, null, $maker->publicId()));
        $named = ['sessionId' => $at['event']->public_id, 'title' => $this->programOf($at['event'])->name];

        $this->callOperation('GET', '/api/v1/hardware/'.$tablet['hardware']->public_id, headers: $admin)->assertStatus(200)->assertJsonPath('pointedAt', $named);
        $this->callOperation('GET', '/api/v1/hardware/'.$tablet['hardware']->public_id, headers: ['MH-Integration-Key' => $made->text->text()])->assertStatus(200)->assertJsonPath('pointedAt', $named);
        $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: ['MH-Integration-Key' => $made->text->text()])->assertStatus(200)->assertJsonPath('hardware', null);
        $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: $this->asHardware($reader))->assertStatus(200)->assertJsonPath('hardware.pointedAt', null);
    }
}
