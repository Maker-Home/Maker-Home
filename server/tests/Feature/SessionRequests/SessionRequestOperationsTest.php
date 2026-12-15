<?php

declare(strict_types=1);

namespace Tests\Feature\SessionRequests;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\SessionRequests\SessionRequestsFrom;
use App\Models\Memberships\Membership;
use App\Models\Programs\Program;
use App\Models\SessionRequests\SessionRequest;
use App\Services\Programs\Programs;
use App\Services\SessionRequests\SessionRequestNotices;
use App\Services\SessionRequests\SessionRequests;
use App\Support\SessionRequests\SessionRequestSettings;
use Carbon\CarbonImmutable;
use Tests\ApiTestCase;

/**
 * The operations of session requests (docs/design.md EVT-17, P12, SEC-10, SEC-17): asking for a program or
 * suggesting a class, refused while a class is coming, for a program asked for already, for a program for
 * members by a nonmember, and past the open suggestions one person may have; listing one's own and every
 * one; changing the days and times, and an admin putting a suggestion under a program; withdrawing one's
 * own, and an admin closing one with a reason the person is told. Another person's id, and another
 * person's request, are refused as one that names nothing.
 */
final class SessionRequestOperationsTest extends SessionRequestsTestCase
{
    public function test_a_person_asks_for_a_program_and_a_repeat_with_the_same_key_makes_no_second_request(): void
    {
        $program = $this->program();
        [$person, $as] = $this->signedIn();
        $body = ['programId' => $program->id, 'weekdays' => ['saturday', 'tuesday'], 'timesOfDay' => ['evening']];

        $made = $this->ask($person, $body, $as, 'ask-once-'.$person->public_id)->assertStatus(201)->assertHeader('Cache-Control', 'no-store');
        $again = $this->ask($person, $body, $as, 'ask-once-'.$person->public_id)->assertStatus(201);

        $this->assertRespondsAsDeclared($made);
        $id = (string) $made->json('id');
        $this->assertSame($id, $again->json('id'));
        $this->assertSame(1, $this->stored(SessionRequest::class)->where('person_id', $person->id)->count());
        $made->assertJsonPath('person.id', $person->public_id)->assertJsonPath('program.id', $program->id)->assertJsonPath('program.name', $program->name)
            ->assertJsonPath('suggestion', null)->assertJsonPath('weekdays', ['tuesday', 'saturday'])->assertJsonPath('timesOfDay', ['evening'])
            ->assertJsonPath('status', 'open')->assertJsonPath('session', null)->assertJsonPath('endedAt', null);
        $this->assertSame([['sessionRequestId' => $id, 'personId' => $person->public_id, 'programId' => $program->id, 'suggestion' => false, 'areaId' => null]], $this->hooksAbout(HookName::SessionRequestCreated, $id));
    }

