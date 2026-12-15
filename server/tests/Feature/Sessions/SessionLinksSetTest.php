<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Models\Sessions\Session;
use App\Models\Sessions\SessionLink;
use App\Services\Programs\ProgramInstructors;
use App\Services\Sessions\SessionInstructors;
use App\Services\Sessions\SessionRepository;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Documents\LinkDocumentsTest;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * Who sets the links a session lists of its own (docs/design.md EVT-11, EVT-15, PRM-15): the full set, as
 * permissions are. An instructor of the class adds, edits, orders and removes them, each change audited as a
 * change of the event and nothing announced; an instructor of another session of the same program, an instructor of
 * the program who does not teach this class, a registrant, a former instructor, an instructor after the class's
 * attendance is submitted and the instructor of a canceled session are each refused naming a permission, exactly as
 * for an event that does not exist, and change nothing; the events role sets them after attendance is submitted, and is refused a canceled
 * event; a personal token of the instructor and a key given the permission each set them. A range of a run is set
 * only where the caller may set every session of it, and one refusal changes none. Setting them writes no document
 * and no program's list of documents (section 4 of the class links' design, point 1; an instructor's changeProgram
 * naming documentIds is refused in {@see LinkDocumentsTest}).
 */
final class SessionLinksSetTest extends InstructorSessionActsTestCase
{
    /** Two links, as an instructor sends them. */
    private const array TWO = [
        ['title' => 'Slides', 'description' => '', 'url' => 'https://slides.example.com/intro'],
        ['title' => 'Safety video', 'description' => '', 'url' => 'https://video.example.com/watch/safety'],
    ];

