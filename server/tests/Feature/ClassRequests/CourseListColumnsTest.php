<?php

declare(strict_types=1);

namespace Tests\Feature\ClassRequests;

use App\Enums\Catalogue\Permission;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Services\Courses\CourseInstructors;
use App\Services\Events\EventRepository;
use App\Support\Events\CourseDetails;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * The list of courses as its admins read it (docs/design.md ADM-1, EVT-17, EVT-20, CERT-11): each course's
 * last class, the started class that started last, passing over one canceled, private, not published or
 * yet to come; how many instructors it has, counting only those the caller may be shown by name and left
 * out without the permission; the four orders, a course never offered standing as the oldest, across
 * pages; and a page of one course read in the statements of a page of many.
 */
final class CourseListColumnsTest extends ClassRequestsTestCase
{
    public function test_the_last_class_passes_over_a_canceled_private_unpublished_or_coming_class(): void
    {
        $course = $this->course();
        $this->classOf($course, 1);
        $last = $this->classOf($course, 4);
        $this->classOf($course, 5, publish: false);
        $this->classOf($course, 5, publish: false, private: true);
        $canceled = $this->classOf($course, 5);
        $this->assertInstanceOf(Event::class, $this->app->make(EventRepository::class)->cancel($canceled, 'The instructor is ill.'));
        $this->classOf($course, 9);
        $coming = $this->course();
        $this->classOf($coming, 9);
        $started = self::iso($this->at(4));
        $this->travel(6)->days();
        [, $as] = $this->signedIn();

        $read = $this->callOperation('GET', '/api/v1/courses/'.$course->id, headers: $as)->assertStatus(200);
        $this->assertSame([$last->public_id, $course->name, $started], [$read->json('lastClass.id'), $read->json('lastClass.title'), $read->json('lastClass.startsAt')]);
        $listed = $this->pageOf($as, 'search='.urlencode($course->name));
        $this->assertSame($last->public_id, $listed[$course->id]['lastClass']['id'] ?? null);
        $this->callOperation('GET', '/api/v1/courses/'.$coming->id, headers: $as)->assertStatus(200)->assertJsonPath('lastClass', null);
    }

    public function test_the_instructor_count_counts_every_instructor_and_is_left_out_without_the_permission(): void
    {
        $course = $this->course();
        $none = $this->course();
        $instructors = $this->app->make(CourseInstructors::class);
        $this->assertTrue($instructors->add(null, $this->model($course), $this->people->person(name: 'Avery Example')));
        $this->assertTrue($instructors->add(null, $this->model($course), $this->people->person(name: 'Blake Example')));
        [, $naming] = $this->signedIn([Permission::EventsCourseView, Permission::EventsCourseInstructorView, Permission::MembersPersonView]);
        [, $blind] = $this->signedIn([Permission::EventsCourseView, Permission::EventsCourseInstructorView]);
        [, $reader] = $this->signedIn([Permission::EventsCourseView]);

        $this->callOperation('GET', '/api/v1/courses/'.$course->id, headers: $naming)->assertStatus(200)->assertJsonPath('instructorCount', 2);
        $this->callOperation('GET', '/api/v1/courses/'.$none->id, headers: $naming)->assertStatus(200)->assertJsonPath('instructorCount', 0);
        $this->assertSame(2, $this->pageOf($naming, 'search='.urlencode($course->name))[$course->id]['instructorCount'] ?? null);
        $this->callOperation('GET', '/api/v1/courses/'.$course->id, headers: $blind)->assertStatus(200)->assertJsonPath('instructorCount', 2);
        $this->assertArrayNotHasKey('instructorCount', (array) $this->callOperation('GET', '/api/v1/courses/'.$course->id, headers: $reader)->assertStatus(200)->json());
    }

