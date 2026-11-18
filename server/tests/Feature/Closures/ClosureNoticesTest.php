<?php

declare(strict_types=1);

namespace Tests\Feature\Closures;

use App\Enums\Catalogue\HookName;
use App\Enums\Notifications\Channel;
use App\Models\Closures\Closure;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Closures\ClosureNotices;
use App\Support\Notifications\NotificationCatalogue;
use Tests\Support\FakeActorContext;

/**
 * Who is told of a closure (docs/design.md EVT-27, NTF-3, MSG-9, D107): every member in good standing or in
 * grace, of a closure declared and of one lifted, with the announcement of each, and nobody else: not a
 * lapsed member, not a nonmember, not a nonmember registered for a class the closure canceled. The
 * instructors of each event the board asked are told, and no other instructor. Each notice cannot be
 * switched off and goes by text as well; run twice, each is handed over for the same cause, so nobody is
 * told twice. Lifting twice tells once.
 */
final class ClosureNoticesTest extends ClosuresTestCase
{
    public function test_every_member_in_good_standing_or_in_grace_is_told_and_nobody_else(): void
    {
        $good = $this->member(null);
        $grace = $this->personOf($this->fixture->inGrace()->person_id);
        $lapsed = $this->personOf($this->fixture->lapsed()->person_id);
        $nonmember = $this->people->withSignIn();
        $everyone = $this->twoPriceClass();
        $registeredNonmember = $this->people->withSignIn();
        $this->savedFake($registeredNonmember, $this->plugin);
        $this->signWaiver($registeredNonmember);
        $this->registrations->registered($everyone, $registeredNonmember);
        $id = (string) $this->declareClosure($this->closureBody([[$everyone, 'cancel']]), $this->boardAdmin())->assertStatus(201)->json('id');

        $this->tell(HookName::ClosureDeclared, $id);
        $this->tell(HookName::ClosureDeclared, $id);

        $told = $this->toldOf(ClosureNotices::CLOSED);
        $this->assertSame(2, count(array_keys($told, $good->id, true)), 'Handed over once for each run of the listener.');
        $this->assertContains($grace->id, $told);
        foreach (['a lapsed member' => $lapsed, 'a nonmember' => $nonmember, 'a nonmember registered for a canceled class' => $registeredNonmember] as $who => $person) {
            $this->assertNotContains($person->id, $told, $who);
        }
        $origins = [];
        foreach ($this->notifier->sent as $sent) {
            if ($sent['key'] === ClosureNotices::CLOSED && $sent['target']->recipient->person?->id === $good->id) {
                $origins[] = $sent['origin'];
                $this->assertSame('The space is closed while the storm passes.', $sent['target']->parameters['announcement']);
                $this->assertNotSame('', $sent['target']->parameters['from']);
            }
        }
        $this->assertCount(1, array_unique($origins), 'Both runs name the one hook as the cause, so the notifier sends it once.');
        $this->assertSame([], $this->toldOf(ClosureNotices::LIFTED));
        $this->assertNotNull($this->stored(Event::class)->whereKey($everyone->id)->sole()->canceled_at);
    }

    public function test_lifting_twice_tells_every_member_once_with_the_reopening_announcement(): void
    {
        $good = $this->member(null);
        $as = $this->boardAdmin();
        $id = (string) $this->declareClosure($this->closureBody(), $as)->assertStatus(201)->json('id');
        $first = $this->lift($id, $as)->assertStatus(200);
        $liftedAt = $this->stored(Closure::class)->where('public_id', $id)->sole()->lifted_at;
        $this->travel(5)->minutes();

        $lifter = $this->stored(Closure::class)->where('public_id', $id)->sole()->lifted_by_person_id;

        $this->lift($id, $this->boardAdmin())->assertStatus(200)->assertJsonPath('liftedAt', $first->json('liftedAt'));

        $this->assertSame(1, $this->closureHooks(HookName::ClosureLifted, $id));
        $stored = $this->stored(Closure::class)->where('public_id', $id)->sole();
        $this->assertEquals([$liftedAt, $lifter], [$stored->lifted_at, $stored->lifted_by_person_id], 'Lifted once, by the first.');
        $this->tell(HookName::ClosureLifted, $id);
        $this->assertSame([$good->id], array_values(array_filter($this->toldOf(ClosureNotices::LIFTED), static fn (int $person): bool => $person === $good->id)));
        $sent = array_values(array_filter($this->notifier->sent, static fn (array $sent): bool => $sent['key'] === ClosureNotices::LIFTED && $sent['target']->recipient->person?->id === $good->id));
        $this->assertSame('The space is open again.', $sent[0]['target']->parameters['announcement']);
        $this->travelBack();
    }

