<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\RateLimitClass;
use App\Models\Events\Event;
use App\Models\Hardware\Hardware;
use App\Services\Registrations\ClassPasses;
use App\Support\RateLimits\RateLimitSettings;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A check-in tablet held to the check-in class's failure limit (docs/design.md SEC-7, HW-11, EVT-9), the
 * clock stopped: a name search that finds nobody is no failure; past the failure number of refused scans in
 * a minute, a scan and a search from that tablet's key are answered `overLimit` with the seconds to the
 * minute's end, while another tablet and the instructor at the same class go on; and the tablet is free
 * when the minute ends.
 */
final class CheckInTabletFailureLimitTest extends CheckInTabletTestCase
{
    public function test_past_its_failure_number_one_tablet_is_held_to_the_minutes_end_and_another_and_the_instructor_go_on(): void
    {
        $at = $this->classAtItsStart();
        [$front, $back] = [$this->hardwareOf(), $this->hardwareOf()];
        foreach ([$front, $back] as $tablet) {
            $this->point($at['event'], $tablet['hardware']->public_id, $at['teacher'])->assertStatus(200);
        }
        $number = $this->settings->integer(RateLimitSettings::failuresPerMinute(RateLimitClass::CheckIn));
        $pass = $this->app->make(ClassPasses::class)->issue($at['registrations'][1])->text();

        for ($search = 0; $search <= $number; $search++) {
            $this->search($at['event'], 'Nobody by this name', $this->asHardware($front))->assertStatus(200)->assertJsonPath('items', []);
        }
        for ($guess = 1; $guess <= $number; $guess++) {
            $this->assertSame(422, $this->scanAt($at['event'], $at['meetingId'], 'guess '.$guess, $front)->getStatusCode(), "Refused scan {$guess} is answered as itself.");
        }

        $wait = (string) (60 - CarbonImmutable::now()->getTimestamp() % 60);
        $this->scanAt($at['event'], $at['meetingId'], $pass, $front)->assertStatus(429)->assertJsonPath('error.code', 'overLimit')->assertHeader('Retry-After', $wait);
        $this->search($at['event'], $this->tailOf($at['people'][0]), $this->asHardware($front))->assertStatus(429)->assertHeader('Retry-After', $wait);
        $this->scanAt($at['event'], $at['meetingId'], $pass, $back)->assertStatus(201)->assertJsonPath('eventRegistrationId', $at['registrations'][1]->public_id);
        $this->checkIn($at['event'], $at['registrations'][0], $this->meetings($at['event'])[0], $at['teacher'])->assertStatus(201);

        $this->travelTo(CarbonImmutable::now()->addMinute()->startOfMinute());
        $this->search($at['event'], $this->tailOf($at['people'][0]), $this->asHardware($front))->assertStatus(200);
    }

    /**
     * Scan a code at a class's meeting from a tablet.
     *
     * @param  Event  $event  The class.
     * @param  string  $meetingId  The meeting's id.
     * @param  string  $text  What was scanned.
     * @param  array{hardware: Hardware, key: string}  $tablet  The tablet.
     * @return TestResponse<Response>
     */
    private function scanAt(Event $event, string $meetingId, string $text, array $tablet): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/events/'.$event->public_id.'/checkIns', ['credential' => $text, 'meetingId' => $meetingId], $this->asHardware($tablet));
    }
}
