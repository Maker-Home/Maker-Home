<?php

declare(strict_types=1);

namespace Tests\Feature\DirectorySyncs;

use App\Enums\Catalogue\Permission;
use App\Models\Courses\Course;
use App\Models\DirectorySyncs\DirectorySync;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Services\Courses\Courses;
use App\Services\Registrations\AttendanceSubmissions;
use App\Services\Registrations\CheckIns;
use App\Services\Registrations\Completions;
use App\Support\ActedBy;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Database\Fixtures\EventFixture;
use Database\Fixtures\RegistrationFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\Events\SetUpForEvents;
use Tests\Support\Integrations\FakeMessageTransportPlugin;

/**
 * A course's channel (docs/design.md SLK-12, EVT-10): a directory sync that follows the people who
 * completed one course adds each from the submission of the attendance that made their completion take
 * effect, and removes nobody, since the set only grows; its answer says so.
 */
final class CourseDirectorySyncTest extends DirectorySyncsTestCase
{
    public function test_a_course_s_channel_adds_whoever_completed_it_and_removes_nobody(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesChatChannelView, Permission::MessagesDirectorySyncCreate, Permission::MessagesDirectorySyncDelete]);
        $chat = $this->keeper();
        $ground = $this->app->make(SetUpForEvents::class);
        $events = $this->app->make(EventFixture::class);
        $facts = $ground->twoPriceCourse($events->money(0), $events->money(0), $events->money(0));
        $course = $this->app->make(Courses::class)->record($facts->id);
        $this->assertInstanceOf(Course::class, $course);
        DB::transaction(static function () use ($course): void {
            $course->agreements_asked = false;
            $course->save();
        });
        $class = $events->twoPriceClass($ground->area(), $ground->category(), $facts, CarbonImmutable::now()->addDays(2)->setTime(16, 0)->toDateTimeImmutable());
        $admin = $this->people->withSignIn();
        $completer = $this->people->person();
        $completerAccount = $this->tieChat($completer, $chat);
        $before = $this->people->person();
        $beforeAccount = $this->tieChat($before, $chat);
        $place = $this->place([FakeMessageTransportPlugin::OWN_ACCOUNT, $beforeAccount]);

        $this->callOperation('POST', '/api/v1/directorySyncs', ['pluginId' => $chat->id->value, 'peopleSet' => ['set' => 'completedCourse', 'recordId' => $course->public_id], 'place' => $place], [...$as, 'Idempotency-Key' => 'channel-'.$this->unknownId()->value])
            ->assertStatus(201)->assertJsonPath('peopleSet', ['set' => 'completedCourse', 'record' => ['id' => $course->public_id, 'name' => $course->name]])->assertJsonPath('removesPeople', false);
        $channel = (new DirectorySync)->newQuery()->where('place', $place)->sole();
        $this->assertInstanceOf(DirectorySync::class, $channel);
        $this->complete($class, $completer, $admin);

        $this->syncOnce($channel);

        $expected = [FakeMessageTransportPlugin::OWN_ACCOUNT, $beforeAccount, $completerAccount];
        sort($expected);
        $this->assertSame($expected, $this->membersOf($place), 'Who completed is added, and who was there before stays.');
        $this->assertSame(0, $this->kept->removals);
    }

    /**
     * Register a person for a class by an admin, check them in and mark them completed at its one meeting,
     * and submit its attendance.
     *
     * @param  Event  $class  The class.
     * @param  Person  $person  Who completes it.
     * @param  Person  $admin  The admin who registers, marks and submits.
     */
    private function complete(Event $class, Person $person, Person $admin): void
    {
        $registration = $this->app->make(RegistrationFixture::class)->byAdmin($class, $person, $admin);
        $meeting = (new EventMeeting)->newQuery()->where('event_id', $class->id)->sole();
        $this->assertInstanceOf(EventMeeting::class, $meeting);
        $this->travelTo(CarbonImmutable::instance($meeting->starts_at)->addMinutes(30));
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(CheckIns::class)->checkIn($class, $registration, $meeting, false, true, ActedBy::system()));
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Completions::class)->set($registration, null, ActedBy::person($admin), true));
        $this->assertInstanceOf(Event::class, $this->app->make(AttendanceSubmissions::class)->submit($class, ActedBy::person($admin)));
    }
}