    public function test_each_order_runs_across_pages_with_a_course_never_offered_as_the_oldest(): void
    {
        [, $admin] = $this->signedIn([Permission::EventsCourseView, Permission::EventsCourseEdit]);
        // The four share a word of their own, and the list is searched by it, so other tests' courses never come between them.
        $word = $this->unknownId()->value;
        $never = $this->named('Drawing '.$word, $admin);
        $older = $this->named('Brazing '.$word, $admin);
        $newer = $this->named('Casting '.$word, $admin);
        $alsoNever = $this->named('Anodizing '.$word, $admin);
        $this->classOf($older, 1);
        $this->classOf($newer, 3);
        $this->classOf($newer, 10);
        [$first, $second] = $this->model($never)->id < $this->model($alsoNever)->id ? [$never, $alsoNever] : [$alsoNever, $never];
        $this->travel(5)->days();
        [, $as] = $this->signedIn();

        $this->assertSame([$alsoNever->id, $older->id, $newer->id, $never->id], $this->idsInOrder($as, $word, null));
        $this->assertSame([$alsoNever->id, $older->id, $newer->id, $never->id], $this->idsInOrder($as, $word, 'name'));
        $this->assertSame([$never->id, $newer->id, $older->id, $alsoNever->id], $this->idsInOrder($as, $word, '-name'));
        $this->assertSame([$first->id, $second->id, $older->id, $newer->id], $this->idsInOrder($as, $word, 'lastClass'));
        $this->assertSame([$newer->id, $older->id, $second->id, $first->id], $this->idsInOrder($as, $word, '-lastClass'));
        $this->callOperation('GET', '/api/v1/courses?sort=nextClass', headers: $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
    }

    public function test_a_page_of_one_course_is_read_in_the_statements_of_a_page_of_many(): void
    {
        [, $editor] = $this->signedIn([Permission::EventsCourseView, Permission::EventsCourseEdit]);
        $word = $this->unknownId()->value;
        $instructors = $this->app->make(CourseInstructors::class);
        for ($made = 0; $made < 6; $made++) {
            $course = $this->named(sprintf('Course %02d %s', $made, $word), $editor);
            $this->classOf($course, 1 + $made);
            $this->assertTrue($instructors->add(null, $this->model($course), $this->people->withSignIn()));
        }
        $this->travel(8)->days();
        [, $admin] = $this->signedIn([Permission::EventsCourseView, Permission::EventsCourseInstructorView, Permission::MembersPersonView]);

        // A first call stamps the role it uses (PRM-8); the calls counted come after it.
        $this->callOperation('GET', '/api/v1/courses?limit=1&search='.$word, headers: $admin)->assertStatus(200);
        foreach (['name', 'lastClass'] as $sort) {
            $one = $this->statementsOf(fn (): mixed => $this->callOperation('GET', '/api/v1/courses?limit=1&sort='.$sort.'&search='.$word, headers: $admin)->assertStatus(200));
            $many = $this->statementsOf(fn (): mixed => $this->callOperation('GET', '/api/v1/courses?limit=6&sort='.$sort.'&search='.$word, headers: $admin)->assertStatus(200));
            $this->assertSame($one, $many, 'Ordered by '.$sort.', one course and six cost the same statements.');
        }
        $page = (array) $this->callOperation('GET', '/api/v1/courses?limit=6&search='.$word, headers: $admin)->json('items');
        $this->assertCount(6, array_filter($page, static fn (mixed $item): bool => is_array($item) && $item['lastClass'] !== null && is_int($item['instructorCount']) && $item['instructorCount'] > 0));
    }

    /**
     * A course for everyone, given a name.
     *
     * @param  string  $name  Its name.
     * @param  array<string, string>  $admin  Who renames it.
     */
    private function named(string $name, array $admin): CourseDetails
    {
        $course = $this->course();
        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course->id, ['name' => $name], $admin)->assertStatus(200);

        return $course;
    }

    /**
     * A course as stored.
     *
     * @param  CourseDetails  $course  The course.
     */
    private function model(CourseDetails $course): Course
    {
        $model = $this->stored(Course::class)->where('public_id', $course->id)->sole();
        $this->assertInstanceOf(Course::class, $model);

        return $model;
    }

    /**
     * The ids the list gives a caller for a search, in an order, two to a page, every page read; and every
     * page read again going back from the last by each page's `previousCursor`, which must be the pages
     * that went forward, the first of them with no `previousCursor`.
     *
     * @param  array<string, string>  $as  Who calls.
     * @param  string  $word  The search.
     * @param  ?string  $sort  The order; null for none sent.
     * @return list<string>
     */
    private function idsInOrder(array $as, string $word, ?string $sort): array
    {
        $read = function (?string $cursor) use ($as, $word, $sort): TestResponse {
            return $this->callOperation('GET', '/api/v1/courses?limit=2&search='.$word.($sort === null ? '' : '&sort='.$sort).($cursor === null ? '' : '&cursor='.$cursor), headers: $as)->assertStatus(200);
        };
        $ids = static fn (TestResponse $response): array => array_map(static fn (mixed $item): string => is_array($item) ? (string) ($item['id'] ?? '') : '', (array) $response->json('items'));
        $pages = [];
        $cursor = null;
        $previous = null;
        do {
            $response = $read($cursor);
            $pages[] = $ids($response);
            $previous = $response->json('previousCursor');
            $next = $response->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
        } while ($cursor !== null);
        $back = [];
        while (is_string($previous)) {
            $response = $read($previous);
            $back[] = $ids($response);
            $previous = $response->json('previousCursor');
        }
        $this->assertSame(array_reverse(array_slice($pages, 0, -1)), $back, 'Ordered by '.($sort ?? 'default').', the pages going back are the pages that went forward.');

        return array_values(array_merge(...$pages));
    }

    /**
     * The courses of one page the list gives a caller, by their ids.
     *
     * @param  array<string, string>  $as  Who calls.
     * @param  string  $query  The query.
     * @return array<string, array<string, mixed>>
     */
    private function pageOf(array $as, string $query): array
    {
        $items = [];
        foreach ((array) $this->callOperation('GET', '/api/v1/courses?limit=200&'.$query, headers: $as)->assertStatus(200)->json('items') as $item) {
            /** @var array<string, mixed> $item */
            $items[(string) $item['id']] = $item;
        }

        return $items;
    }

    /**
     * How many statements some work runs.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function statementsOf(\Closure $work): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $work();
            $log = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        return count($log);
    }
}
