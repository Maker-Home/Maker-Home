<?php

declare(strict_types=1);

namespace Tests\Feature\ClassDemand;

use App\Enums\Catalogue\Permission;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\ClassDemand\ClassDemand;
use App\Services\ClassDemand\ClassDemandTaskList;
use App\Services\Events\EventRepository;
use App\Support\ClassDemand\ClassDemandSettings;
use App\Support\Tasks\TaskDetails;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\ApiTestCase;

/**
 * The numbers of a course's demand (docs/design.md EVT-20, EVT-18, REP-10, CERT-8, P6), each worked out
 * when asked: the people who want it, each once, those who asked and, while no class of it is coming and
 * the setting that counts them is on, the holders due for renewal or expired in a certification it
 * refreshes; the days and the times asked for; the places on the waiting lists of its coming classes;
 * its last classes that have started, how many began with a place still waiting and when the last began;
 * and the two flags at each setting. The demand of a page of ten courses is read in the same statements
 * however many requests, classes and holders, with the expiring holders counted or not.
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class ClassDemandNumbersTest extends ClassDemandTestCase
{
    /** The figures of the certification refreshed: a period of 60 days, renewal open for its last 30, renewable for 20 days after. */
    private const array FIGURES = ['validityDays' => 60, 'renewalOpensDays' => 30, 'renewableDaysAfterExpiry' => 20];

    #[Group('slow')]
    public function test_a_person_who_asked_and_whose_certification_is_expiring_is_counted_once_and_holders_only_while_no_class_is_coming(): void
    {
        $course = $this->demandCourse();
        $certification = $this->refreshedBy($course, $this->keeperOf());
        // Days of a period of 60 with renewal open for its last 30 and renewable for 20 after, granted on
        // days 0, 30, 50 and 75, stand on day 100 lapsed, expired, due for renewal and current.
        $lapsed = $this->people->person();
        $this->grantTo($this->keeperOf(), $lapsed, $certification);
        $this->travel(30)->days();
        $this->grantTo($this->keeperOf(), $this->people->person(), $certification);
        $this->travel(20)->days();
        $both = $this->people->withSignIn();
        $this->grantTo($this->keeperOf(), $both, $certification);
        $this->grantTo($this->keeperOf(), $this->people->person(), $certification);
        $this->travel(25)->days();
        $this->grantTo($this->keeperOf(), $this->people->person(), $certification);
        $this->travel(25)->days();
        [, $bothAs] = $this->signedIn(person: $both);
        $this->callOperationFromRead('POST', '/api/v1/people/'.$both->public_id.'/classRequests', ['courseId' => $course->public_id], [...$bothAs, 'Idempotency-Key' => 'ask-'.$this->unknownId()->value])->assertStatus(201);
        $this->asked($course);

        $taskList = $this->app->make(ClassDemandTaskList::class);

        $demand = $this->demandOf($course);
        $this->assertSame([2, 0, 2, false], [$demand['requestCount'], $demand['expiringCount'], $demand['total'], $demand['needsTeacher']], 'While the setting is off, only the two who asked want it.');
        $this->assertNull($taskList->find($course->publicId()), 'Two are below the threshold of three.');
        $this->settings->set(ClassDemandSettings::COUNTS_EXPIRING, true);
        $demand = $this->demandOf($course);

        $this->assertSame([2, 3, 4, true], [$demand['requestCount'], $demand['expiringCount'], $demand['total'], $demand['needsTeacher']], 'Two asked; the holder who also asked, one due and one expired are expiring; four people want it.');
        $this->assertInstanceOf(TaskDetails::class, $taskList->find($course->publicId()));
        $this->classIn($course, 48);
        $demand = $this->demandOf($course);
        $this->assertSame([0, $demand['requestCount']], [$demand['expiringCount'], $demand['total']], 'While a class is coming, the holders are not counted.');
    }

    public function test_each_day_and_time_counts_the_requests_that_named_it_and_one_that_named_none_counts_for_every_one(): void
    {
        $course = $this->demandCourse();
        $this->asked($course, ['weekdays' => ['monday', 'friday'], 'timesOfDay' => ['evening']]);
        $this->asked($course, ['weekdays' => ['friday'], 'timesOfDay' => ['morning', 'evening']]);
        $this->asked($course);

        $demand = $this->demandOf($course);

        $this->assertSame(['monday' => 2, 'tuesday' => 1, 'wednesday' => 1, 'thursday' => 1, 'friday' => 3, 'saturday' => 1, 'sunday' => 1], ApiTestCase::withoutTags($demand['weekdays']));
        $this->assertSame(['morning' => 2, 'afternoon' => 1, 'evening' => 3], ApiTestCase::withoutTags($demand['timesOfDay']));
    }

    public function test_it_needs_a_teacher_at_the_threshold_with_no_class_coming(): void
    {
        $course = $this->demandCourse();
        $this->asked($course);
        $this->asked($course);
        $this->assertFalse($this->demandOf($course)['needsTeacher'], 'Two are below the threshold of three.');

        $this->asked($course);
        $this->assertSame([3, true], [$this->demandOf($course)['total'], $this->demandOf($course)['needsTeacher']]);
        $this->settings->set(ClassDemandSettings::THRESHOLD, 4);
        $this->assertFalse($this->demandOf($course)['needsTeacher']);
        $this->settings->set(ClassDemandSettings::THRESHOLD, 3);

        $class = $this->classIn($course, 48);
        $this->assertFalse($this->demandOf($course)['needsTeacher'], 'A class is coming.');
        $this->assertInstanceOf(Event::class, $this->app->make(EventRepository::class)->cancel($class, 'The instructor is ill.'));
        $this->assertTrue($this->demandOf($course)['needsTeacher'], 'Once the class is canceled, none is coming.');
    }

    public function test_the_waiting_list_count_is_of_the_places_on_the_coming_classes(): void
    {
        $course = $this->demandCourse();
        $this->filledClass($course, 24, 2);
        $this->filledClass($course, 48, 1);
        $this->filledClass($this->demandCourse(), 24, 1);

        $this->assertSame(3, $this->demandOf($course)['waitlistCount']);
        $this->travel(30)->hours();
        $this->assertSame(1, $this->demandOf($course)['waitlistCount'], 'The class that started is not coming.');
    }

    public function test_its_last_classes_and_whether_it_is_meeting_demand_follow_each_setting(): void
    {
        $course = $this->demandCourse();
        $this->assertSame([0, 0, null, false], $this->recentOf($course), 'A course never taught.');
        $this->filledClass($course, 24, 1);
        $this->filledClass($course, 48, 0);
        $last = $this->filledClass($course, 72, 1);
        $this->filledClass($course, 240, 1);
        $this->travel(80)->hours();
        $lastStart = CarbonImmutable::parse($this->app->make(EventRepository::class)->meetingsOf([$last])[$last->id][0]->starts_at)->utc()->format('Y-m-d\TH:i:s\Z');

        $atTwo = $this->recentOf($course);
        $this->assertSame([3, 2, $lastStart, true], $atTwo, 'Three started, two with a place waiting, at the setting of two.');
        $this->settings->set(ClassDemandSettings::CLASSES_WAITING, 3);
        $atThree = $this->recentOf($course);
        $this->assertFalse($atThree[3]);
        $this->settings->set(ClassDemandSettings::CLASSES_WAITING, 1);
        $this->settings->set(ClassDemandSettings::CLASSES, 1);
        $this->assertSame([1, 1, $lastStart, true], $this->recentOf($course));
        $this->settings->set(ClassDemandSettings::CLASSES, 2);
        $this->settings->set(ClassDemandSettings::CLASSES_WAITING, 2);
        $this->assertSame([2, 1, $lastStart, false], $this->recentOf($course), 'Of the last two, one began with a place waiting.');
    }

    public function test_a_place_that_left_before_the_start_is_not_waiting_at_it(): void
    {
        $course = $this->demandCourse();
        $this->settings->set(ClassDemandSettings::CLASSES_WAITING, 1);
        $event = $this->classIn($course, 24);
        $this->registrations->registered($event, $this->member());
        $this->work();
        [, $as] = $this->signedIn(person: $this->member());
        $place = (string) $this->join($event, ['quantity' => 1], $as)->assertStatus(201)->json('id');
        $this->callOperationFromRead('DELETE', '/api/v1/eventWaitlistEntries/'.$place, headers: $as)->assertSuccessful();
        $this->travel(30)->hours();

        $this->assertSame([1, 0, false], [$this->recentOf($course)[0], $this->recentOf($course)[1], $this->recentOf($course)[3]]);
    }

    public function test_a_class_that_started_but_is_published_only_after_now_is_not_among_its_last_classes(): void
    {
        $course = $this->demandCourse();
        $this->settings->set(ClassDemandSettings::CLASSES_WAITING, 1);
        $event = $this->filledClass($course, 24, 1);
        $this->travel(30)->hours();
        $this->assertSame([1, 1, true], [$this->recentOf($course)[0], $this->recentOf($course)[1], $this->recentOf($course)[3]], 'Published before it started, it is counted.');
        $event->published_at = CarbonImmutable::now()->addHour();
        DB::transaction(static fn (): bool => $event->save());

        $this->assertSame([0, 0, false], [$this->recentOf($course)[0], $this->recentOf($course)[1], $this->recentOf($course)[3]], 'Published after now, it is not yet one of them.');
    }

    public function test_the_demand_of_a_page_of_ten_courses_is_read_in_the_same_statements_however_many_requests_classes_and_holders(): void
    {
        $courses = [];
        for ($made = 0; $made < 10; $made++) {
            $courses[] = $this->demandCourse();
        }
        $demand = $this->app->make(ClassDemand::class);
        // Whether the offers to teach are kept yet is asked once, before the first read.
        $demand->of($courses);
        $before = $this->statementsOf(static fn (): array => $demand->of($courses));

        $keeper = $this->keeperOf();
        foreach (array_slice($courses, 0, 3) as $course) {
            $this->asked($course);
            $this->asked($course);
            // The class is filled before the course becomes a refresher, since only holders register for one.
            $this->filledClass($course, 24, 1);
            $certification = $this->refreshedBy($course, $keeper);
            $this->grantTo($keeper, $this->people->person(), $certification);
            $this->grantTo($keeper, $this->people->person(), $certification);
        }
        $read = [];
        $after = $this->statementsOf(static function () use ($demand, $courses, &$read): void {
            $read = $demand->of($courses);
        });

        $this->settings->set(ClassDemandSettings::COUNTS_EXPIRING, true);
        $counting = $this->statementsOf(static fn (): array => $demand->of($courses));

        $this->assertCount(10, $read);
        $this->assertSame(2, $read[$courses[0]->id]->requestCount);
        $this->assertSame([$before, $before], [$after, $counting], 'The same statements with the expiring holders left out and with them counted.');
    }

    /**
     * Of a course's last classes, how many are looked at, how many began with a place waiting, when the
     * last began as the course's last class says, and whether it is not meeting demand.
     *
     * @param  Course  $course  The course.
     * @return array{0: mixed, 1: mixed, 2: mixed, 3: mixed}
     */
    private function recentOf(Course $course): array
    {
        $read = (array) $this->callOperation('GET', '/api/v1/courses/'.$course->public_id, headers: $this->demandAdmin())->assertStatus(200)->json();
        $demand = (array) $read['demand'];
        $last = $read['lastClass'] ?? null;

        return [$demand['recentClassCount'], $demand['recentClassesWaiting'], is_array($last) ? $last['startsAt'] : null, $demand['notMeetingDemand']];
    }

    /**
     * An admin who defines and grants certifications and reads the courses, and the header that names them.
     *
     * @return array<string, string>
     */
    private function keeperOf(): array
    {
        return $this->signedIn([Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate, Permission::CertificationsCertificationView, Permission::CertificationsCertificationHoldingCreate, Permission::EventsCourseView, Permission::MembersPersonView, Permission::MembersPersonPhotoView])[1];
    }

    /**
     * A certification that a course refreshes, through the operation.
     *
     * @param  Course  $course  The course.
     * @param  array<string, string>  $as  Who defines it.
     * @return string Its id.
     */
    private function refreshedBy(Course $course, array $as): string
    {
        return (string) $this->callOperationFromRead('POST', '/api/v1/certifications', ['name' => 'Refreshed '.$this->unknownId()->value, ...self::FIGURES, 'refresherCourseId' => $course->public_id, 'renewalMethods' => ['refresherCourse', 'grant']], $as)->assertStatus(201)->json('id');
    }

    /**
     * Grant a person a certification by hand, through the operation.
     *
     * @param  array<string, string>  $as  Who grants it.
     * @param  Person  $person  The person.
     * @param  string  $certificationId  The certification.
     */
    private function grantTo(array $as, Person $person, string $certificationId): void
    {
        $this->callOperationFromRead('POST', '/api/v1/people/'.$person->public_id.'/certificationHoldings', ['certificationId' => $certificationId, 'note' => 'Checked one to one at the machine.'], $as)->assertStatus(200);
    }
}
