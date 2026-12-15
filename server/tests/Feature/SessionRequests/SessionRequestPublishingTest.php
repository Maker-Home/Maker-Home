<?php

declare(strict_types=1);

namespace Tests\Feature\SessionRequests;

use App\Contracts\People\PersonMerger;
use App\Enums\Catalogue\HookName;
use App\Listeners\SessionRequests\ReopenSessionRequestsOfCanceledSession;
use App\Listeners\SessionRequests\TellSessionRequestsOfPublishedSession;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Services\Programs\Programs;
use App\Services\SessionRequests\SessionRequestNotices;
use App\Services\Sessions\SessionRepository;
use App\Support\Hooks\HookListeners;
use App\Support\Programs\ProgramChange;
use Carbon\CarbonImmutable;

/**
 * Telling first the people who asked for a program (docs/design.md EVT-17, D150): a session of the program
 * published ends every open request for it as scheduled and tells each person once, however often the
 * hook comes; a suggestion not put under the program, a request withdrawn and a request for another program
 * are left; a private class, a draft and a session of an event tell nobody; a class canceled opens again the
 * requests it ended; and a merge leaves one open request for a program on the person kept. A class that is
 * over keeps the name its program had then, where a request it ended names it.
 */
final class SessionRequestPublishingTest extends SessionRequestsTestCase
{
    public function test_both_listeners_are_registered_on_the_events_parts_hooks(): void
    {
        $listeners = $this->app->make(HookListeners::class);

        $this->assertContains(TellSessionRequestsOfPublishedSession::class, $listeners->of(HookName::SessionPublished));
        $this->assertContains(ReopenSessionRequestsOfCanceledSession::class, $listeners->of(HookName::SessionCanceled));
    }

    public function test_publishing_a_class_ends_each_open_request_for_its_program_and_tells_each_person_once(): void
    {
        $program = $this->program();
        $another = $this->program();
        [$first, $asFirst] = $this->signedIn();
        [$second, $asSecond] = $this->signedIn();
        $one = (string) $this->ask($first, ['programId' => $program->id], $asFirst)->json('id');
        $two = (string) $this->ask($second, ['programId' => $program->id], $asSecond)->json('id');
        $elsewhere = (string) $this->ask($first, ['programId' => $another->id], $asFirst)->json('id');
        $withdrawn = (string) $this->ask($second, ['programId' => $another->id], $asSecond)->json('id');
        $this->callOperationFromRead('DELETE', '/api/v1/sessionRequests/'.$withdrawn, headers: $asSecond)->assertStatus(200);
        $session = $this->classOf($program);
        $listener = $this->app->make(TellSessionRequestsOfPublishedSession::class);
        $hook = $this->sessionHook(HookName::SessionPublished, $session);

        $listener->handle($hook);
        $listener->handle($hook);

        foreach ([$one, $two] as $id) {
            $request = $this->request($id);
            $this->assertSame('scheduled', $request->ended_as?->value);
            $this->assertSame($session->id, $request->session_id);
            $this->assertNull($request->ended_by_person_id);
            $this->assertSame([['sessionRequestId' => $id, 'personId' => $id === $one ? $first->public_id : $second->public_id, 'programId' => $program->id, 'sessionId' => $session->public_id]], $this->hooksAbout(HookName::SessionRequestScheduled, $id));
        }
        $this->assertNull($this->request($elsewhere)->ended_at);
        $this->assertSame('withdrawn', $this->request($withdrawn)->ended_as?->value);
        $this->assertSame(2, $this->sendNotices());
        foreach ([$first, $second] as $person) {
            $told = $this->noticesTo(SessionRequestNotices::SCHEDULED, $person);
            $this->assertCount(1, $told, 'One notice for one request, however often the hook comes.');
            $this->assertSame($program->name, $told[0]['program']);
        }
        $this->callOperation('GET', '/api/v1/people/'.$first->public_id.'/sessionRequests?status=scheduled', headers: $asFirst)->assertStatus(200)
            ->assertJsonPath('items.0.id', $one)->assertJsonPath('items.0.session.id', $session->public_id)->assertJsonPath('items.0.session.title', $program->name);
    }