    public function test_another_persons_id_is_refused_as_one_that_names_nobody(): void
    {
        $program = $this->program();
        [, $as] = $this->signedIn();
        [$other] = $this->signedIn();
        $unknown = $this->callOperationFromRead('POST', '/api/v1/people/'.$this->unknownId()->value.'/sessionRequests', ['programId' => $program->id], [...$as, 'Idempotency-Key' => 'ask-unknown']);

        $theirs = $this->ask($other, ['programId' => $program->id], $as);

        $theirs->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $unknown->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame($unknown->json('error'), $theirs->json('error'));
        $this->assertSame(0, $this->stored(SessionRequest::class)->where('person_id', $other->id)->count());
        $this->callOperation('GET', '/api/v1/people/'.$other->public_id.'/sessionRequests', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_a_field_not_declared_both_a_program_and_a_suggestion_neither_and_a_day_given_twice_are_refused(): void
    {
        $program = $this->program();
        [$person, $as] = $this->signedIn();
        $suggestion = ['name' => 'Intro to soldering', 'description' => 'Through-hole parts.'];

        $this->ask($person, ['programId' => $program->id, 'extra' => true], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->ask($person, ['programId' => $program->id, 'suggestion' => $suggestion], $as)->assertStatus(400)->assertJsonPath('error.fields.programId', 'Ask for a program or suggest a class, not both.');
        $this->ask($person, ['weekdays' => ['monday']], $as)->assertStatus(400)->assertJsonPath('error.fields.suggestion', 'Choose a program, or suggest a class.');
        $this->ask($person, ['programId' => $program->id, 'weekdays' => ['monday', 'monday']], $as)->assertStatus(400);
        $this->ask($person, ['programId' => $program->id, 'weekdays' => ['someday']], $as)->assertStatus(400);
        $this->ask($person, ['suggestion' => ['name' => '', 'description' => 'Nothing.']], $as)->assertStatus(400);

        $this->assertSame(0, $this->stored(SessionRequest::class)->where('person_id', $person->id)->count());
    }

    public function test_asking_is_refused_while_a_class_is_coming_for_a_program_asked_for_already_and_for_one_not_offered(): void
    {
        $scheduled = $this->program();
        $this->classOf($scheduled);
        $program = $this->program();
        $retired = $this->program();
        $programs = $this->app->make(Programs::class);
        $programs->retire($programs->record($retired->id) ?? throw new \LogicException('The program is on record.'));
        [$person, $as] = $this->signedIn();

        $this->ask($person, ['programId' => $scheduled->id], $as)->assertStatus(409)->assertJsonPath('error.code', 'sessionScheduled')
            ->assertJsonPath('error.message', 'A class of this program is scheduled. Register for it, or join its waitlist.');
        $this->ask($person, ['programId' => $program->id], $as)->assertStatus(201);
        $this->ask($person, ['programId' => $program->id], $as)->assertStatus(409)->assertJsonPath('error.code', 'alreadyRequested');
        $this->ask($person, ['programId' => $retired->id], $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->ask($person, ['programId' => $this->unknownId()->value], $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
    }

    public function test_a_draft_class_or_one_that_has_started_does_not_stop_the_asking(): void
    {
        $program = $this->program();
        $this->classOf($program, publish: false);
        $this->classOf($program, start: CarbonImmutable::now()->subMinutes(30)->toDateTimeImmutable());
        [$person, $as] = $this->signedIn();

        $this->ask($person, ['programId' => $program->id], $as)->assertStatus(201);
    }

    public function test_a_nonmember_is_refused_a_program_for_members_and_any_program_where_only_members_may_ask(): void
    {
        $forMembers = $this->ground->membersProgram($this->money(0));
        $program = $this->program();
        [$nonmember, $asNonmember] = $this->signedIn();
        [$member, $asMember] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());

        $this->ask($nonmember, ['programId' => $forMembers->id], $asNonmember)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
        $this->ask($member, ['programId' => $forMembers->id], $asMember)->assertStatus(201);
        $this->settings->set(SessionRequestSettings::CLASS_REQUESTS_FROM, SessionRequestsFrom::Members->value);
        $this->ask($nonmember, ['programId' => $program->id], $asNonmember)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes')
            ->assertJsonPath('error.message', 'Only members can show interest in a class. A membership in good standing opens it.');
        $this->ask($member, ['programId' => $program->id], $asMember)->assertStatus(201);
    }

    public function test_a_suggestion_is_announced_as_one_and_a_person_has_five_open_at_most(): void
    {
        [$person, $as] = $this->signedIn();
        $ids = [];
        for ($made = 0; $made < SessionRequests::MOST_OPEN_SUGGESTIONS; $made++) {
            $ids[] = (string) $this->ask($person, ['suggestion' => ['name' => "Class {$made}", 'description' => 'What it teaches.']], $as)->assertStatus(201)->assertJsonPath('program', null)
                ->assertJsonPath('suggestion.name', "Class {$made}")->json('id');
        }

        $this->ask($person, ['suggestion' => ['name' => 'One more', 'description' => 'What it teaches.']], $as)->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->callOperationFromRead('DELETE', '/api/v1/sessionRequests/'.$ids[0], headers: $as)->assertStatus(200)->assertJsonPath('status', 'withdrawn');
        $this->ask($person, ['suggestion' => ['name' => 'One more', 'description' => 'What it teaches.']], $as)->assertStatus(201);
        $this->assertTrue($this->hooksAbout(HookName::SessionRequestCreated, $ids[1])[0]['suggestion']);
    }

    public function test_the_events_role_is_told_of_a_suggestion_and_of_no_ask_for_a_program(): void
    {
        $entry = null;
        foreach (SessionRequestNotices::entries() as $declared) {
            if ($declared->key === SessionRequestNotices::SUGGESTED) {
                $entry = $declared;
            }
        }

        $this->assertNotNull($entry);
        $this->assertSame(HookName::SessionRequestCreated, $entry->hook);
        $this->assertSame(['suggestion' => true], ApiTestCase::withoutTags($entry->onlyWhen));
        $this->assertSame(['events'], $entry->startingRoleKeys);
        $this->assertSame('sessionRequestId', $entry->namesRecord);
    }

    public function test_a_person_lists_their_own_and_an_admin_lists_every_one_filtered_newest_first(): void
    {
        $program = $this->program();
        [$person, $as] = $this->signedIn();
        [$other, $asOther] = $this->signedIn();
        [, $asAdmin] = $this->sessionsAdmin();
        $mine = (string) $this->ask($person, ['programId' => $program->id], $as)->json('id');
        $suggested = (string) $this->ask($person, ['suggestion' => ['name' => 'Resin casting', 'description' => 'Molds and resin.']], $as)->json('id');
        $theirs = (string) $this->ask($other, ['programId' => $program->id], $asOther)->json('id');

        $own = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/sessionRequests', headers: $as)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $this->assertRespondsAsDeclared($own);
        $this->assertSame([$suggested, $mine], array_column((array) $own->json('items'), 'id'));
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/sessionRequests?suggestion=true', headers: $as)->assertJsonPath('items.0.id', $suggested)->assertJsonCount(1, 'items');
        $this->callOperation('GET', '/api/v1/sessionRequests', headers: $as)->assertStatus(403)->assertJsonPath('error.permission', 'events.sessionRequest.view');
        $every = $this->callOperation('GET', '/api/v1/sessionRequests?programId='.$program->id, headers: $asAdmin)->assertStatus(200);
        $this->assertSame([$theirs, $mine], array_column((array) $every->json('items'), 'id'));
        $this->callOperation('GET', '/api/v1/sessionRequests?programId='.$this->unknownId()->value, headers: $asAdmin)->assertStatus(200)->assertJsonCount(0, 'items');
        $this->callOperation('GET', '/api/v1/sessionRequests?status=open&suggestion=false&programId='.$program->id.'&limit=1', headers: $asAdmin)->assertJsonPath('items.0.id', $theirs)->assertJsonCount(1, 'items');
        $this->callOperation('GET', '/api/v1/sessionRequests?status=someday', headers: $asAdmin)->assertStatus(400);
        $this->callOperation('GET', '/api/v1/sessionRequests?state=open', headers: $asAdmin)->assertStatus(400);
        $this->callOperation('GET', '/api/v1/people/'.$other->public_id.'/sessionRequests', headers: $asAdmin)->assertStatus(200)->assertJsonPath('items.0.id', $theirs);
    }

    public function test_a_person_changes_their_days_and_only_an_admin_puts_a_suggestion_under_a_program(): void
    {
        $program = $this->program();
        [$person, $as] = $this->signedIn();
        [, $asOther] = $this->signedIn();
        [, $asAdmin] = $this->sessionsAdmin();
        $asked = (string) $this->ask($person, ['programId' => $program->id, 'weekdays' => ['monday']], $as)->json('id');
        $suggested = (string) $this->ask($person, ['suggestion' => ['name' => 'Resin casting', 'description' => 'Molds and resin.']], $as)->json('id');

        $changed = $this->callOperationFromRead('PATCH', '/api/v1/sessionRequests/'.$asked, ['weekdays' => ['sunday', 'friday'], 'timesOfDay' => []], $as)->assertStatus(200);
        $this->assertRespondsAsDeclared($changed);
        $changed->assertJsonPath('weekdays', ['friday', 'sunday'])->assertJsonPath('timesOfDay', []);
        $this->callOperationFromRead('PATCH', '/api/v1/sessionRequests/'.$asked, ['weekdays' => ['monday']], $asOther)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperationFromRead('PATCH', '/api/v1/sessionRequests/'.$this->unknownId()->value, ['weekdays' => ['monday']], $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperationFromRead('PATCH', '/api/v1/sessionRequests/'.$suggested, ['programId' => $program->id], $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperationFromRead('PATCH', '/api/v1/sessionRequests/'.$asked, ['programId' => $program->id], $asAdmin)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->callOperationFromRead('PATCH', '/api/v1/sessionRequests/'.$suggested, ['programId' => $program->id], $asAdmin)->assertStatus(409)->assertJsonPath('error.code', 'alreadyRequested');
        $other = $this->program();
        $this->callOperationFromRead('PATCH', '/api/v1/sessionRequests/'.$suggested, ['programId' => $other->id], $asAdmin)->assertStatus(200)
            ->assertJsonPath('program.id', $other->id)->assertJsonPath('suggestion.name', 'Resin casting');
        $this->assertSame('Molds and resin.', $this->request($suggested)->suggested_description);
        $this->callOperationFromRead('PATCH', '/api/v1/sessionRequests/'.$asked, ['note' => 'x'], $as)->assertStatus(400);
    }

    public function test_a_person_withdraws_their_own_and_an_admin_closes_one_with_a_reason_the_person_is_told(): void
    {
        $program = $this->program();
        [$person, $as] = $this->signedIn();
        [$admin, $asAdmin] = $this->sessionsAdmin();
        $mine = (string) $this->ask($person, ['programId' => $program->id], $as)->json('id');
        $suggested = (string) $this->ask($person, ['suggestion' => ['name' => 'Resin casting', 'description' => 'Molds and resin.']], $as)->json('id');

        $this->callOperationFromRead('DELETE', '/api/v1/sessionRequests/'.$mine.'?reason=Mine', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $withdrawn = $this->callOperationFromRead('DELETE', '/api/v1/sessionRequests/'.$mine, headers: $as)->assertStatus(200);
        $this->assertRespondsAsDeclared($withdrawn);
        $withdrawn->assertJsonPath('status', 'withdrawn');
        $this->callOperationFromRead('DELETE', '/api/v1/sessionRequests/'.$mine, headers: $as)->assertStatus(200)->assertJsonPath('endedAt', $withdrawn->json('endedAt'));
        $this->callOperationFromRead('DELETE', '/api/v1/sessionRequests/'.$suggested, headers: $asAdmin)->assertStatus(400)->assertJsonPath('error.fields.reason', 'Say why. The person is told.');
        $this->callOperationFromRead('DELETE', '/api/v1/sessionRequests/'.$suggested.'?reason='.rawurlencode('We have no room for resin.'), headers: $asAdmin)->assertStatus(200)->assertJsonPath('status', 'closed');
        $this->callOperationFromRead('DELETE', '/api/v1/sessionRequests/'.$suggested.'?reason=Again', headers: $asAdmin)->assertStatus(200)->assertJsonPath('status', 'closed');

        $this->assertSame(1, $this->sendNotices());
        $this->assertSame([['program' => 'Resin casting', 'reason' => 'We have no room for resin.']], ApiTestCase::withoutTags($this->noticesTo(SessionRequestNotices::CLOSED, $person)));
        $this->assertCount(1, $this->hooksAbout(HookName::SessionRequestClosed, $suggested));
        $this->assertSame([], $this->hooksAbout(HookName::SessionRequestClosed, $mine));
        $stored = $this->request($suggested);
        $this->assertSame($admin->id, $stored->ended_by_person_id);
        $this->assertSame('We have no room for resin.', $stored->end_reason);
        $this->assertSame($person->id, $this->request($mine)->ended_by_person_id);
    }

    public function test_a_caller_without_the_permission_is_refused_listing_every_request(): void
    {
        [, $as] = $this->signedIn([Permission::MembersPersonView]);

        $this->callOperation('GET', '/api/v1/sessionRequests', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_a_program_retired_after_it_was_asked_for_is_still_named(): void
    {
        $details = $this->program();
        [$person, $as] = $this->signedIn();
        $id = (string) $this->ask($person, ['programId' => $details->id], $as)->json('id');
        $program = $this->stored(Program::class)->where('public_id', $details->id)->sole();
        $this->assertInstanceOf(Program::class, $program);
        $this->app->make(Programs::class)->retire($program);

        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/sessionRequests', headers: $as)->assertJsonPath('items.0.id', $id)->assertJsonPath('items.0.program.name', $details->name);
    }
}
