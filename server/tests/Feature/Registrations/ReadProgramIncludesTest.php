<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Models\Programs\Program;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The read of a program takes `include` (docs/design.md API-25, R577, R579, EVT-1): its coming sessiones, the first
 * page of listProgramSessions, the soonest first, which goes on from its cursor; given to a caller who reads every
 * event and left out of everything for a member who reads the program as its audience; a call without `include`
 * carries none of the three fields; and an answer with them is not stored.
 */
final class ReadProgramIncludesTest extends AttendanceTestCase
{
    public function test_a_caller_who_reads_every_event_is_given_the_coming_classes_soonest_first_and_a_call_without_include_carries_none(): void
    {
        $later = $this->aClass(days: 10);
        $program = $this->programOf($later);
        $sooner = $this->aClass(days: 3, programId: $program->public_id);
        $this->aClass(days: 5);
        [, $as] = $this->signedIn([Permission::EventsProgramView, Permission::EventsSessionView]);

        $plain = $this->read($program, $as)->assertStatus(200);
        $response = $this->read($program, $as, 'sessions')->assertStatus(200);
        $list = $this->callOperation('GET', '/api/v1/programs/'.$program->public_id.'/sessions?returnTotalSize=true&limit=20', headers: $as)->assertStatus(200);

        $this->assertSame(['sessions'], $response->json('includable'));
        $this->assertSame([], $response->json('includeWaiting'));
        $this->assertSame([$sooner->public_id, $later->public_id], array_column((array) $response->json('included.sessions.items'), 'id'), 'Its own classes, the soonest first.');
        $this->assertSame([$list->json('items'), $list->json('nextCursor'), $list->json('totalSize')], [$response->json('included.sessions.items'), $response->json('included.sessions.nextCursor'), $response->json('included.sessions.totalSize')], 'The classes are their list\'s first page, with its total.');
        foreach (['included', 'includable', 'includeWaiting'] as $field) {
            $this->assertArrayNotHasKey($field, (array) $plain->json(), "The read without include carries no {$field}.");
        }
        $this->assertSame((array) $plain->json(), array_diff_key((array) $response->json(), array_flip(['included', 'includable', 'includeWaiting'])), 'The program is the same with includes.');
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_a_member_who_reads_the_program_is_offered_none_and_refused_the_list(): void
    {
        $program = $this->programOf($this->aClass());
        [, $as] = $this->signedIn(person: $this->member(null));

        $response = $this->read($program, $as, 'sessions')->assertStatus(200);

        $this->assertSame([[], [], []], [$response->json('includable'), (array) $response->json('included'), $response->json('includeWaiting')]);
        $this->callOperation('GET', '/api/v1/programs/'.$program->public_id.'/sessions', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_a_name_the_program_does_not_declare_is_malformed(): void
    {
        [, $as] = $this->signedIn([Permission::EventsProgramView]);

        $this->read($this->programOf($this->aClass()), $as, 'registrations')->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['include']]]);
    }

    /**
     * Read a program, with `include` where it is given.
     *
     * @param  Program  $program  The program.
     * @param  array<string, string>  $headers  Who calls.
     * @param  ?string  $include  What `include` sends; null sends none.
     * @return TestResponse<Response>
     */
    private function read(Program $program, array $headers, ?string $include = null): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/programs/'.$program->public_id.($include === null ? '' : '?include='.$include), headers: $headers);
    }
}
