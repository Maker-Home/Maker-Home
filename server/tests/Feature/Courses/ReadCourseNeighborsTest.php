<?php

declare(strict_types=1);

namespace Tests\Feature\Courses;

use App\Enums\Catalogue\Permission;
use App\Enums\Events\EventAudience;
use App\Enums\Events\EventPlaceType;
use App\Models\Courses\Course;
use App\Models\People\Person;
use App\Support\Courses\NewCourse;
use App\Support\Events\EventPlaceInput;
use App\Support\Events\PricingLevelInput;
use App\Support\Memberships\Money;
use Carbon\CarbonImmutable;
use Database\Fixtures\EventFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\Events\SetUpForEvents;

/**
 * readCourseNeighbors (docs/design.md ADM-1, R526): a course's place in the list of courses under the
 * list's own search, filters and order, as listing the courses gives it to the caller. The courses on
 * either side are those beside it on the list's own pages, by name and by the last class either way, a
 * tie of courses never offered and one of classes that started together broken as the list breaks it; a course the search no
 * longer keeps keeps its place; a caller who reads the courses they can come to steps through those alone,
 * and is refused a course they cannot come to as reading it is; the filters on demand and another person
 * as the instructor are refused as the list refuses them, and counted so, a caller whose powers are not
 * live included; an instructor's id that names nobody lists nothing; and the call is refused with no
 * credential, for an id that names no course and for a field the list does not take.
 */
final class ReadCourseNeighborsTest extends CoursesTestCase
{
    public function test_the_courses_on_either_side_are_those_beside_it_on_the_lists_own_pages_either_way(): void
    {
        [, $as] = $this->signedIn([Permission::EventsCourseView]);
        $tail = $this->unknownId()->value;
        foreach (['Delta', 'Alpha', 'Charlie', 'Bravo'] as $name) {
            $this->made("{$name} {$tail}");
        }

        foreach (['name', '-name'] as $sort) {
            $query = http_build_query(['search' => $tail, 'sort' => $sort]);
            $listed = $this->listedIds('/api/v1/courses?'.$query, $as);
            $this->assertCount(4, $listed);
            foreach ($listed as $place => $id) {
                $placed = $this->callOperation('GET', "/api/v1/courses/{$id}/neighbors?{$query}", headers: $as)->assertStatus(200);

                $this->assertSame($listed[$place - 1] ?? null, $placed->json('previous.id'), "Before the course at {$place}, {$sort}.");
                $this->assertSame($listed[$place + 1] ?? null, $placed->json('next.id'), "After the course at {$place}, {$sort}.");
                $this->assertSame([$place + 1, 4, true], [$placed->json('place'), $placed->json('totalSize'), $placed->json('inList')]);
            }
        }
        $bravo = $this->stored(Course::class)->where('name', "Bravo {$tail}")->sole();
        $this->assertSame("Alpha {$tail}", $this->callOperation('GET', "/api/v1/courses/{$bravo->public_id}/neighbors?search={$tail}", headers: $as)->json('previous.name'), 'A neighbor is named by its name.');
    }

