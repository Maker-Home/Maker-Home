<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\Permission;
use App\Enums\Events\EventPlaceType;
use App\Models\Events\Event;
use App\Services\Events\EventBook;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\Events\EventPlaceInput;
use App\Support\Events\EventSchedule;
use App\Support\Events\EventsSettings;
use App\Support\Events\MeetingInput;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;

/**
 * What a check-in tablet reads of its class in its own read of itself (docs/design.md HW-11, EVT-9), the
 * clock stopped: while it reaches the class, `pointedAt` also gives the class's meetings and when check-in
 * opens and closes at the one on now or next, a private class's included; of two meetings close together
 * it names the one whose check-in is open, the later where both are; once the window closes it reads
 * idle; and no other caller is given them: not a person who sees hardware, not another tablet's own read,
 * which names its own class alone, and not another key that sees hardware.
 */
final class CheckInTabletOwnReadTest extends CheckInTabletTestCase
{
    public function test_the_tablets_own_read_gives_its_class_meetings_and_check_in_window_inside_the_window_alone(): void
    {
        [$mine, $theirs] = $this->classesAtTheirStart(2);
        $tablet = $this->hardwareOf();
        $other = $this->hardwareOf();
        $this->point($mine['event'], $tablet['hardware']->public_id, $mine['teacher'])->assertStatus(200);
        $this->point($theirs['event'], $other['hardware']->public_id, $theirs['teacher'])->assertStatus(200);
        $meeting = $this->meetings($mine['event'])[0];
        $closes = $meeting->ends_at->addSeconds((int) $this->stored(Event::class)->whereKey($mine['event']->id)->value('access_ends_after_seconds'));

        $read = $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: $this->asHardware($tablet))->assertStatus(200);
        $pointed = (array) $read->json('hardware.pointedAt');
        $this->assertSame(['eventId', 'title', 'meetings', 'checkIn'], array_keys($pointed));
        $this->assertSame($mine['event']->public_id, $pointed['eventId']);
        $this->assertSame([$meeting->public_id], array_column((array) $pointed['meetings'], 'id'), 'The meetings are its own class\'s alone.');
        $this->assertSame(['id', 'etag', 'startsAt', 'endsAt', 'day'], array_keys((array) $pointed['meetings'][0]), 'A meeting carries no count.');
        $this->assertSame($meeting->public_id, $pointed['checkIn']['meetingId']);
        $this->assertSame($meeting->starts_at->subMinutes(EventsSettings::DEFAULT_EARLY_CHECK_IN_MINUTES)->getTimestamp(), strtotime((string) $pointed['checkIn']['opensAt']));
        $this->assertSame($closes->getTimestamp(), strtotime((string) $pointed['checkIn']['closesAt']));
        $this->assertSame($theirs['event']->public_id, $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: $this->asHardware($other))->assertStatus(200)->json('hardware.pointedAt.eventId'));

        $this->travelTo($closes);
        $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: $this->asHardware($tablet))->assertStatus(200)->assertJsonPath('hardware.pointedAt', null);
    }

    public function test_of_two_meetings_close_together_the_tablet_names_the_one_whose_check_in_is_open_the_later_where_both_are(): void
    {
        $at = $this->classAtItsStart();
        $tablet = $this->hardwareOf();
        $this->point($at['event'], $tablet['hardware']->public_id, $at['teacher'])->assertStatus(200);
        $first = $this->meetings($at['event'])[0];
        $afterEnd = (int) $this->stored(Event::class)->whereKey($at['event']->id)->value('access_ends_after_seconds');
        $this->assertGreaterThan(0, $afterEnd);
        $laterStart = $first->ends_at->addMinute()->toDateTimeImmutable();
        $event = $this->stored(Event::class)->whereKey($at['event']->id)->firstOrFail();
        $this->assertInstanceOf(Event::class, DB::transaction(fn (): Event|Refusal => $this->app->make(EventBook::class)->schedule($event, new EventSchedule([
            new MeetingInput($first->public_id, $first->starts_at->toDateTimeImmutable(), $first->ends_at->toDateTimeImmutable()),
            new MeetingInput(null, $laterStart, $laterStart->modify('+2 hours')),
        ], new EventPlaceInput(EventPlaceType::Area, areaId: $this->ground->area()->id), 'A second meeting.'), true)));
        $later = $this->meetings($at['event'])[1];
        $this->assertLessThan($first->ends_at->getTimestamp(), $later->starts_at->subMinutes(EventsSettings::DEFAULT_EARLY_CHECK_IN_MINUTES)->getTimestamp(), 'The later meeting\'s check-in opens before the first ends.');
        $named = fn (): mixed => $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: $this->asHardware($tablet))->assertStatus(200)->json('hardware.pointedAt.checkIn.meetingId');

        $this->assertSame($first->public_id, $named(), 'At the first meeting\'s start only its check-in is open.');
        $this->travelTo($first->ends_at);
        $this->assertSame($later->public_id, $named(), 'Both are open: the later is named.');
        $this->travelTo($first->ends_at->addSeconds($afterEnd));
        $this->assertSame($later->public_id, $named(), 'The first has closed.');
    }

    public function test_a_tablet_pointed_at_a_private_class_reads_its_meetings(): void
    {
        $at = $this->classAtItsStart();
        $tablet = $this->hardwareOf();
        $this->point($at['event'], $tablet['hardware']->public_id, $at['teacher'])->assertStatus(200);
        $event = $this->stored(Event::class)->whereKey($at['event']->id)->firstOrFail();
        DB::transaction(static function () use ($event): void {
            $event->forceFill(['private' => true, 'published_at' => null]);
            $event->save();
        });

        $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: $this->asHardware($tablet))->assertStatus(200)
            ->assertJsonPath('hardware.pointedAt.eventId', $at['event']->public_id)
            ->assertJsonPath('hardware.pointedAt.meetings.0.id', $at['meetingId'])
            ->assertJsonPath('hardware.pointedAt.checkIn.meetingId', $at['meetingId']);
    }

    public function test_a_person_and_another_key_who_see_hardware_are_given_the_class_by_id_and_title_alone(): void
    {
        $at = $this->classAtItsStart();
        $tablet = $this->hardwareOf();
        $reader = $this->hardwareOf(HardwareType::Reader);
        $this->point($at['event'], $tablet['hardware']->public_id, $at['teacher'])->assertStatus(200);
        [, $admin] = $this->signedIn([Permission::AccessHardwareView, Permission::AccessHardwareReleaseView]);
        $maker = $this->people->person();
        $this->give($maker, [Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::AccessHardwareView, Permission::AccessHardwareReleaseView]);
        $made = DB::transaction(fn (): MadeKey => $this->app->make(IntegrationKeyService::class)->make('Hardware key '.$this->unknownId()->value, [Permission::AccessHardwareView, Permission::AccessHardwareReleaseView], null, null, $maker->publicId()));
        $named = ['eventId' => $at['event']->public_id, 'title' => $at['event']->title];

        $this->callOperation('GET', '/api/v1/hardware/'.$tablet['hardware']->public_id, headers: $admin)->assertStatus(200)->assertJsonPath('pointedAt', $named);
        $this->callOperation('GET', '/api/v1/hardware/'.$tablet['hardware']->public_id, headers: ['MH-Integration-Key' => $made->text->text()])->assertStatus(200)->assertJsonPath('pointedAt', $named);
        $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: ['MH-Integration-Key' => $made->text->text()])->assertStatus(200)->assertJsonPath('hardware', null);
        $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: $this->asHardware($reader))->assertStatus(200)->assertJsonPath('hardware.pointedAt', null);
    }
}
