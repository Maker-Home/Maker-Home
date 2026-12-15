<?php

declare(strict_types=1);

namespace Tests\Feature\Sessions;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Enums\Sessions\SessionRegistration;
use App\Models\Sessions\Session;
use App\Models\Sessions\SessionInstructor;
use Illuminate\Support\Facades\DB;

/**
 * A class is not published without an instructor (docs/design.md EVT-18, EVT-11, EVT-15): publishing a
 * class nobody teaches is refused with what it lacks, under the key its instructors go by, and once
 * somebody teaches it, it is published; a session of an event needs nobody; the repeats of a published session
 * are taught by those who teach it and are published, and a published session whose instructor was taken
 * off since repeats nothing.
 */
final class ClassNeedsInstructorTest extends SessionsTestCase
{
    public function test_a_class_nobody_teaches_is_refused_publishing_until_somebody_teaches_it(): void
    {
        [, $as] = $this->signedIn([...self::everyPermissionOf([Area::Events]), Permission::MembersPersonView]);
        $program = $this->ground->twoPriceProgram($this->money(1000), $this->money(2000), $this->money(0));
        $session = $this->sessions->event('A class', [$this->ground->category()], self::elsewhere(), $this->at(5), ['programId' => $program->id], publish: false);
        $path = '/api/v1/sessions/'.$session->public_id;

        $this->callOperationFromRead('POST', $path.'/publish', null, $as)->assertStatus(422)
            ->assertJsonPath('error.code', 'sessionIncomplete')
            ->assertJsonPath('error.fields', ['instructors' => 'It needs an instructor.']);
        $this->assertNull($this->fresh($session)->published_at);

        $teacher = $this->people->person();
        $this->onProgramList($session, [$teacher]);
        $this->callOperationFromRead('PUT', $path.'/instructors', ['personIds' => [$teacher->public_id]], $as)->assertStatus(200);
        $this->callOperationFromRead('POST', $path.'/publish', null, $as)->assertStatus(200)->assertJsonPath('state', 'published');
    }

    public function test_a_session_of_an_event_is_published_with_nobody_teaching_it(): void
    {
        [, $as] = $this->admin();
        $session = $this->sessions->event('A meetup', [$this->ground->category()], self::elsewhere(), $this->at(5), ['registration' => SessionRegistration::None], publish: false);

        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/publish', null, $as)->assertStatus(200)->assertJsonPath('state', 'published');
        $this->assertFalse($this->stored(SessionInstructor::class)->where('session_id', $session->id)->exists());
    }

    public function test_the_repeats_of_a_published_class_are_taught_by_its_instructors_and_one_nobody_teaches_repeats_nothing(): void
    {
        [, $as] = $this->admin();
        $program = $this->ground->twoPriceProgram($this->money(1000), $this->money(2000), $this->money(0));
        $teacher = $this->people->person();
        $session = $this->sessions->event('A class', [$this->ground->category()], self::elsewhere(), $this->at(5), ['programId' => $program->id], instructors: [$teacher]);
        $path = '/api/v1/sessions/'.$session->public_id.'/repeat';

        $repeats = (array) $this->callOperationFromRead('POST', $path, ['recurrence' => ['frequency' => 'weekly', 'count' => 3]], [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])
            ->assertStatus(201)->json('items');
        $this->assertCount(2, $repeats);
        foreach ($repeats as $repeat) {
            $this->assertSame('published', $repeat['state']);
            $made = $this->stored(Session::class)->where('public_id', $repeat['id'])->firstOrFail();
            $this->assertSame([$teacher->id], $this->stored(SessionInstructor::class)->where('session_id', $made->id)->pluck('person_id')->all());
        }

        // The run is extended from its last session, whose instructor is taken off.
        $last = $this->stored(Session::class)->where('public_id', $repeats[1]['id'])->firstOrFail();
        $this->sessions->withoutInstructors($last);
        $before = DB::table('sessions')->count();
        $this->callOperationFromRead('POST', '/api/v1/sessions/'.$last->public_id.'/repeat', ['recurrence' => ['frequency' => 'weekly', 'count' => 3]], [...$as, 'Idempotency-Key' => 'repeat-'.$this->unknownId()->value])
            ->assertStatus(422)->assertJsonPath('error.code', 'sessionIncomplete')
            ->assertJsonPath('error.message', 'You can\'t repeat this class until it has an instructor.')
            ->assertJsonPath('error.fields', ['instructors' => 'It needs an instructor.']);
        $this->assertSame($before, DB::table('sessions')->count());
    }
}
