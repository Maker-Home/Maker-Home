<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\Permission;
use App\Jobs\Sessions\RecordWhatSessionsRanAt;
use Tests\Support\FakeActorContext;

/**
 * A session keeps a record of what it ran at (docs/design.md EVT-1, P6, P7): a session follows its program until
 * it is over or canceled, and then its program's name, text, who can attend and seats are written once onto
 * it, with the moment, and its pricing levels are copied onto it, and all are answered from then on whatever
 * the program becomes (EVT-43). A change of a program records its classes that are over first; a cancel
 * records in its own transaction; and the scheduled job records every session that is over, of a class or
 * of an event, and does nothing the second time.
 */
final class SessionRecordTest extends SessionsTestCase
{
    public function test_a_class_that_is_over_keeps_what_it_ran_at_when_its_program_changes_and_a_class_to_come_follows_the_change(): void
    {
        $program = $this->ground->twoPriceProgram($this->money(1000), $this->money(2000), $this->money(300));
        $category = $this->ground->category();
        $past = $this->sessions->event('Past', [$category], self::elsewhere(), $this->at(1), ['programId' => $program->id]);
        $coming = $this->sessions->event('Coming', [$category], self::elsewhere(), $this->at(9), ['programId' => $program->id]);
        $changed = $this->at(2);
        $later = $this->at(3);
        $this->travelTo($changed);
        [, $as] = $this->admin();
        [, $programs] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView]);
        $this->assertNull($this->fresh($past)->recorded_at, 'Nothing is recorded until it is needed.');

        $level = $program->pricingLevels[0];
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->id, ['name' => 'Renamed program', 'pricingLevels' => [['id' => $level->id, 'memberPrice' => ['amount' => 1500, 'currency' => $this->money(0)->currency], 'nonmemberPrice' => ['amount' => 2000, 'currency' => $this->money(0)->currency]]], 'seats' => 4], $programs)->assertStatus(200);

        // Its pricing levels were recorded on it, as copies of its program's of its own (EVT-43).
        $read = $this->callOperation('GET', '/api/v1/sessions/'.$past->public_id)->assertStatus(200)
            ->assertJsonPath('title', $program->name)->assertJsonPath('pricingLevels.0.memberPrice.amount', 1000)->assertJsonPath('pricingLevels.0.materialsFee.amount', 300)
            ->assertJsonPath('seats.limit', 12)->assertJsonPath('categories.0.id', $category->id);
        $this->assertNotSame($level->id, $read->json('pricingLevels.0.id'), 'A copy of its own, which a change of the program reaches not.');
        $this->callOperation('GET', '/api/v1/sessions/'.$past->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('recordedAt', self::iso($changed));
        $this->callOperation('GET', '/api/v1/sessions/'.$coming->public_id)->assertStatus(200)
            ->assertJsonPath('title', 'Renamed program')->assertJsonPath('pricingLevels.0.memberPrice.amount', 1500)->assertJsonPath('seats.limit', 4);
        $this->callOperation('GET', '/api/v1/sessions/'.$coming->public_id, headers: $as)->assertStatus(200)->assertJsonPath('recordedAt', null);

        $this->travelTo($later);
        [, $programs] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView]);
        $this->callOperationFromRead('PATCH', '/api/v1/programs/'.$program->id, ['seats' => 9], $programs)->assertStatus(200);
        $kept = $this->fresh($past);
        $this->assertSame([12, $changed->getTimestamp()], [$kept->seat_limit, $kept->recorded_at?->getTimestamp()], 'Recorded once, and never again.');
    }

    public function test_a_canceled_class_is_recorded_at_its_cancel(): void
    {
        $program = $this->ground->twoPriceProgram($this->money(800), $this->money(1600), $this->money(0));
        $session = $this->sessions->event('Called off', [$this->ground->category()], self::elsewhere(), $this->at(4), ['programId' => $program->id]);
        $canceled = $this->at(1, 9);
        $this->travelTo($canceled);
        [, $as] = $this->admin();

        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/cancel', ['reason' => 'The instructor is ill.'], $as)->assertStatus(200)
            ->assertJsonPath('state', 'canceled')->assertJsonPath('recordedAt', self::iso($canceled));
        $this->ground->changeProgram($program, 'Other words.', $this->money(9900), 2);

        $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id)->assertStatus(200)
            ->assertJsonPath('pricingLevels.0.memberPrice.amount', 800)->assertJsonPath('seats.limit', 12)->assertJsonPath('description', $program->description);
        $this->assertSame($canceled->getTimestamp(), $this->fresh($session)->recorded_at?->getTimestamp());
    }

    public function test_the_built_in_schedule_which_sets_nobody_as_acting_records_a_class_as_the_system(): void
    {
        $program = $this->ground->twoPriceProgram($this->money(1200), $this->money(2400), $this->money(500));
        $past = $this->sessions->event('Over', [$this->ground->category()], self::elsewhere(), $this->at(1), ['programId' => $program->id]);
        $this->travelTo($this->at(2));
        $nobody = new FakeActorContext;

        $this->app->call([new RecordWhatSessionsRanAt, 'handle'], ['actors' => $nobody]);

        $this->assertNotNull($this->fresh($past)->recorded_at);
        $this->assertCount(1, $nobody->history, 'With nobody acting, the job acts as the system for its writes.');
        $this->assertSame([ActorOrigin::Job, ActorType::System, RecordWhatSessionsRanAt::key()], [$nobody->history[0]->origin, $nobody->history[0]->type, $nobody->history[0]->cause]);
        $this->assertNull($nobody->current(), 'The job leaves nobody acting behind it.');

        $person = new FakeActorContext(FakeActorContext::person());
        $this->app->call([new RecordWhatSessionsRanAt, 'handle'], ['actors' => $person]);
        $this->assertSame([], $person->history, 'Scheduled by a person, the job acts as that person.');
    }

    public function test_the_job_records_each_session_that_is_over_of_a_class_or_an_event_and_does_nothing_the_second_time(): void
    {
        $program = $this->ground->twoPriceProgram($this->money(1200), $this->money(2400), $this->money(500));
        $category = $this->ground->category();
        $past = $this->sessions->event('Over', [$category], self::elsewhere(), $this->at(1), ['programId' => $program->id]);
        $coming = $this->sessions->event('Coming', [$category], self::elsewhere(), $this->at(9), ['programId' => $program->id]);
        $general = $this->sessions->event('An evening', [$category], self::elsewhere(), $this->at(1), ['seats' => 7, 'prices.member' => $this->money(300), 'prices.nonmember' => $this->money(600)]);
        $ran = $this->at(2);
        $later = $this->at(3);
        $this->travelTo($ran);

        [$first] = $this->runCommand('mh:scheduling:run-job', ['job' => RecordWhatSessionsRanAt::key()]);
        $this->assertSame(0, $first);
        $recorded = $this->fresh($past);
        $this->assertSame([$program->name, 12, $ran->getTimestamp()], [$recorded->title, $recorded->seat_limit, $recorded->recorded_at?->getTimestamp()]);
        $this->assertNull($this->fresh($coming)->recorded_at);
        $session = $this->fresh($general);
        $this->assertSame(['An evening', 7, $ran->getTimestamp()], [$session->title, $session->seat_limit, $session->recorded_at?->getTimestamp()], 'A session of an event is recorded as a class is.');

        $this->travelTo($later);
        $this->ground->changeProgram($program, 'Other words.', $this->money(100), 3);
        [$second] = $this->runCommand('mh:scheduling:run-job', ['job' => RecordWhatSessionsRanAt::key()]);
        $this->assertSame(0, $second);
        $again = $this->fresh($past);
        $this->assertSame([12, $ran->getTimestamp()], [$again->seat_limit, $again->recorded_at?->getTimestamp()]);
    }
}
