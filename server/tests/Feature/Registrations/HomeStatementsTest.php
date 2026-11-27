<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Console\Commands\Test\FrontendCredentials;
use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\RenewalMethod;
use App\Enums\Events\WaitlistMode;
use App\Models\Certifications\Certification;
use App\Models\Courses\Course;
use App\Models\People\Person;
use App\Services\Certifications\Certifications;
use App\Services\Courses\CourseCertifications;
use App\Services\Courses\Courses;
use App\Support\Certifications\CertificationFacts;
use App\Support\EventGround\AreaFacts;
use App\Support\EventGround\CourseFacts;
use App\Support\EventGround\WaitlistSettings;
use Carbon\CarbonImmutable;
use Database\Fixtures\EventFixture;
use Database\Fixtures\FrontendFixture;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;

/**
 * What the member's home costs the server (P6, SEC-21, EVT-2): each call the home makes, made as the
 * frontend makes it, with its key beside the person's token, reads each fact once for the request, so
 * the sign-in session's last use is read once and written once whatever the call asks, and each call
 * runs no more statements than it does now, for an admin with All permissions, a member who teaches and
 * registers, and an instructor. The lists of events run as many statements for a month of fifty classes
 * as for ten. The month holds the classes of the test's own category only, whatever other tests left.
 *
 * Its test takes seconds and is in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class HomeStatementsTest extends WaitlistTestCase
{
    /**
     * The most statements each call of the home runs, for each caller, at ten classes and at fifty.
     *
     * @var array<string, int>
     */
    private const array MOST = [
        'admin readCurrentToken' => 43, 'admin readOrganization' => 30, 'admin readPerson' => 82, 'admin listAnnouncements' => 33,
        'admin listPersonRecoveryCases' => 34, 'admin listEventCategories' => 28, 'admin month' => 110, 'admin teaching' => 38, 'admin mine' => 37,
        'member readCurrentToken' => 50, 'member readOrganization' => 30, 'member readPerson' => 104, 'member listAnnouncements' => 32,
        'member listPersonRecoveryCases' => 36, 'member listEventCategories' => 28, 'member month' => 134, 'member teaching' => 118, 'member mine' => 111,
        'instructor readCurrentToken' => 43, 'instructor readOrganization' => 30, 'instructor readPerson' => 80, 'instructor listAnnouncements' => 32,
        'instructor listPersonRecoveryCases' => 36, 'instructor listEventCategories' => 28, 'instructor month' => 100, 'instructor teaching' => 96, 'instructor mine' => 36,
    ];

    /** @var ?\ArrayObject<int, string> The statements run while counting; null while not counting. */
    private ?\ArrayObject $counted = null;

    #[Group('slow')]
    public function test_each_call_of_the_home_reads_each_fact_once_and_a_month_of_fifty_classes_runs_the_statements_of_ten(): void
    {
        $this->settings->set(WaitlistSettings::MODE, WaitlistMode::Everyone->value);
        $member = $this->member();
        $teacher = $this->people->withSignIn();
        $other = $this->member();
        [$full] = $this->fullClass();
        $courses = $this->courses();
        $areas = [$this->ground->area(), $this->ground->area('Area two')];
        $given = FrontendCredentials::fresh();
        $this->app->make(FrontendFixture::class)->registered($given->clientId, $given->clientSecret, $given->frontendKey, 'https://frontend-'.bin2hex(random_bytes(4)).'.example.org/signIn/return');
        $key = ['MH-Integration-Key' => $given->frontendKey];
        [$admin, $adminHeaders] = $this->signedIn([Permission::SystemGlobalAdmin]);
        $callers = [
            'admin' => [$admin, [...$adminHeaders, ...$key]],
            'member' => [$member, [...$this->signedIn(person: $member)[1], ...$key]],
            'instructor' => [$teacher, [...$this->signedIn(person: $teacher)[1], ...$key]],
        ];
        $this->join($full, ['quantity' => 1], $callers['member'][1])->assertStatus(201);
        DB::listen(function (QueryExecuted $query): void {
            $this->counted?->append($query->sql);
        });

        $this->classes(0, 10, $courses, $areas, $member, $teacher, $other);
        $ten = $this->measured($callers);
        $this->classes(10, 50, $courses, $areas, $member, $teacher, $other);
        $fifty = $this->measured($callers);

        $this->assertSame([11, 51], [$ten['items']['member month'], $fifty['items']['member month']], 'Every class of the month is listed, and the class with a waiting list.');
        $this->assertSame(array_fill_keys(array_keys(self::MOST), 1), $fifty['sessionReads'], 'Each call reads the sign-in session\'s last use once.');
        $this->assertSame(array_fill_keys(array_keys(self::MOST), 1), $fifty['sessionWrites'], 'Each call writes the sign-in session\'s last use once.');
        $this->assertSame($ten['statements'], $fifty['statements'], 'Fifty classes run the statements of ten.');
        foreach (self::MOST as $call => $most) {
            $this->assertLessThanOrEqual($most, $fifty['statements'][$call], $call.' runs no more statements than it does now.');
        }
    }

    /**
     * The four courses of the month: a free one for members whose classes grant a certification; one that
     * requires a certification nobody holds; one that refreshes a certification nobody holds; and one that
     * requires what the first grants.
     *
     * @return list<CourseFacts>
     */
    private function courses(): array
    {
        $courses = [$this->ground->membersCourse($this->money(0), 3), $this->ground->membersCourse($this->money(0), 3), $this->ground->membersCourse($this->money(0), 3), $this->ground->twoPriceCourse($this->money(0), $this->money(1000), $this->money(0))];
        $records = array_map(fn (CourseFacts $facts): Course => $this->app->make(Courses::class)->record($facts->id) ?? throw new \LogicException('The course is not on record.'), $courses);
        $granted = $this->certification('Granted by the first course', $records[0], null);
        $this->app->make(CourseCertifications::class)->setRequired($records[1], [$this->certification('Held by nobody', null, null)]);
        $this->certification('Refreshed by the third course', null, $records[2]);
        $this->app->make(CourseCertifications::class)->setRequired($records[3], [$granted]);

        return $courses;
    }

    /**
     * A certification, granted by a course's classes or refreshed by one.
     *
     * @param  string  $name  Its name.
     * @param  ?Course  $grantedBy  The course whose completion grants it; null for none.
     * @param  ?Course  $refreshedBy  The course that refreshes it; null for none.
     */
    private function certification(string $name, ?Course $grantedBy, ?Course $refreshedBy): Certification
    {
        $methods = $refreshedBy === null ? [] : [RenewalMethod::RefresherCourse];

        return $this->app->make(Certifications::class)->create(new CertificationFacts($name.' '.bin2hex(random_bytes(3)), '', null, null, 60, 90, $methods, $grantedBy, $refreshedBy, true));
    }

    /**
     * Classes of the month, two a day, the courses in turn: the even ones taught by the member, the odd by
     * the teacher; another member registered for each of the first course's, and the member for every
     * other of them.
     *
     * @param  int  $from  The first class's number.
     * @param  int  $until  The number after the last.
     * @param  list<CourseFacts>  $courses  The courses.
     * @param  array{0: AreaFacts, 1: AreaFacts}  $areas  The two areas, one for the afternoon and one for the evening.
     * @param  Person  $member  The member.
     * @param  Person  $teacher  The teacher.
     * @param  Person  $other  The other member.
     */
    private function classes(int $from, int $until, array $courses, array $areas, Person $member, Person $teacher, Person $other): void
    {
        for ($index = $from; $index < $until; $index++) {
            $start = $this->at(1 + intdiv($index, 2), $index % 2 === 0 ? 14 : 19);
            $event = $this->events->event('Class '.$index, [$this->category], EventFixture::area($index % 2 === 0 ? $areas[0] : $areas[1]), $start, ['courseId' => $courses[$index % 4]->id], instructors: [$index % 2 === 0 ? $member : $teacher]);
            if ($index % 4 === 0) {
                $this->registrations->registered($event, $other);
            }
            if ($index % 8 === 0) {
                $this->registrations->registered($event, $member);
            }
        }
        $this->work();
    }

    /**
     * What each call of the home runs, for each caller: its statements, how many of them read and write
     * the sign-in session's last use, and how many events each list answers.
     *
     * @param  array<string, array{0: Person, 1: array<string, string>}>  $callers  Each caller and the headers of their calls, by name.
     * @return array{statements: array<string, int>, sessionReads: array<string, int>, sessionWrites: array<string, int>, items: array<string, int>}
     */
    private function measured(array $callers): array
    {
        $today = CarbonImmutable::now()->utc();
        // The test's own category keeps the month to its own classes, whatever other tests left in it.
        $span = 'from='.$today->format('Y-m-d').'&until='.$today->addDays(31)->format('Y-m-d').'&categoryId='.$this->category->id;
        $measured = ['statements' => [], 'sessionReads' => [], 'sessionWrites' => [], 'items' => []];
        foreach ($callers as $who => [$person, $headers]) {
            $calls = [
                'readCurrentToken' => '/api/v1/tokens/current',
                'readOrganization' => '/api/v1/organization',
                'readPerson' => '/api/v1/people/'.$person->public_id.'?include=agreements',
                'listAnnouncements' => '/api/v1/announcements?status=current&limit=5',
                'listPersonRecoveryCases' => '/api/v1/people/'.$person->public_id.'/recoveryCases?standing=retrying,waitingOnMember,withAdmins&limit=50',
                'listEventCategories' => '/api/v1/eventCategories?limit=200',
                'month' => '/api/v1/events?'.$span.'&coming=true&limit=200',
                'teaching' => '/api/v1/events?'.$span.'&instructorId='.$person->public_id.'&limit=200',
                'mine' => '/api/v1/events?'.$span.'&coming=true&mine=true&limit=200',
            ];
            foreach ($calls as $name => $uri) {
                // The first call of a process reads what the process keeps for its life, such as the settings.
                $this->callOperation('GET', $uri, headers: $headers)->assertStatus(200);
                $this->counted = new \ArrayObject;
                $response = $this->callOperation('GET', $uri, headers: $headers)->assertStatus(200);
                $statements = $this->counted->getArrayCopy();
                $this->counted = null;
                $call = $who.' '.$name;
                $measured['statements'][$call] = count($statements);
                $measured['sessionReads'][$call] = count(array_filter($statements, static fn (string $sql): bool => str_starts_with($sql, 'select') && str_contains($sql, 'from "sign_in_session_uses"')));
                $measured['sessionWrites'][$call] = count(array_filter($statements, static fn (string $sql): bool => str_starts_with($sql, 'insert into "sign_in_session_uses"')));
                $measured['items'][$call] = count((array) $response->json('items'));
            }
        }

        return $measured;
    }
}
