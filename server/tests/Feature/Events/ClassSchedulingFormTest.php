<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Contracts\Notifications\Notifier;
use App\Jobs\Events\SendClassScheduledNotice;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\Courses\CourseInstructors;
use App\Services\Courses\Courses;
use App\Services\Events\ClassScheduledNotice;
use App\Services\Events\EventDays;
use App\Services\Events\EventRepository;
use App\Services\Permissions\RoleGrantService;
use App\Support\ActedBy;
use App\Support\Events\CourseDetails;
use App\Support\Permissions\StartingRoles;
use App\Support\System\SystemSettings;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\MailingLists\QueuedJobWithId;
use Tests\Support\SignInPages\RecordingNotifier;

/**
 * What the form that schedules a class reads, the read of who is calling, and the notice to the events
 * role (docs/design.md EVT-11, POR-12, NTF-5): `readClassScheduling` answers a person's own courses and
 * the areas, and another person's id as one that names nobody; `schedulesClasses` says whether there is a
 * course to offer; and a class scheduled tells the holders of the events role, never the instructor, and
 * nobody once it is canceled.
 */
final class ClassSchedulingFormTest extends ClassSchedulingTestCase
{
    private const string FRONTEND = 'https://members.example.org';

    public function test_the_form_reads_the_courses_a_person_teaches_with_their_length_and_the_areas_and_nobody_else_s(): void
    {
        $shop = $this->ground->area('Wood shop');
        $this->ground->area('Old room', retired: true);
        $first = $this->course();
        $second = $this->course();
        $retired = $this->course();
        [$teacher, $as] = $this->instructorOf($first);
        $this->onTheList($second, $teacher);
        $this->onTheList($retired, $teacher);
        $this->app->make(Courses::class)->retire($this->courseRecord($retired));
        $this->course();

        $response = $this->callOperation('GET', '/api/v1/people/'.$teacher->public_id.'/classScheduling', headers: $as)->assertStatus(200);

        $expected = [$first, $second];
        usort($expected, static fn (CourseDetails $one, CourseDetails $other): int => [$one->name, $one->key] <=> [$other->name, $other->key]);
        $this->assertSame(array_map(static fn (CourseDetails $course): array => ['id' => $course->id, 'name' => $course->name, 'lengthSeconds' => 10800], $expected), self::withoutTags($response->json('courses')));
        $this->assertContains(['id' => $shop->id, 'name' => $shop->name], ApiTestCase::withoutTags($response->json('areas')));
        $this->assertNotContains('Old room', array_column((array) $response->json('areas'), 'name'));
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));

        $other = $this->people->withSignIn();
        $asOther = $this->live($other);
        $this->callOperation('GET', '/api/v1/people/'.$other->public_id.'/classScheduling', headers: $asOther)->assertStatus(200)->assertJsonPath('courses', [])->assertJsonPath('areas', []);
        $this->callOperation('GET', '/api/v1/people/'.$teacher->public_id.'/classScheduling', headers: $asOther)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_the_read_of_who_is_calling_says_whether_the_person_may_schedule_a_class(): void
    {
        $course = $this->course();
        [, $as] = $this->instructorOf($course);
        $nobody = $this->live($this->people->withSignIn());

        $this->callOperation('GET', '/api/v1/tokens/current', headers: $as)->assertStatus(200)->assertJsonPath('schedulesClasses', true)->assertJsonPath('teaching', false);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $nobody)->assertStatus(200)->assertJsonPath('schedulesClasses', false);
        $this->app->make(Courses::class)->retire($this->courseRecord($course));
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $as)->assertStatus(200)->assertJsonPath('schedulesClasses', false);
    }

    public function test_the_events_role_is_told_of_a_class_scheduled_and_the_instructor_is_not(): void
    {
        $notifier = $this->recording();
        $this->settings->set(SystemSettings::FRONTEND_ADDRESS, self::FRONTEND);
        $eventsAdmin = $this->eventsRoleHolder();
        $course = $this->course();
        $area = $this->ground->area('Wood shop');
        [$teacher, $as] = $this->instructorOf($course);
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->grantRole($teacher, $this->eventsRole(), null, ActedBy::system()));

        $id = (string) $this->schedule($course, ['meetings' => [['startsAt' => self::iso($this->at(5)), 'areas' => [['areaId' => $area->id]]]]], $as)->assertStatus(201)->json('id');
        $this->assertSame(1, $this->sendNotices());

        $toAdmin = array_values(array_filter($notifier->sent, static fn (array $sent): bool => $sent['key'] === ClassScheduledNotice::KEY && $sent['target']->recipient->person?->id === $eventsAdmin->id));
        $this->assertCount(1, $toAdmin);
        $values = $toAdmin[0]['target']->parameters;
        $this->assertSame([$teacher->display_name, $course->name, $area->name, self::FRONTEND.'/admin/events/'.$id], [$values['person'], $values['class'], $values['area'], $values['link']]);
        $this->assertStringContainsString(' at ', $values['when']);
        $this->assertSame($this->app->make(EventDays::class)->local($this->at(5)->modify('+3 hours'))->format('l j F \\a\\t g:i a'), $values['until'], 'It says when the class\'s last meeting ends.');
        $this->assertSame([], array_values(array_filter($notifier->sent, static fn (array $sent): bool => $sent['target']->recipient->person?->id === $teacher->id)), 'It is no notice to the instructor.');
    }

    public function test_a_class_canceled_before_the_notice_goes_tells_nobody(): void
    {
        $notifier = $this->recording();
        $this->eventsRoleHolder();
        $course = $this->course();
        [, $as] = $this->instructorOf($course);
        $id = (string) $this->schedule($course, ['meetings' => [['startsAt' => self::iso($this->at(5)), 'areas' => [['areaId' => $this->ground->area()->id]]]]], $as)->assertStatus(201)->json('id');

        $this->app->make(EventRepository::class)->cancel($this->stored(Event::class)->where('public_id', $id)->sole(), 'The room is closed.');
        $this->sendNotices();

        $this->assertSame([], array_values(array_filter($notifier->sent, static fn (array $sent): bool => $sent['key'] === ClassScheduledNotice::KEY)));
    }

    /**
     * Record what the notifier is handed.
     */
    private function recording(): RecordingNotifier
    {
        $notifier = new RecordingNotifier;
        $this->swap(Notifier::class, $notifier);

        return $notifier;
    }

    /**
     * Put a person on a course's list of instructors.
     *
     * @param  CourseDetails  $course  The course.
     * @param  Person  $person  The person.
     */
    private function onTheList(CourseDetails $course, Person $person): void
    {
        $this->assertTrue($this->app->make(CourseInstructors::class)->add(null, $this->courseRecord($course), $person));
    }

    /**
     * The events role, a starting role.
     */
    private function eventsRole(): Role
    {
        return $this->stored(Role::class)->where('starting_key', StartingRoles::keyOf(StartingRoles::EVENTS))->whereNull('retired_at')->sole();
    }

    /**
     * A person with a sign-in who holds the events role.
     */
    private function eventsRoleHolder(): Person
    {
        $person = $this->people->withSignIn();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->grantRole($person, $this->eventsRole(), null, ActedBy::system()));

        return $person;
    }

    /**
     * Run each notice of a class scheduled that was pushed, as a worker would, and take it off the queue.
     *
     * @return int How many were run.
     */
    private function sendNotices(): int
    {
        $run = 0;
        foreach (DB::table('jobs')->where('payload', 'like', '%SendClassScheduledNotice%')->orderBy('id')->get() as $row) {
            $command = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? '';
            $job = is_string($command) ? unserialize($command, ['allowed_classes' => [SendClassScheduledNotice::class]]) : null;
            DB::table('jobs')->where('id', $row->id)->delete();
            if (! $job instanceof SendClassScheduledNotice) {
                continue;
            }
            $job->setJob(new QueuedJobWithId('job-'.$this->unknownId()->value));
            $this->actors->actingAs(FakeActorContext::job('queuedJob:sendClassScheduledNotice'), function () use ($job): bool {
                $this->app->call([$job, 'handle']);

                return true;
            });
            $run++;
        }

        return $run;
    }
}
