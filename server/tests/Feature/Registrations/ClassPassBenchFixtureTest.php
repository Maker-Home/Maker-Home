<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\AccessReason;
use App\Models\Areas\Area;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Models\Registrations\ClassPass;
use App\Models\Registrations\Registration;
use App\Services\Access\AccessDecision;
use App\Services\Access\OutsideDoors;
use App\Services\Areas\Areas;
use App\Support\Access\AccessQuestion;
use Database\Fixtures\AccessBenchFixture;
use Database\Fixtures\ClassPassBenchFixture;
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
        $first = $this->sample();
        $second = $this->sample();

        $pass = $this->stored(ClassPass::class)->where('fingerprint', hash('sha256', ClassPassBenchFixture::PASS))->sole();
        $this->assertInstanceOf(ClassPass::class, $pass);
        $registration = $this->stored(Registration::class)->whereKey($pass->event_registration_id)->sole();
        $this->assertInstanceOf(Registration::class, $registration);
        $person = $this->stored(Person::class)->whereKey($registration->person_id)->sole();
        $this->assertInstanceOf(Person::class, $person);
        $this->assertSame([ClassPassBenchFixture::PERSON, 'nonmember'], [$person->name, $registration->price_for->value]);
        $this->assertNull($this->stored(Event::class)->whereKey($registration->event_id)->value('area_id'), 'The class is held in no area.');
        $meeting = $this->stored(EventMeeting::class)->where('event_id', $registration->event_id)->sole();
        $this->assertInstanceOf(EventMeeting::class, $meeting);
        foreach ([$first, $second] as $lines) {
            $this->assertStringContainsString(ClassPassBenchFixture::PASS, implode("\n", $lines));
            $this->assertStringContainsString('Not valid here', implode("\n", $lines));
        }

        $areas = $this->app->make(Areas::class);
        $bench = $areas->named(AccessBenchFixture::READER_AREA);
        $classroom = $areas->named(array_keys(AccessBenchFixture::PLACES)[0]);
        $this->assertNotNull($bench);
        $this->assertNotNull($classroom);
        $decision = $this->app->make(AccessDecision::class);
        $doors = $this->app->make(OutsideDoors::class);
        $ask = static fn (Area $place, \DateTimeImmutable $at): AccessQuestion => new AccessQuestion($person, $at, true, null, AccessCredentialType::ClassPass, $pass->id, $place, $doors->isOutsideDoor($place->chain()));
        $this->assertTrue($doors->isOutsideDoor($bench->chain()), 'The site has no reader, so the bench area\'s door is an outside door.');
        $loaded = $meeting->starts_at->toDateTimeImmutable()->modify('-30 minutes');

        $this->assertTrue($decision->decide($ask($bench, $loaded))->allowed, 'Let in at the bench as soon as the samples are loaded.');
        $this->assertTrue($decision->decide($ask($bench, $meeting->ends_at->toDateTimeImmutable()))->allowed);
        $this->assertSame([AccessReason::PassNotValidHere], $decision->decide($ask($classroom, $loaded))->reasons);
        $this->assertSame([AccessReason::PassNotValidNow], $decision->decide($ask($bench, $meeting->ends_at->toDateTimeImmutable()->modify('+1 hour')))->reasons);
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
