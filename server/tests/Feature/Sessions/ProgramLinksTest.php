<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramLink;
use App\Models\Sessions\Session;
use App\Services\Programs\ProgramInstructors;
use App\Support\Contract\AtMost;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * The links a program lists of its own: whoever manages programs sets them whole, audited and announced nowhere, a
 * session and a registration answer them as `programLinks` exactly to whom the session's own links are given, and a
 * repeat copies none (EVT-11).
 */
final class ProgramLinksTest extends InstructorSessionActsTestCase
{
    /** Two links, as an admin sends them. */
    private const array TWO = [
        ['title' => 'Safety video', 'description' => '', 'url' => 'https://video.example.com/watch/program-safety'],
        ['title' => 'Read before coming', 'description' => '', 'url' => 'https://wiki.example.com/before-you-come'],
    ];

    public function test_whoever_manages_programs_sets_them_whole_past_twenty_audited_and_announced_nowhere(): void
    {
        [$session] = $this->taughtSession();
        $program = $this->programOf($session);
        [, $admin] = $this->signedIn(self::everyPermissionOf([Area::Events]));
        $hooks = DB::table('hook_outbox')->count();
        $many = array_map(static fn (int $at): array => ['title' => 'Page '.$at, 'description' => '', 'url' => 'https://wiki.example.com/page-'.$at], range(1, 21));

        $this->setProgramLinks($program, $many, $admin)->assertStatus(200)->assertJsonPath('links', $many);
        $this->setProgramLinks($program, [self::TWO[1], ['title' => 'Plans', 'description' => '', 'url' => 'HTTPS://Files.Example.COM/plans one.pdf']], $admin)->assertStatus(200)
            ->assertJsonPath('links', [self::TWO[1], ['title' => 'Plans', 'description' => '', 'url' => 'https://files.example.com/plans%20one.pdf']]);
        $this->assertSame(['Read before coming', 'Plans'], $this->titles($program));
        $entry = DB::table('audit_entries')->where('record_table', 'program_links')->orderByDesc('sequence')->first();
        $this->assertNotNull($entry, 'Each change is in the audit trail.');
        $this->setProgramLinks($program, [], $admin)->assertStatus(200)->assertJsonPath('links', []);
        $this->assertSame([], $this->titles($program));
        $this->assertSame($hooks, DB::table('hook_outbox')->count(), 'Nothing is announced.');

        $this->setProgramLinks($program, [['title' => 'Slides', 'description' => '', 'url' => 'javascript:alert(1)']], $admin)->assertStatus(400)
            ->assertJsonPath('error.fields', ['links.0.url' => 'Enter a web address that starts with http:// or https://.']);
        $this->setProgramLinks($program, [self::TWO[0]], $admin)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/programs/'.$program->public_id, headers: $admin)->assertStatus(200)->assertJsonPath('links', [self::TWO[0]]);
        $member = $this->callOperation('GET', '/api/v1/programs/'.$program->public_id, headers: $this->signedIn(person: $this->member(null))[1])->assertStatus(200);
        $this->assertArrayNotHasKey('links', (array) $member->json(), 'A person who does not manage programs is given none on the program.');
    }

    public function test_more_links_than_the_most_in_a_record_are_refused(): void
    {
        [$session] = $this->taughtSession();
        $program = $this->programOf($session);
        [, $admin] = $this->signedIn(self::everyPermissionOf([Area::Events]));
        $many = array_map(static fn (int $at): array => ['title' => 'Page '.$at, 'description' => '', 'url' => 'https://wiki.example.com/page-'.$at], range(1, AtMost::MOST_IN_RECORD + 1));

        $this->setProgramLinks($program, $many, $admin)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertSame([], $this->titles($program));
    }

    public function test_a_links_description_is_answered_on_the_program(): void
    {
        [$session] = $this->taughtSession();
        $program = $this->programOf($session);
        [, $admin] = $this->signedIn(self::everyPermissionOf([Area::Events]));
        $video = ['title' => 'Safety video', 'description' => 'Watch it before your first class.', 'url' => 'https://video.example.com/watch/program-safety'];

        $this->setProgramLinks($program, [$video], $admin)->assertStatus(200)->assertJsonPath('links', [$video]);

        $this->callOperation('GET', '/api/v1/programs/'.$program->public_id, headers: $admin)->assertStatus(200)->assertJsonPath('links', [$video]);
    }