    public function test_stepping_by_the_last_class_either_way_follows_the_lists_own_pages_across_a_tie(): void
    {
        [, $as] = $this->signedIn([Permission::EventsCourseView]);
        $tail = $this->unknownId()->value;
        $never = [$this->made("Drawing {$tail}")->public_id, $this->made("Anodizing {$tail}")->public_id];
        $older = $this->made("Brazing {$tail}", offered: true);
        $newer = $this->made("Casting {$tail}", offered: true);
        $together = $this->made("Etching {$tail}", offered: true);
        $events = $this->app->make(EventFixture::class);
        $category = $this->app->make(SetUpForEvents::class)->category();
        $day = CarbonImmutable::now()->utc()->startOfDay();
        $place = new EventPlaceInput(EventPlaceType::Elsewhere, words: 'The parking lot');
        $events->event('Class', [$category], $place, $day->addDays(1)->setTime(18, 0)->toDateTimeImmutable(), ['courseId' => $older->public_id]);
        foreach ([$newer, $together] as $course) {
            $events->event('Class', [$category], $place, $day->addDays(3)->setTime(18, 0)->toDateTimeImmutable(), ['courseId' => $course->public_id]);
        }
        $this->travel(5)->days();

        foreach (['lastClass', '-lastClass'] as $sort) {
            $query = http_build_query(['search' => $tail, 'sort' => $sort]);
            $listed = $this->listedIds('/api/v1/courses?'.$query, $as);
            $ties = [$never, [$older->public_id], [$newer->public_id, $together->public_id]];
            $groups = $sort === 'lastClass' ? $ties : array_reverse($ties);
            $this->assertEqualsCanonicalizing($groups[0], array_slice($listed, 0, count($groups[0])), "The first of the order, {$sort}.");
            $this->assertEqualsCanonicalizing($groups[2], array_slice($listed, 3), "The last of the order, {$sort}.");
            foreach ($listed as $place => $id) {
                $placed = $this->callOperation('GET', "/api/v1/courses/{$id}/neighbors?{$query}", headers: $as)->assertStatus(200);

                $this->assertSame($listed[$place - 1] ?? null, $placed->json('previous.id'), "Before the course at {$place}, {$sort}.");
                $this->assertSame($listed[$place + 1] ?? null, $placed->json('next.id'), "After the course at {$place}, {$sort}.");
                $this->assertSame([$place + 1, 5, true], [$placed->json('place'), $placed->json('totalSize'), $placed->json('inList')]);
            }
        }
    }

    public function test_a_course_the_search_no_longer_keeps_keeps_its_place(): void
    {
        [, $as] = $this->signedIn([Permission::EventsCourseView]);
        $tail = $this->unknownId()->value;
        $first = $this->made("Lathe kept {$tail}");
        $left = $this->made("Mill {$tail}");
        $last = $this->made("Router kept {$tail}");

        $placed = $this->callOperation('GET', "/api/v1/courses/{$left->public_id}/neighbors?".http_build_query(['search' => "{$tail} kept"]), headers: $as)->assertStatus(200);

        $this->assertSame([$first->public_id, $last->public_id, false, null, 2], [$placed->json('previous.id'), $placed->json('next.id'), $placed->json('inList'), $placed->json('place'), $placed->json('totalSize')]);
    }

    public function test_a_nonmember_steps_through_the_courses_they_can_come_to_alone_and_is_refused_one_for_members(): void
    {
        $tail = $this->unknownId()->value;
        $first = $this->made("Alpha {$tail}");
        $members = $this->made("Bravo {$tail}", EventAudience::Members);
        $last = $this->made("Charlie {$tail}");
        [, $nonmember] = $this->signedIn();
        [, $member] = $this->memberSignedIn();
        $query = 'search='.$tail;

        $placed = $this->callOperation('GET', "/api/v1/courses/{$first->public_id}/neighbors?{$query}", headers: $nonmember)->assertStatus(200);
        $this->assertSame([null, $last->public_id, 1, 2], [$placed->json('previous'), $placed->json('next.id'), $placed->json('place'), $placed->json('totalSize')]);
        $this->callOperation('GET', "/api/v1/courses/{$members->public_id}/neighbors?{$query}", headers: $nonmember)->assertStatus(403)->assertJsonPath('error.code', 'audienceExcludes');
        $byMember = $this->callOperation('GET', "/api/v1/courses/{$members->public_id}/neighbors?{$query}", headers: $member)->assertStatus(200);
        $this->assertSame([$first->public_id, $last->public_id, 2, 3], [$byMember->json('previous.id'), $byMember->json('next.id'), $byMember->json('place'), $byMember->json('totalSize')]);
    }

    public function test_a_filter_on_demand_and_another_person_as_the_instructor_are_refused_as_the_list_refuses_them_and_counted(): void
    {
        $course = $this->made('Guarded '.$this->unknownId()->value);
        $other = $this->people->withSignIn();
        [$self, $member] = $this->signedIn();
        $path = "/api/v1/courses/{$course->public_id}/neighbors";

        foreach (['needsTeacher=true' => Permission::EventsDemandView, 'notMeetingDemand=false' => Permission::EventsDemandView, 'instructorId='.$other->public_id => Permission::EventsCourseInstructorView] as $filter => $permission) {
            $before = $this->refusalsCounted();
            $this->callOperation('GET', "{$path}?{$filter}", headers: $member)->assertStatus(403)
                ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', $permission->value);
            $this->assertSame($before + 1, $this->refusalsCounted(), $filter);
        }
        $own = $this->callOperation('GET', "{$path}?instructorId={$self->public_id}", headers: $member)->assertStatus(200);
        $this->assertSame([false, 0], [$own->json('inList'), $own->json('totalSize')], 'The caller\'s own person is taken from anyone.');
    }

