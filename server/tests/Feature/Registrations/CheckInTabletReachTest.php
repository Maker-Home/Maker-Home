<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Console\Commands\Test\FrontendCredentials;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Enums\Registrations\SignatureRequestStatus;
use App\Models\Events\Event;
use App\Models\Registrations\EventCheckIn;
use App\Models\Registrations\SignatureRequest;
use App\Services\Registrations\ClassPasses;
use App\Services\Registrations\SignatureRequests;
use App\Support\Access\AccessWords;
use App\Support\Api\Caller;
use Database\Fixtures\FrontendFixture;
use Tests\ApiTestCase;

/**
 * What a check-in tablet's key reaches (docs/design.md HW-11, HW-2, EVT-9, EVT-35, AGR-5, PRM-12), the clock
 * stopped: pointed at a class, it checks a person in there by a scanned pass and by a registration found by
 * a typed name, and makes an agreement request in its own name that reads open while it reaches the class; it
 * is refused what takes attendance or lists the roster; at another class, before it is pointed, once it is
 * released, once the class's window has closed and at a canceled class it reaches nothing, refused naming the
 * permission, and at the window's last second it still reaches the class; it makes no agreement
 * request at another class's check-in, once released or once the window has closed; and a browser that
 * is the tablet, through a frontend, reaches the class as the key alone does.
 */
final class CheckInTabletReachTest extends CheckInTabletTestCase
{
    public function test_a_pointed_tablet_checks_in_by_a_pass_and_by_a_name_found_and_makes_a_agreement_request_in_its_name(): void
    {
        $at = $this->classAtItsStart();
        $tablet = $this->hardwareOf();
        $this->point($at['event'], $tablet['hardware']->public_id, $at['teacher'])->assertStatus(200)->assertJsonPath('pointedHere', true);
        [$byName, $byPass] = $at['registrations'];
        $as = $this->asHardware($tablet);

        $found = $this->search($at['event'], $this->tailOf($at['people'][0]), $as)->assertStatus(200);
        $this->assertSame([['registrationId' => $byName->public_id, 'name' => AccessWords::shortName($at['people'][0]->display_name)]], ApiTestCase::withoutTags($found->json('items')), 'The match holds its id and the name shortened, and nothing else.');
        $arrived = $this->checkIn($at['event'], $byName, $this->meetings($at['event'])[0], $as)->assertStatus(201)->assertJsonPath('checkedInAt', null);
        $pass = $this->app->make(ClassPasses::class)->issue($byPass)->text();
        $this->callOperation('POST', '/api/v1/events/'.$at['event']->public_id.'/checkIns', ['credential' => $pass, 'meetingId' => $at['meetingId']], $this->asHardware($tablet))
            ->assertStatus(201)->assertJsonPath('eventRegistrationId', $byPass->public_id)->assertJsonPath('credentialType', 'classPass');
        $made = $this->press((string) $arrived->json('id'), $this->asHardware($tablet))->assertStatus(201)->assertJsonPath('status', 'open');

        $this->assertNotNull($made->json('secret'), 'The code\'s secret is answered this once.');
        $stored = $this->stored(SignatureRequest::class)->where('public_id', (string) $made->json('id'))->sole();
        $this->assertSame([null, $this->keyOf($tablet)->id], [$stored->made_by_person_id, $stored->made_by_integration_key_id], 'The request records the tablet\'s key as its maker.');
        $this->release($at['event'], $tablet['hardware']->public_id, $at['teacher'])->assertStatus(204);
        $this->assertSame([$stored->id => SignatureRequestStatus::Ended], $this->app->make(SignatureRequests::class)->statusesOf([$stored]), 'A tablet released lets nobody sign through its request.');
    }

    public function test_the_tablets_key_is_refused_what_takes_attendance_or_lists_the_roster(): void
    {
        $at = $this->classAtItsStart();
        $tablet = $this->hardwareOf();
        $this->point($at['event'], $tablet['hardware']->public_id, $at['teacher'])->assertStatus(200);
        $checkInId = (string) $this->checkIn($at['event'], $at['registrations'][0], $this->meetings($at['event'])[0], $at['teacher'])->assertStatus(201)->json('id');
        $as = $this->asHardware($tablet);
        $eventPath = '/api/v1/events/'.$at['event']->public_id;

        foreach ([
            ['POST', $eventPath.'/submitAttendance', []],
            ['PATCH', '/api/v1/eventCheckIns/'.$checkInId, ['late' => true]],
            ['DELETE', '/api/v1/eventCheckIns/'.$checkInId, null],
            ['GET', $eventPath.'/checkIns', null],
            ['GET', $eventPath.'/registrations', null],
        ] as [$method, $path, $body]) {
            $this->answered($this->callOperation($method, $path, $body, $as), 403, "{$method} {$path}")->assertJsonPath('error.code', 'permissionMissing');
        }
        $this->assertSame(1, $this->stored(EventCheckIn::class)->where('public_id', $checkInId)->count(), 'The check-in stands.');
        $caller = new Caller(CredentialType::IntegrationKey, integrationKeyId: $this->keyOf($tablet)->publicId());
        $this->assertNotTrue($this->app->make(PermissionAnswer::class)->holdsForEveryRecord($caller, Permission::EventsEventCheckInCreate), 'A path that names no class gives it nothing.');
    }