    public function test_no_permission_an_instructor_holds_reaches_them_and_a_key_given_the_permission_sets_them(): void
    {
        [$session, $teacher] = $this->taughtClass();
        $program = $this->programOf($session);
        $onTheProgram = $this->people->withSignIn();
        $this->assertTrue($this->app->make(ProgramInstructors::class)->add(null, $program, $onTheProgram));

        foreach (['an instructor of its session' => $teacher, 'an instructor on its list' => $onTheProgram] as $who => $person) {
            $this->setProgramLinks($program, self::TWO, $this->signedIn(person: $person)[1])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
            $this->assertSame([], $this->titles($program), $who.': nothing changed.');
        }
        $key = KeysAlone::make($this->app, $this->people, [Permission::EventsProgramEdit]);
        $this->setProgramLinks($program, self::TWO, KeysAlone::headers($key))->assertStatus(200);
        $this->assertSame(['Safety video', 'Read before coming'], $this->titles($program));
        $entry = DB::table('audit_entries')->where('record_table', 'program_links')->orderByDesc('sequence')->first();
        $this->assertNotNull($entry);
        $this->assertSame($key->key->public_id, $entry->actor_integration_key_id, 'The trail names the key.');
    }

    public function test_a_session_and_a_registration_answer_them_to_whom_the_session_s_links_are_given_and_a_repeat_copies_none(): void
    {
        [$session, $teacher] = $this->taughtSession();
        $program = $this->programOf($session);
        [, $admin] = $this->signedIn(self::everyPermissionOf([Area::Events]));
        $this->setProgramLinks($program, self::TWO, $admin)->assertStatus(200);
        $registrant = $this->member(null);
        $this->registered($session, $registrant);

        foreach (['the person registered' => $this->signedIn(person: $registrant)[1], 'its instructor' => $this->signedIn(person: $teacher)[1], 'whoever reads every session' => $admin] as $who => $as) {
            $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertStatus(200)->assertJsonPath('programLinks', self::TWO)->assertJsonPath('links', []);
        }
        $stranger = $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $this->signedIn(person: $this->member(null))[1])->assertStatus(200);
        $this->assertArrayNotHasKey('programLinks', (array) $stranger->json(), 'A member not registered is given none.');
        $this->assertArrayNotHasKey('programLinks', (array) $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id)->assertStatus(200)->json(), 'A visitor is given none.');

        $items = (array) $this->callOperation('GET', '/api/v1/people/'.$registrant->public_id.'/registrations', headers: $this->signedIn(person: $registrant)[1])->assertStatus(200)->json('items');
        $rows = array_values(array_filter($items, static fn (mixed $item): bool => is_array($item) && $item['session']['id'] === $session->public_id));
        $this->assertCount(1, $rows);
        $this->assertSame(self::TWO, $rows[0]['programLinks'], 'A row of the person\'s registrations.');

        $rowsBefore = DB::table('program_links')->count();
        $made = (array) $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/repeat', ['recurrence' => ['frequency' => 'weekly', 'count' => 2]], [...$admin, 'Idempotency-Key' => 'repeat-'.self::idempotencyKey()])->assertStatus(201)->json('items');
        $this->assertSame([self::TWO], array_map(static fn (array $one): mixed => $one['programLinks'], $made), 'The repeat reads its program\'s links.');
        $this->assertSame($rowsBefore, DB::table('program_links')->count(), 'Nothing is copied.');
        $this->setProgramLinks($program, [self::TWO[0]], $admin)->assertStatus(200);
        $repeat = $this->stored(Session::class)->where('public_id', $made[0]['id'])->sole();
        $this->callOperation('GET', '/api/v1/sessions/'.$repeat->public_id, headers: $admin)->assertStatus(200)->assertJsonPath('programLinks', [self::TWO[0]]);
    }

    /**
     * Set a program's links whole, with the tag its read gives.
     *
     * @param  Program  $program  The program.
     * @param  list<array{title: string, url: string}>  $links  The links, whole.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function setProgramLinks(Program $program, array $links, array $as): TestResponse
    {
        return $this->callOperationFromRead('PUT', '/api/v1/programs/'.$program->public_id.'/links', ['links' => $links], $as);
    }

    /**
     * The titles of a program's links as stored, in order.
     *
     * @param  Program  $program  The program.
     * @return list<string>
     */
    private function titles(Program $program): array
    {
        return array_values(array_map(strval(...), $this->stored(ProgramLink::class)->where('program_id', $program->id)->orderBy('position')->pluck('title')->all()));
    }
}