    public function test_the_filters_are_taken_with_their_permissions_and_refused_while_the_powers_are_not_live(): void
    {
        $tail = $this->unknownId()->value;
        $course = $this->made("Alpha {$tail}");
        $this->made("Bravo {$tail}");
        [$admin, $as] = $this->signedIn([Permission::EventsCourseView, Permission::EventsDemandView, Permission::EventsCourseInstructorView]);
        $notLive = $this->callers->signedIn($admin, secondFactor: false)['headers'];
        $path = "/api/v1/courses/{$course->public_id}/neighbors?search={$tail}";

        $this->callOperation('GET', "{$path}&needsTeacher=false", headers: $as)->assertStatus(200)->assertJsonPath('totalSize', 2);
        $nobody = $this->callOperation('GET', "{$path}&instructorId=".$this->unknownId()->value, headers: $as)->assertStatus(200);
        $this->assertSame([null, null, false, null, 0], [$nobody->json('previous'), $nobody->json('next'), $nobody->json('inList'), $nobody->json('place'), $nobody->json('totalSize')], 'An id that names nobody lists nothing.');
        $before = $this->refusalsCounted();
        $this->callOperation('GET', "{$path}&needsTeacher=false", headers: $notLive)->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->assertSame($before + 1, $this->refusalsCounted());
    }

    public function test_the_call_is_refused_with_no_credential_for_an_unknown_course_and_for_a_field_the_list_does_not_take(): void
    {
        [, $as] = $this->signedIn([Permission::EventsCourseView]);
        $path = '/api/v1/courses/'.$this->made('Kept '.$this->unknownId()->value)->public_id.'/neighbors';

        $this->callOperation('GET', $path)->assertStatus(401);
        $this->callOperation('GET', '/api/v1/courses/'.$this->unknownId()->value.'/neighbors', headers: $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('GET', $path.'?cursor=abc', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['cursor']]]);
        $this->callOperation('GET', $path.'?sort=seats', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['sort']]]);
    }

    /**
     * A free course of a name, for an audience.
     *
     * @param  string  $name  Its name.
     * @param  EventAudience  $audience  Who can come.
     * @param  bool  $offered  Whether it is free to nonmembers too, so a class of it can be made for everyone.
     */
    private function made(string $name, EventAudience $audience = EventAudience::Everyone, bool $offered = false): Course
    {
        $free = new Money(0, self::CURRENCY);

        return $this->courses->course(new NewCourse($name, '', [new PricingLevelInput(null, null, null, $free, $offered ? $free : null, null, null)], 3600, 5, [], $audience));
    }

    /**
     * A member in good standing, signed in.
     *
     * @return array{0: Person, 1: array<string, string>}
     */
    private function memberSignedIn(): array
    {
        $membership = $this->fixture->inGoodStanding();

        return $this->signedIn(person: $this->stored(Person::class)->whereKey($membership->person_id)->firstOrFail());
    }

    /**
     * Every refusal for a missing permission counted so far (SEC-28).
     */
    private function refusalsCounted(): int
    {
        return (int) DB::table('security_events')->where('type', 'permissionRefused')->sum('count');
    }

    /**
     * The ids of the list of courses, every page of two followed.
     *
     * @param  string  $list  The list's address, with its query.
     * @param  array<string, string>  $as  The caller's headers.
     * @return list<string>
     */
    private function listedIds(string $list, array $as): array
    {
        $ids = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', $list.'&limit=2'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $as)->assertStatus(200);
            foreach ((array) $page->json('items') as $item) {
                $ids[] = (string) ((array) $item)['id'];
            }
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        return $ids;
    }
}