    public function test_a_closure_lifted_before_its_pages_are_sent_tells_nobody_it_is_closed(): void
    {
        $good = $this->member(null);
        $as = $this->boardAdmin();
        $id = (string) $this->declareClosure($this->closureBody(), $as)->assertStatus(201)->json('id');
        $this->handOut(HookName::ClosureDeclared, $id);
        $this->lift($id, $as)->assertStatus(200);
        $this->handOut(HookName::ClosureLifted, $id);

        $this->assertGreaterThan(0, $this->sendPages());

        $this->assertNotContains($good->id, $this->toldOf(ClosureNotices::CLOSED), 'A page sent late tells nobody "closed" once the closure is lifted.');
        $this->assertContains($good->id, $this->toldOf(ClosureNotices::LIFTED));
    }

    public function test_a_closure_whose_period_passed_is_lifted_and_no_event_is_restored(): void
    {
        $event = $this->aClass(1);
        $as = $this->boardAdmin();
        $id = (string) $this->declareClosure($this->closureBody([[$event, 'cancel']], 0, 2), $as)->assertStatus(201)->json('id');
        $this->travelTo($this->stored(Closure::class)->where('public_id', $id)->sole()->ends_at->addDay());
        $this->callOperation('GET', '/api/v1/closures/'.$id, headers: $this->boardAdmin())->assertStatus(200)->assertJsonPath('state', 'ended');

        $this->lift($id, $this->boardAdmin())->assertStatus(200)->assertJsonPath('state', 'lifted');

        $this->assertNotNull($this->stored(Event::class)->whereKey($event->id)->sole()->canceled_at, 'Lifting restores no event.');
        $this->travelBack();
    }

    public function test_the_instructors_of_each_event_asked_are_told_and_no_other_instructor(): void
    {
        [$asked, $askedTeacher] = [$this->aClass(3), $this->people->withSignIn()];
        $this->teach($asked, [$askedTeacher]);
        [$canceled, $otherTeacher] = [$this->aClass(5), $this->people->withSignIn()];
        $this->teach($canceled, [$otherTeacher]);
        $id = (string) $this->declareClosure($this->closureBody([[$asked, 'askInstructor'], [$canceled, 'cancel']]), $this->boardAdmin())->assertStatus(201)->json('id');

        $this->assertSame(1, $this->tellInstructors($id), 'One notice is pushed, for the event asked.');

        $this->assertSame([$askedTeacher->id], $this->toldOf(ClosureNotices::INSTRUCTOR_ASKED));
        $sent = end($this->notifier->sent);
        $this->assertIsArray($sent);
        $this->assertStringEndsWith('/portal/teaching/'.$asked->public_id, $sent['target']->parameters['link']);
        $this->assertSame('A storm is coming.', $sent['target']->parameters['reason']);
        $this->actors->actingAs(FakeActorContext::job('queuedJob:sendClosureInstructorNotice'), fn (): int => $this->app->make(ClosureNotices::class)->tellInstructors($id, $asked->public_id));
        $again = end($this->notifier->sent);
        $this->assertIsArray($again);
        $this->assertSame($sent['origin'], $again['origin'], 'Run twice, it is handed over for the one cause, so the instructor is told once.');
        $this->assertNotContains($otherTeacher->id, $this->toldOf(ClosureNotices::INSTRUCTOR_ASKED));
    }

    public function test_the_notices_of_members_go_by_text_and_cannot_be_switched_off(): void
    {
        $catalogue = $this->app->make(NotificationCatalogue::class);

        foreach ([ClosureNotices::CLOSED, ClosureNotices::LIFTED] as $key) {
            $entry = $catalogue->find($key);
            $this->assertNotNull($entry);
            $this->assertSame(['email', 'chatDirectMessage', 'text'], array_map(static fn (Channel $channel): string => $channel->value, $entry->channels));
            $this->assertFalse($entry->canBeTurnedOff, $key);
        }
        $asked = $catalogue->find(ClosureNotices::INSTRUCTOR_ASKED);
        $this->assertNotNull($asked);
        $this->assertFalse($asked->canBeTurnedOff);
        $this->assertSame('chatChannel', $catalogue->find(ClosureNotices::CLOSED_TO_CHANNEL)?->channels[0]->value);
        $this->assertSame('chatChannel', $catalogue->find(ClosureNotices::LIFTED_TO_CHANNEL)?->channels[0]->value);
    }

    /**
     * A person by their row key.
     *
     * @param  int  $key  The row key.
     */
    private function personOf(int $key): Person
    {
        return $this->stored(Person::class)->whereKey($key)->sole();
    }
}
