<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Models\Sessions\Session;
use App\Support\Sessions\PracticeIds;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * Who is told that a session is one of a repeating run (docs/design.md EVT-11, EVT-15): the full set, since it
 * widens what a caller learns. A caller who may set the session's links now (`yours.maySetLinks`), its instructor
 * on the whole answer and on the short one alike, and a caller who reads every session are given `inRun`, true for
 * the run's first session and for each repeat, and false for a session of no run; a visitor, a member not
 * registered, a person registered and a key that does not read every session are given nothing of a run, the field
 * left out. It is read from each session's own row, so a page of sessions makes no statement more for it.
 */
final class SessionInRunReadersTest extends InstructorSessionActsTestCase
{
    public function test_whoever_may_set_the_links_and_whoever_reads_every_event_are_told_it_is_of_a_run_and_nobody_else(): void
    {
        [$session, $teacher] = $this->taughtSession();
        [, $admin] = $this->signedIn(self::everyPermissionOf([Area::Events]));
        $repeat = $this->repeated($session, $admin)[0];
        $registrant = $this->member(null);
        $this->registered($session, $registrant);
        $asTeacher = $this->signedIn(person: $teacher)[1];

        $given = [
            'its instructor' => $asTeacher,
            'whoever reads every event' => $admin,
            'a key that reads every event' => KeysAlone::headers(KeysAlone::make($this->app, $this->people, [Permission::EventsSessionView, Permission::EventsSessionPublisherView])),
        ];
        foreach ($given as $who => $as) {
            $this->assertTrue($this->read($session, $as)->json('inRun'), $who.', the run\'s first event.');
            $this->assertTrue($this->read($repeat, $as)->json('inRun'), $who.', a repeat.');
        }
        $notGiven = [
            'a visitor' => [],
            'a member not registered' => $this->signedIn(person: $this->member(null))[1],
            'a person registered' => $this->signedIn(person: $registrant)[1],
            'a key that does not read every event' => KeysAlone::headers(KeysAlone::make($this->app, $this->people, [Permission::EventsSessionLinkEdit])),
        ];
        foreach ($notGiven as $who => $as) {
            foreach ([$session, $repeat] as $one) {
                $this->assertArrayNotHasKey('inRun', (array) $this->read($one, $as)->json(), $who);
            }
        }

        [$alone, $itsTeacher] = $this->taughtSession(12);
        $this->read($alone, $this->signedIn(person: $itsTeacher)[1])->assertJsonPath('inRun', false);
        $this->read($alone, $admin)->assertJsonPath('inRun', false);
    }

    public function test_the_class_s_instructor_outside_its_audience_is_told_and_nobody_else_outside_it(): void
    {
        $session = $this->membersClass(days: 6);
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);
        [, $admin] = $this->signedIn(self::everyPermissionOf([Area::Events]));
        $this->repeated($session, $admin);

        $this->read($session, $this->signedIn(person: $teacher)[1])->assertJsonPath('whole', true)->assertJsonPath('yours.maySetLinks', true)->assertJsonPath('inRun', true);
        $stranger = $this->read($session, $this->signedIn()[1])->assertJsonPath('whole', false);
        $this->assertArrayNotHasKey('inRun', (array) $stranger->json());
    }

    public function test_a_page_of_the_run_tells_its_instructor_with_no_statement_about_the_run(): void
    {
        [$session, $teacher] = $this->taughtSession();
        [, $admin] = $this->signedIn(self::everyPermissionOf([Area::Events]));
        $this->repeated($session, $admin);
        $asTeacher = $this->signedIn(person: $teacher)[1];
        $today = $this->at(0);
        $page = '/api/v1/sessions?from='.$today->modify('-1 day')->format('Y-m-d').'&until='.$today->modify('+60 days')->format('Y-m-d').'&instructorId='.$teacher->public_id;

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $items = (array) $this->callOperation('GET', $page, headers: $asTeacher)->assertStatus(200)->json('items');
            $statements = array_filter(DB::getQueryLog(), static fn (array $query): bool => str_contains((string) $query['query'], 'first_of_run_session_id'));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        // The instructor's practice session is listed beside the run on today (EVT-48), and is in no run.
        $run = array_filter($items, static fn (mixed $item): bool => is_array($item) && ! PracticeIds::is((string) $item['id']));
        $this->assertSame([true, true, true], array_values(array_map(static fn (array $item): mixed => $item['inRun'] ?? null, $run)));
        $this->assertSame([], array_values($statements), 'Nothing is read of the run but each event\'s own row.');
    }

    /**
     * Repeat a session twice more, weekly, by an admin, as the operation does.
     *
     * @param  Session  $session  The session.
     * @param  array<string, string>  $admin  The admin's headers.
     * @return list<Session> The repeats, in order.
     */
    private function repeated(Session $session, array $admin): array
    {
        $made = (array) $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/repeat', ['recurrence' => ['frequency' => 'weekly', 'count' => 3]], [...$admin, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])->assertStatus(201)->json('items');

        return array_values(array_map(fn (mixed $one): Session => $this->stored(Session::class)->where('public_id', is_array($one) ? $one['id'] : '')->sole(), $made));
    }

    /**
     * Read a session by its id, as a caller.
     *
     * @param  Session  $session  The session.
     * @param  array<string, string>  $as  The caller's headers; none for a visitor.
     * @return TestResponse<Response>
     */
    private function read(Session $session, array $as): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertStatus(200);
    }
}