    public function test_a_class_that_is_over_keeps_its_programs_name_of_then_where_a_request_names_it(): void
    {
        $program = $this->program();
        [$person, $as] = $this->signedIn();
        $id = (string) $this->ask($person, ['programId' => $program->id], $as)->json('id');
        $session = $this->classOf($program);
        $this->app->make(TellSessionRequestsOfPublishedSession::class)->handle($this->sessionHook(HookName::SessionPublished, $session));
        $this->assertSame(1, $this->sendNotices());
        $this->travelTo(CarbonImmutable::instance($this->at(7)));
        $programs = $this->app->make(Programs::class);
        $record = $programs->record($program->id);
        $this->assertInstanceOf(Program::class, $record);
        $renamed = $programs->change($record, new ProgramChange('Renamed '.$program->name, null, null, false, null, false, null, null));
        $this->assertInstanceOf(Program::class, $renamed);

        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/sessionRequests?status=scheduled', headers: $as)->assertStatus(200)
            ->assertJsonPath('items.0.id', $id)->assertJsonPath('items.0.session.title', $program->name)->assertJsonPath('items.0.program.name', 'Renamed '.$program->name);
    }

    public function test_a_private_class_and_a_draft_tell_nobody(): void
    {
        $program = $this->program();
        [$person, $as] = $this->signedIn();
        $id = (string) $this->ask($person, ['programId' => $program->id], $as)->json('id');
        $private = $this->classOf($program, publish: false, private: true);
        // The database holds that a private booking is never published, so its hook names one unpublished.
        $draft = $this->classOf($program, days: 8, publish: false);
        $listener = $this->app->make(TellSessionRequestsOfPublishedSession::class);

        $listener->handle($this->sessionHook(HookName::SessionPublished, $private));
        $listener->handle($this->sessionHook(HookName::SessionPublished, $draft));

        $this->assertNull($this->request($id)->ended_at);
        $this->assertSame(0, $this->sendNotices());
        $this->assertSame([], $this->noticesTo(SessionRequestNotices::SCHEDULED, $person));
    }

    public function test_a_canceled_class_opens_again_the_requests_it_ended_once_though_the_hook_comes_twice(): void
    {
        $program = $this->program();
        [$person, $as] = $this->signedIn();
        $id = (string) $this->ask($person, ['programId' => $program->id], $as)->json('id');
        $session = $this->classOf($program);
        $this->app->make(TellSessionRequestsOfPublishedSession::class)->handle($this->sessionHook(HookName::SessionPublished, $session));
        $this->assertSame('scheduled', $this->request($id)->ended_as?->value);
        $canceled = $this->app->make(SessionRepository::class)->cancel($session, 'The instructor is ill.');
        $this->assertInstanceOf(Session::class, $canceled);
        $listener = $this->app->make(ReopenSessionRequestsOfCanceledSession::class);

        $listener->handle($this->sessionHook(HookName::SessionCanceled, $session));
        $listener->handle($this->sessionHook(HookName::SessionCanceled, $session));

        $request = $this->request($id);
        $this->assertNull($request->ended_at);
        $this->assertNull($request->ended_as);
        $this->assertNull($request->session_id);
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/sessionRequests', headers: $as)->assertJsonPath('items.0.status', 'open')->assertJsonPath('items.0.session', null);
    }

    public function test_a_canceled_class_leaves_a_request_whose_person_asked_again_since(): void
    {
        $program = $this->program();
        [$person, $as] = $this->signedIn();
        $first = (string) $this->ask($person, ['programId' => $program->id], $as)->json('id');
        $session = $this->classOf($program);
        $this->app->make(TellSessionRequestsOfPublishedSession::class)->handle($this->sessionHook(HookName::SessionPublished, $session));
        $this->assertInstanceOf(Session::class, $this->app->make(SessionRepository::class)->cancel($session, 'The room flooded.'));
        $again = (string) $this->ask($person, ['programId' => $program->id], $as)->assertStatus(201)->json('id');

        $this->app->make(ReopenSessionRequestsOfCanceledSession::class)->handle($this->sessionHook(HookName::SessionCanceled, $session));

        $this->assertSame('scheduled', $this->request($first)->ended_as?->value);
        $this->assertNull($this->request($again)->ended_at);
    }

    public function test_a_merge_ends_the_later_of_two_open_requests_for_one_program_then_moves_the_person(): void
    {
        $program = $this->program();
        [$kept, $as] = $this->signedIn();
        [$merged, $asMerged] = $this->signedIn();
        $first = (string) $this->ask($kept, ['programId' => $program->id], $as)->json('id');
        $later = (string) $this->ask($merged, ['programId' => $program->id], $asMerged)->json('id');

        $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged, $kept));

        $this->assertNull($this->request($first)->ended_at);
        $this->assertSame('withdrawn', $this->request($later)->ended_as?->value);
        $this->assertSame($kept->id, $this->request($later)->person_id);
    }
}
