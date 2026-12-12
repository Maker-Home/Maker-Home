<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Access\AccessDoors;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\AccessReason;
use App\Models\Areas\Area;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Models\Registrations\ClassPass;
use App\Models\Registrations\Registration;
use App\Services\Access\AccessDecision;
use App\Support\Access\AccessQuestion;
use Database\Fixtures\AccessBenchFixture;
use Database\Fixtures\ClassPassBenchFixture;
use Database\Fixtures\Samples\SampleAreas;
use Tests\Support\FakeActorContext;

/**
 * The bench's sample class pass (docs/design.md EVT-33, EVT-34), as `mh db load-samples` makes it: a
 * nonmember's pass of the text the samples name, for a class held in no area whose access names the area
 * the bench reader is placed at; let in there from the load through its meeting, and "Not valid here" at
 * an area the class does not name; made once however often the samples are loaded.
 */
final class ClassPassBenchFixtureTest extends EventPurchasesTestCase
{
    public function test_the_bench_pass_is_made_once_and_is_let_in_at_the_bench_area_alone_inside_its_window(): void
    {
        $this->atTheMomentAnEarlierLoadMadeThePass();
        $first = $this->sample();
        $second = $this->sample();

        $pass = $this->stored(ClassPass::class)->where('fingerprint', hash('sha256', ClassPassBenchFixture::PASS))->sole();
        $this->assertInstanceOf(ClassPass::class, $pass);
        $registration = $this->stored(Registration::class)->whereKey($pass->event_registration_id)->sole();
        $this->assertInstanceOf(Registration::class, $registration);
        $person = $this->stored(Person::class)->whereKey($registration->person_id)->sole();
        $this->assertInstanceOf(Person::class, $person);
        $this->assertSame([ClassPassBenchFixture::PERSON, 'nonmember'], [$person->display_name, $registration->price_for->value]);
        $this->assertNull($this->firstAreaKey($this->stored(Event::class)->whereKey($registration->event_id)->sole()), 'The class is held in no area.');
        $meeting = $this->stored(EventMeeting::class)->where('event_id', $registration->event_id)->sole();
        $this->assertInstanceOf(EventMeeting::class, $meeting);
        foreach ([$first, $second] as $lines) {
            $this->assertStringContainsString(ClassPassBenchFixture::PASS, implode("\n", $lines));
            $this->assertStringContainsString('Not valid here', implode("\n", $lines));
        }

        $areas = $this->app->make(SampleAreas::class);
        $bench = $areas->named(AccessBenchFixture::READER_AREA);
        $classroom = $areas->named(array_keys(AccessBenchFixture::PLACES)[0]);
        $this->assertNotNull($bench);
        $this->assertNotNull($classroom);
        $decision = $this->app->make(AccessDecision::class);
        $ask = static fn (Area $place, \DateTimeImmutable $at): AccessQuestion => new AccessQuestion($person, $at, true, null, AccessCredentialType::ClassPass, $pass->id, $place);
        $loaded = $meeting->starts_at->toDateTimeImmutable()->modify('-30 minutes');
        $this->assertTrue($this->app->make(AccessDoors::class)->isExteriorDoor($bench, $loaded), 'The site has no reader, so the bench area\'s door is an outside door.');

        $this->assertTrue($decision->decide($ask($bench, $loaded))->allowed, 'Let in at the bench as soon as the samples are loaded.');
        $this->assertTrue($decision->decide($ask($bench, $meeting->ends_at->toDateTimeImmutable()))->allowed);
        $this->assertSame([AccessReason::PassNotValidHere], $decision->decide($ask($classroom, $loaded))->reasons);
        $this->assertSame([AccessReason::PassNotValidNow], $decision->decide($ask($bench, $meeting->ends_at->toDateTimeImmutable()->modify('+1 hour')))->reasons);
    }

    /**
     * Where a load of the samples before this test made the pass, which has one fixed text, move the clock
     * to the moment that load made it: the pass is found and not made again, so its window is that load's,
     * and the agreement this test names is signed now, which at the test's own noon may be after the window.
     */
    private function atTheMomentAnEarlierLoadMadeThePass(): void
    {
        $pass = $this->stored(ClassPass::class)->where('fingerprint', hash('sha256', ClassPassBenchFixture::PASS))->first();
        if ($pass === null) {
            return;
        }
        $eventId = $this->stored(Registration::class)->whereKey($pass->event_registration_id)->value('event_id');
        $meeting = $this->stored(EventMeeting::class)->where('event_id', $eventId)->sole();
        $this->assertInstanceOf(EventMeeting::class, $meeting);
        $this->travelTo($meeting->starts_at->toDateTimeImmutable()->modify('-30 minutes'));
    }

    /**
     * Make the sample as the command does, as the system.
     *
     * @return list<string> The lines it says.
     */
    private function sample(): array
    {
        return $this->actors->actingAs(FakeActorContext::job('sampleData'), fn (): array => $this->app->make(ClassPassBenchFixture::class)->sample());
    }
}