    public function test_an_instructor_adds_edits_orders_and_removes_the_links_of_their_class_audited_and_announced_nowhere(): void
    {
        // A member teaches it, so the class for members is answered whole to them.
        $session = $this->aClass();
        $teacher = $this->member(null);
        $this->teach($session, [$teacher]);
        [, $as] = $this->signedIn(person: $teacher);
        $hooks = DB::table('hook_outbox')->count();
        $documents = [DB::table('documents')->count(), DB::table('program_documents')->count()];

        $this->setLinks($session, [...self::TWO, ['title' => 'Plans', 'description' => '', 'url' => 'HTTPS://Files.Example.COM/plans one.pdf']], $as)->assertStatus(200)
            ->assertJsonPath('links', [...self::TWO, ['title' => 'Plans', 'description' => '', 'url' => 'https://files.example.com/plans%20one.pdf']])
            ->assertJsonPath('yours.maySetLinks', true);
        $this->assertSame(['Slides', 'Safety video', 'Plans'], $this->titles($session));
        $entry = DB::table('audit_entries')->where('record_table', 'session_links')->orderByDesc('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame(['person', $teacher->public_id], [$entry->actor_type, $entry->actor_person_id], 'The trail names who set them.');

        $this->setLinks($session, [self::TWO[1], ['title' => 'Slides, revised', 'description' => '', 'url' => 'https://slides.example.com/intro-2']], $as)->assertStatus(200)
            ->assertJsonPath('links', [self::TWO[1], ['title' => 'Slides, revised', 'description' => '', 'url' => 'https://slides.example.com/intro-2']]);
        $this->assertSame(['Safety video', 'Slides, revised'], $this->titles($session));
        $this->setLinks($session, [], $as)->assertStatus(200)->assertJsonPath('links', []);
        $this->assertSame([], $this->titles($session));

        $this->assertSame($hooks, DB::table('hook_outbox')->count(), 'Nothing is announced.');
        $this->assertSame($documents, [DB::table('documents')->count(), DB::table('program_documents')->count()], 'No document and no program\'s list of documents is written.');
    }

    public function test_an_address_that_is_no_web_address_is_refused(): void
    {
        [$session, $teacher] = $this->taughtClass();
        [, $as] = $this->signedIn(person: $teacher);

        foreach (['javascript:alert(1)', 'ftp://files.example.com/a', 'https://user:secret@example.com/', 'slides'] as $url) {
            $this->setLinks($session, [['title' => 'Slides', 'description' => '', 'url' => $url]], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')
                ->assertJsonPath('error.fields', ['links.0.url' => 'Enter a web address that starts with http:// or https://.']);
        }
        $this->setLinks($session, [['title' => "Two\nlines", 'url' => self::TWO[0]['url']]], $as)->assertStatus(400);
        $this->setLinks($session, [[...self::TWO[0], 'opens' => 'here']], $as)->assertStatus(400);
        $this->setLinks($session, self::TWO, $as, 'allSessions')->assertStatus(400)->assertJsonPath('error.fields.range', 'This event is not part of a run.');

        $this->assertSame([], $this->titles($session));
    }

    public function test_nobody_who_does_not_teach_the_class_sets_its_links(): void
    {
        $program = $this->ground->membersProgram($this->money(0), 10);
        [$session, $teacher] = $this->taughtClass(programId: $program->id);
        [, $siblingTeacher] = $this->taughtClass(10, $program->id);
        $onTheProgram = $this->people->withSignIn();
        $this->assertTrue($this->app->make(ProgramInstructors::class)->add(null, $this->programOf($session), $onTheProgram));
        $registrant = $this->member(null);
        $this->registered($session, $registrant);
        $cases = [
            'an instructor of another class of the same program' => $siblingTeacher,
            'an instructor of the program who does not teach this class' => $onTheProgram,
            'a registrant' => $registrant,
            'a member with no relationship' => $this->member(null),
        ];
        foreach ($cases as $what => $person) {
            $this->assertRefused($session, $this->signedIn(person: $person)[1], $what);
        }

        [, $as] = $this->signedIn(person: $teacher);
        $this->setLinks($session, self::TWO, $as)->assertStatus(200);
    }

    public function test_a_former_instructor_and_the_instructor_after_attendance_is_submitted_set_no_more_and_the_events_role_still_does(): void
    {
        [$session, $teacher] = $this->taughtClass(1);
        [, $as] = $this->signedIn(person: $teacher);
        $this->setLinks($session, self::TWO, $as)->assertStatus(200);
        [$taken, $former] = $this->taughtClass(5);
        [, $formerAs] = $this->signedIn(person: $former);
        $this->teach($taken, [$this->people->withSignIn()]);

        $this->assertRefused($taken, $formerAs, 'a former instructor');

        // It has ended, so only the submitted attendance ends the instructor's reach before the organization's days pass.
        $this->travelTo($this->fresh($session)->ends_at->addMinutes(5));
        $this->setLinks($session, self::TWO, $this->signedIn(person: $teacher)[1])->assertStatus(200);
        [, $admin] = $this->signedIn(self::everyPermissionOf([Area::Events]));
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/submitAttendance', headers: $admin)->assertStatus(200);
        // Signed in again, so the second factor is live after the days travelled.
        $this->assertRefused($session, $this->signedIn(person: $teacher)[1], 'after attendance is submitted', 2);
        $this->setLinks($session, [self::TWO[0]], $admin)->assertStatus(200)->assertJsonPath('links', [self::TWO[0]]);
    }

    public function test_a_canceled_class_s_links_are_set_by_nobody(): void
    {
        [$session, $teacher] = $this->taughtClass();
        [, $as] = $this->signedIn(person: $teacher);
        $this->setLinks($session, self::TWO, $as)->assertStatus(200);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(SessionRepository::class)->cancel($session, 'The room flooded.'));

        $this->assertRefused($session, $as, 'the instructor of a canceled class', 2);
        [, $admin] = $this->signedIn(self::everyPermissionOf([Area::Events]));
        $this->setLinks($session, [], $admin)->assertStatus(409)->assertJsonPath('error.code', 'sessionCanceled');
        $this->assertSame(['Slides', 'Safety video'], $this->titles($session), 'They are kept.');
    }

    public function test_the_events_role_a_personal_token_of_the_instructor_and_a_key_each_set_them_and_a_lapsed_second_factor_is_asked_again(): void
    {
        [$session, $teacher] = $this->taughtSession();
        [, $admin] = $this->signedIn(self::everyPermissionOf([Area::Events]));
        $this->setLinks($session, [self::TWO[0]], $admin)->assertStatus(200)->assertJsonPath('links', [self::TWO[0]]);

        $lapsed = $this->callers->signedIn($teacher, secondFactor: false)['headers'];
        $this->setLinks($session, self::TWO, $lapsed)->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->signedIn(person: $teacher);
        $token = $this->callers->withPersonalToken($teacher)['headers'];
        $this->setLinks($session, self::TWO, $token)->assertStatus(200)->assertJsonPath('links', self::TWO);
        $key = KeysAlone::make($this->app, $this->people, [Permission::EventsSessionLinkEdit]);
        $this->setLinks($session, [self::TWO[1]], KeysAlone::headers($key))->assertStatus(200);

        $this->assertSame(['Safety video'], $this->titles($session));
        $entry = DB::table('audit_entries')->where('record_table', 'session_links')->orderByDesc('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame($key->key->public_id, $entry->actor_integration_key_id, 'The trail names the key.');
    }

    public function test_a_range_is_set_only_where_the_instructor_teaches_every_event_of_it_and_one_refusal_sets_none(): void
    {
        [$session, $teacher] = $this->taughtSession();
        [, $admin] = $this->signedIn(self::everyPermissionOf([Area::Events]));
        $made = (array) $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/repeat', ['recurrence' => ['frequency' => 'weekly', 'count' => 3]], [...$admin, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])->assertStatus(201)->json('items');
        $run = [$session, ...array_map(fn (array $one): Session => $this->stored(Session::class)->where('public_id', $one['id'])->sole(), $made)];
        $this->assertCount(3, $run);
        $this->assertTrue($this->app->make(SessionInstructors::class)->set($run[2], [$this->people->withSignIn()]));
        [, $as] = $this->signedIn(person: $teacher);

        $this->setLinks($session, self::TWO, $as, 'allSessions')->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')
            ->assertJsonPath('error.message', 'You don\'t teach every class of this run. Choose This event.');
        foreach ($run as $one) {
            $this->assertSame([], $this->titles($one), 'Nothing of the run changed.');
        }
        $this->setLinks($session, self::TWO, $as, 'thisSession')->assertStatus(200);
        $this->assertSame([['Slides', 'Safety video'], [], []], array_map($this->titles(...), $run));

        $this->assertTrue($this->app->make(SessionInstructors::class)->set($run[2], [$teacher]));
        $this->setLinks($run[1], [self::TWO[1]], $as, 'thisAndFollowing')->assertStatus(200);
        $this->assertSame([['Slides', 'Safety video'], ['Safety video'], ['Safety video']], array_map($this->titles(...), $run));
    }

    public function test_a_links_description_is_kept_without_its_end_spaces_answered_changed_alone_and_carried_to_a_repeat(): void
    {
        [$session] = $this->taughtSession();
        [, $admin] = $this->signedIn(self::everyPermissionOf([Area::Events]));
        $slicer = ['title' => 'Prusa Slicer', 'description' => 'The program that prepares a model for the printer.', 'url' => 'https://slicer.example.com/'];

        $this->setLinks($session, [[...$slicer, 'description' => ' The program that prepares a model for the printer.  ']], $admin)->assertStatus(200)->assertJsonPath('links', [$slicer]);
        $this->setLinks($session, [[...$slicer, 'description' => 'Prepares a model.']], $admin)->assertStatus(200)->assertJsonPath('links.0.description', 'Prepares a model.');
        $this->setLinks($session, [['title' => 'Prusa Slicer', 'description' => str_repeat('a', 201), 'url' => 'https://slicer.example.com/']], $admin)->assertStatus(400)
            ->assertJsonStructure(['error' => ['fields' => ['links.0.description']]]);

        $made = (array) $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/repeat', ['recurrence' => ['frequency' => 'weekly', 'count' => 2]], [...$admin, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])->assertStatus(201)->json('items');
        $this->assertSame([[[...$slicer, 'description' => 'Prepares a model.']]], self::withoutTags(array_map(static fn (array $one): mixed => $one['links'], $made)), 'A repeat carries the description.');
    }

    public function test_a_repeat_takes_the_links_of_the_event_it_copies_within_its_run_and_an_event_started_from_another_takes_none(): void
    {
        [$session, $teacher] = $this->taughtSession();
        [$other] = $this->taughtSession(12);
        [, $admin] = $this->signedIn(self::everyPermissionOf([Area::Events]));
        $this->setLinks($session, self::TWO, $admin)->assertStatus(200);
        $this->setLinks($other, [self::TWO[1]], $admin)->assertStatus(200);

        $made = (array) $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/repeat', ['recurrence' => ['frequency' => 'weekly', 'count' => 3]], [...$admin, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])->assertStatus(201)->json('items');
        $this->assertSame([self::TWO, self::TWO], array_map(static fn (array $one): mixed => $one['links'], $made), 'Each repeat lists the links of the event it copies.');
        $this->assertSame(['Safety video'], $this->titles($other), 'Another event is left as it is.');

        // The links are the class's: they stay when its instructors change, and the new instructor sets them.
        $successor = $this->people->withSignIn();
        $this->assertTrue($this->app->make(SessionInstructors::class)->set($session, [$successor]));
        $this->assertSame(['Slides', 'Safety video'], $this->titles($session));
        $this->setLinks($session, [self::TWO[0]], $this->signedIn(person: $successor)[1])->assertStatus(200);
        $this->assertRefused($session, $this->signedIn(person: $teacher)[1], 'the instructor taken off', 1);

        $started = $this->callOperationFromRead('POST', '/api/v1/programs/'.$this->programOf($session)->public_id.'/sessions', ['fromSessionId' => $session->public_id, 'startsAt' => self::iso($this->at(40)), 'endsAt' => self::iso($this->at(40, 20)), 'areas' => [['areaId' => $this->firstAreaId($session)]]], [...$admin, 'Idempotency-Key' => 'event-'.$this->unknownId()->value])->assertStatus(201);
        $started->assertJsonPath('links', []);
        $this->assertSame([], $this->titles($this->stored(Session::class)->where('public_id', $started->json('id'))->sole()));
    }

    /**
     * That setting a session's links is refused naming a permission, exactly as for a session that does not exist,
     * and changes none of them.
     *
     * @param  Session  $session  The session.
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $who  Who calls, for a failure's words.
     * @param  ?int  $count  How many links the session lists, which stay; null to read them before.
     */
    private function assertRefused(Session $session, array $as, string $who, ?int $count = null): void
    {
        $before = $this->titles($session);
        if ($count !== null) {
            $this->assertCount($count, $before, $who);
        }
        $missing = $this->callOperationFromRead('PUT', '/api/v1/sessions/'.$this->unknownId()->value.'/links', ['links' => []], $as);
        $refused = $this->answered($this->setLinks($session, [['title' => 'Elsewhere', 'description' => '', 'url' => 'https://elsewhere.example.com/']], $as), 403, $who)->assertJsonPath('error.code', 'permissionMissing');
        $this->answered($missing, 403, $who.', no event');
        $this->assertSame(array_diff_key((array) $missing->json('error'), ['requestId' => true]), array_diff_key((array) $refused->json('error'), ['requestId' => true]), $who.': the same refusal as an event that does not exist.');
        $this->assertSame($before, $this->titles($session), $who.': nothing changed.');
    }

    /**
     * The titles of a session's links as stored, in order.
     *
     * @param  Session  $session  The session.
     * @return list<string>
     */
    private function titles(Session $session): array
    {
        return array_values(array_map(strval(...), $this->stored(SessionLink::class)->where('session_id', $session->id)->orderBy('position')->pluck('title')->all()));
    }

    /**
     * A moment as the API writes it.
     *
     * @param  \DateTimeImmutable  $at  The moment.
     */
    private static function iso(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