    public function test_it_reaches_nothing_at_another_class_before_pointing_after_release_and_at_a_canceled_class(): void
    {
        [$at, $second] = $this->classesAtTheirStart(2);
        $other = $second['event'];
        $tablet = $this->hardwareOf();
        $name = $this->tailOf($at['people'][0]);
        $as = $this->asHardware($tablet);

        $this->search($at['event'], $name, $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->point($at['event'], $tablet['hardware']->public_id, $at['teacher'])->assertStatus(200);
        $this->search($at['event'], $name, $as)->assertStatus(200);
        $this->search($other, $name, $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->checkIn($other, $second['registrations'][0], $this->meetings($other)[0], $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->release($at['event'], $tablet['hardware']->public_id, $at['teacher'])->assertStatus(204);
        $this->search($at['event'], $name, $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->checkIn($at['event'], $at['registrations'][1], $this->meetings($at['event'])[0], $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->point($at['event'], $tablet['hardware']->public_id, $at['teacher'])->assertStatus(200);
        $this->cancelClass($at['event']);
        $this->search($at['event'], $name, $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_it_reaches_the_class_up_to_the_last_second_of_its_window_and_nothing_after(): void
    {
        $at = $this->classAtItsStart();
        $tablet = $this->hardwareOf();
        $this->point($at['event'], $tablet['hardware']->public_id, $at['teacher'])->assertStatus(200);
        $meeting = $this->meetings($at['event'])[0];
        $closes = $meeting->ends_at->addSeconds((int) $this->stored(Event::class)->whereKey($at['event']->id)->value('access_ends_after_seconds'));
        $name = $this->tailOf($at['people'][0]);

        $this->travelTo($closes->subSecond());
        $this->search($at['event'], $name, $this->asHardware($tablet))->assertStatus(200);
        $this->travelTo($closes);
        $this->search($at['event'], $name, $this->asHardware($tablet))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/integrationKeys/current', headers: $this->asHardware($tablet))->assertStatus(200)->assertJsonPath('hardware.pointedAt', null);
    }

    public function test_it_makes_no_agreement_request_at_another_class_once_released_or_after_its_window(): void
    {
        [$at, $second] = $this->classesAtTheirStart(2);
        $tablet = $this->hardwareOf();
        $this->point($at['event'], $tablet['hardware']->public_id, $at['teacher'])->assertStatus(200);
        $meeting = $this->meetings($at['event'])[0];
        $mine = (string) $this->checkIn($at['event'], $at['registrations'][0], $meeting, $at['teacher'])->assertStatus(201)->json('id');
        $theirs = (string) $this->checkIn($second['event'], $second['registrations'][0], $this->meetings($second['event'])[0], $second['teacher'])->assertStatus(201)->json('id');
        $before = $this->stored(SignatureRequest::class)->count();

        $this->press($theirs, $this->asHardware($tablet))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->release($at['event'], $tablet['hardware']->public_id, $at['teacher'])->assertStatus(204);
        $this->press($mine, $this->asHardware($tablet))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->point($at['event'], $tablet['hardware']->public_id, $at['teacher'])->assertStatus(200);
        $this->travelTo($meeting->ends_at->addSeconds((int) $this->stored(Event::class)->whereKey($at['event']->id)->value('access_ends_after_seconds')));
        $this->press($mine, $this->asHardware($tablet))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertSame($before, $this->stored(SignatureRequest::class)->count(), 'No request is made.');
    }

    public function test_a_browser_that_is_the_tablet_reaches_the_class_through_a_frontend_as_the_key_alone_does(): void
    {
        $at = $this->classAtItsStart();
        $tablet = $this->hardwareOf();
        $this->point($at['event'], $tablet['hardware']->public_id, $at['teacher'])->assertStatus(200);
        $frontend = FrontendCredentials::fresh();
        $this->app->make(FrontendFixture::class)->registered($frontend->clientId, $frontend->clientSecret, $frontend->frontendKey, 'https://frontend-'.bin2hex(random_bytes(4)).'.example.org/signIn/return');
        $browser = ['MH-Integration-Key' => $frontend->frontendKey, 'MH-Caller-Key' => $tablet['key'], 'MH-Caller-Address' => '127.0.0.1'];
        $other = $this->eventWithAgeLines([], $this->at(3, 20));

        $this->search($at['event'], $this->tailOf($at['people'][0]), $browser)->assertStatus(200)->assertJsonPath('items.0.registrationId', $at['registrations'][0]->public_id);
        $this->checkIn($at['event'], $at['registrations'][1], $this->meetings($at['event'])[0], [...$browser, 'Idempotency-Key' => 'browser-'.bin2hex(random_bytes(6))])->assertStatus(201);
        $this->search($other, $this->tailOf($at['people'][0]), $browser)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }
}
