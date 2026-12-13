<?php

declare(strict_types=1);

namespace Tests\Feature\ClassRequests;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\ClassRequests\ClassRequestsFrom;
use App\Enums\CredentialType;
use App\Models\Courses\Course;
use App\Models\Courses\CourseCategoryLink;
use App\Models\Events\Event;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Courses\Courses;
use App\Services\Events\EventRepository;
use App\Support\Api\Caller;
use App\Support\ClassRequests\ClassRequestSettings;
use App\Support\Courses\CourseForAudience;
use App\Support\Events\CourseDetails;
use Carbon\CarbonImmutable;
use Database\Fixtures\CallerFixture;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * Who reads a course (docs/design.md EVT-17, EVT-1, EVT-2, PRM-15): an admin who holds the permission for
 * every course reads each, retired ones too, every field; a person signed in reads, by the list and by the
 * list, the courses they can come to, a course for everyone always and a course for members as a member,
 * without what a class's registrations open or the certification its instructors hold, and reads any
 * course not retired by its id. A retired course is refused to the relationship. A visitor, a key alone and
 * a token issued for one record never reach one through it: a visitor lists and reads every course not
 * retired whole, a course for members too, but for what concerns its instructors (POR-8). The list is kept to a category (EVT-29). Each course carries its next class and what it is to the caller's person, worked out by
 * the decision asking itself takes, and the list is filtered in the query, a page in a fixed number of
 * statements. A reader by the relationship is told what a course requires and grants, is refused its
 * instructors as any permission is refused, and a personal token is told it may not ask. A key that
 * manages courses is given back what it sets.
 */
final class CourseReadersTest extends ClassRequestsTestCase
{
    public function test_a_member_lists_the_courses_they_can_come_to_and_a_nonmember_reads_a_course_for_members_by_its_id(): void
    {
        $everyone = $this->course();
        $members = $this->ground->membersCourse($this->money(0));
        [, $nonmember] = $this->signedIn();
        [$memberPerson, $member] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        [, $personal] = $this->signedInWithPersonalToken(person: $memberPerson);

        $this->assertSame([$everyone->id], $this->listedAmong($nonmember, [$everyone->id, $members->id]));
        $this->assertSame([$everyone->id, $members->id], $this->listedAmong($member, [$everyone->id, $members->id]));
        $read = $this->callOperation('GET', '/api/v1/courses/'.$everyone->id, headers: $nonmember)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $this->assertRespondsAsDeclared($read);
        $this->callOperation('GET', '/api/v1/courses/'.$members->id, headers: $member)->assertStatus(200)->assertJsonPath('whoCanCome.audience', 'members');
        $this->callOperation('GET', '/api/v1/courses/'.$members->id, headers: $nonmember)->assertStatus(200)->assertJsonPath('whoCanCome.audience', 'members');

        // A member's personal token reads what the member reads.
        $this->assertSame([$everyone->id, $members->id], $this->listedAmong($personal, [$everyone->id, $members->id]));
        $this->callOperation('GET', '/api/v1/courses/'.$everyone->id, headers: $personal)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/courses/'.$members->id, headers: $personal)->assertStatus(200)->assertJsonPath('whoCanCome.audience', 'members');
    }

    public function test_a_visitor_lists_and_reads_every_course_whole_but_for_its_instructors(): void
    {
        $everyone = $this->course();
        $members = $this->ground->membersCourse($this->money(0));
        $class = $this->classOf($everyone, 4);
        $membersClass = $this->classOf($members, 6);
        $idle = $this->ground->membersCourse($this->money(0));
        [, $viewer] = $this->signedIn([Permission::EventsCourseView, Permission::EventsCourseInstructorView]);

        $listed = $this->callOperation('GET', '/api/v1/courses')->assertStatus(200);
        $this->assertRespondsAsDeclared($listed);
        $items = [];
        foreach ((array) $listed->json('items') as $item) {
            $items[(string) ((array) $item)['id']] = (array) $item;
        }
        $read = (array) $this->callOperation('GET', '/api/v1/courses/'.$everyone->id)->assertStatus(200)->json();
        $readMembers = $this->callOperation('GET', '/api/v1/courses/'.$members->id)->assertStatus(200);
        $this->assertRespondsAsDeclared($readMembers);
        $whole = (array) $this->callOperation('GET', '/api/v1/courses/'.$everyone->id, headers: $viewer)->assertStatus(200)->json();
        foreach ([[$items[$everyone->id], $class], [$read, $class], [$items[$members->id], $membersClass], [(array) $readMembers->json(), $membersClass]] as [$answer, $next]) {
            $this->assertSame($next->public_id, $answer['nextClass']['id'] ?? null);
            foreach (['description', 'descriptionText', 'pricingLevels', 'whoCanCome', 'categories', 'needsMoreInstructors', 'grantedCertifications', 'documents'] as $given) {
                $this->assertArrayHasKey($given, $answer);
            }
            foreach (['access', 'instructorCertification', 'instructorCount', 'demand', 'payArrangement', 'taxClasses', 'rosterType', 'rosterTypeDeclared', 'rosterScope', 'instructorEditableFields', 'yours'] as $leftOut) {
                $this->assertArrayNotHasKey($leftOut, $answer);
            }
        }
        foreach (['access', 'instructorCertification', 'rosterType', 'rosterScope', 'instructorEditableFields'] as $adminsOwn) {
            $this->assertArrayHasKey($adminsOwn, $whole);
        }
        $this->assertSame('members', $items[$members->id]['whoCanCome']['audience']);
        // A filter keeps the courses for members as it keeps the rest.
        $this->assertSame([$everyone->id, $members->id], array_values(array_intersect([$everyone->id, $members->id, $idle->id], array_column((array) $this->callOperation('GET', '/api/v1/courses?scheduled=true')->assertStatus(200)->json('items'), 'id'))));
    }

    public function test_the_list_is_kept_to_a_category_and_a_category_that_names_nothing_lists_nothing(): void
    {
        $category = $this->ground->category('Woodshop');
        $named = $this->course();
        $other = $this->course();
        DB::transaction(fn (): CourseCategoryLink => $this->stored(CourseCategoryLink::class)->create(['course_id' => $this->stored(Course::class)->where('public_id', $named->id)->value('id'), 'event_category_id' => $category->key]));
        [, $as] = $this->signedIn();

        $this->assertSame([$named->id], $this->listedAmong($as, [$named->id, $other->id], '&categoryId='.$category->id));
        $this->assertSame([], $this->listedAmong($as, [$named->id, $other->id], '&categoryId='.$this->unknownId()->value));
        $this->assertSame([['id' => $category->id, 'name' => $category->name]], ApiTestCase::withoutTags($this->itemOf($as, $named->id)['categories']));
    }

    public function test_a_reader_by_the_relationship_is_given_neither_what_registrations_open_nor_the_instructors_certification_and_a_roles_holder_is_given_both(): void
    {
        $course = $this->course();
        [, $reader] = $this->signedIn();
        [, $viewer] = $this->signedIn([Permission::EventsCourseView, Permission::EventsCourseInstructorView]);

        $read = (array) $this->callOperation('GET', '/api/v1/courses/'.$course->id, headers: $reader)->assertStatus(200)->json();
        $listed = $this->itemOf($reader, $course->id);
        $whole = (array) $this->callOperation('GET', '/api/v1/courses/'.$course->id, headers: $viewer)->assertStatus(200)->json();

        foreach ([$read, $listed] as $answer) {
            $this->assertArrayNotHasKey('access', $answer);
            $this->assertArrayNotHasKey('instructorCertification', $answer);
            $this->assertArrayHasKey('grantedCertifications', $answer);
        }
        $this->assertArrayHasKey('access', $whole);
        $this->assertArrayHasKey('instructorCertification', $whole);
        $this->assertArrayHasKey('access', $this->itemOf($viewer, $course->id));
        $this->callOperation('GET', '/api/v1/courses/'.$course->id.'/instructors', headers: $reader)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/courses/'.$course->id.'/instructors', headers: $viewer)->assertStatus(200);
    }

    public function test_a_retired_course_is_read_by_a_role_and_refused_to_the_relationship(): void
    {
        $retired = $this->course();
        $courses = $this->app->make(Courses::class);
        $courses->retire($courses->record($retired->id) ?? throw new \LogicException('The course is on record.'));
        [, $member] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        [, $viewer] = $this->signedIn([Permission::EventsCourseView]);

        $this->callOperation('GET', '/api/v1/courses/'.$retired->id, headers: $viewer)->assertStatus(200)->assertJsonPath('id', $retired->id);
        $refused = $this->callOperation('GET', '/api/v1/courses/'.$retired->id, headers: $member)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertSame($this->callOperation('GET', '/api/v1/courses/'.$this->unknownId()->value, headers: $member)->assertStatus(404)->json('error'), $refused->json('error'));
        $this->assertSame([], $this->listedAmong($member, [$retired->id]));
    }

    public function test_a_key_alone_and_a_token_issued_for_one_record_never_reach_a_course_through_its_audience(): void
    {
        $course = $this->course();
        $person = $this->stored(Person::class)->whereKey($this->fixture->inGoodStanding()->person_id)->firstOrFail();
        $record = new CourseForAudience($this->stored(Course::class)->where('public_id', $course->id)->firstOrFail());
        $permissions = $this->app->make(Authorizer::class);
        $link = new Caller(CredentialType::Link, $person->publicId(), $this->unknownId(), [TokenScope::ManageRegistrationLink]);
        $key = new Caller(CredentialType::IntegrationKey, integrationKeyId: $this->unknownId());

        foreach ([$link, $key] as $caller) {
            $this->assertNotTrue($permissions->checkRecord($caller, Permission::EventsCourseMineView, $record));
            $this->assertSame([], $permissions->listGrantingRelationships($caller, Permission::EventsCourseMineView, $record));
        }
        $this->assertTrue($permissions->checkRecord($this->app->make(CallerFixture::class)->caller($person), Permission::EventsCourseMineView, $record));
        // A key alone without the permission is answered as a visitor is, and never through the audience.
        $keyHeaders = $this->key([]);
        $this->callOperation('GET', '/api/v1/courses', headers: $keyHeaders)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/courses/'.$course->id, headers: $keyHeaders)->assertStatus(200)->assertJsonMissingPath('rosterType');
        // A key given the permission reads every course, and has no person to be answered as.
        $this->callOperation('GET', '/api/v1/courses/'.$course->id, headers: $this->key([Permission::EventsCourseView]))->assertStatus(200)->assertJsonPath('yours', null);
    }

    public function test_yours_says_whether_asking_would_be_taken_with_the_words_asking_would_refuse_with(): void
    {
        $open = $this->course();
        $asked = $this->course();
        $coming = $this->course();
        $this->classOf($coming);
        $members = $this->ground->membersCourse($this->money(0));
        [$person, $as] = $this->signedIn();
        $made = (string) $this->ask($person, ['courseId' => $asked->id], $as)->assertStatus(201)->json('id');

        $this->assertSame(['classRequest' => null, 'mayRequest' => true, 'missing' => null, 'instructor' => null, 'instructorApplication' => null, 'mayApply' => false], ApiTestCase::withoutTags($this->yoursOf($open, $as)));
        $yours = $this->yoursOf($asked, $as);
        $this->assertSame([$made, 'open', false], [$yours['classRequest']['id'] ?? null, $yours['classRequest']['status'] ?? null, $yours['mayRequest']]);
        foreach ([$asked, $coming] as $refused) {
            $yours = $this->yoursOf($refused, $as);
            $refusal = $this->ask($person, ['courseId' => $refused->id], $as)->json('error');
            $this->assertFalse($yours['mayRequest']);
            $this->assertSame([$refusal['code'], $refusal['message']], [$yours['missing']['code'] ?? null, $yours['missing']['words'] ?? null]);
        }
        $this->assertSame('alreadyRequested', $this->yoursOf($asked, $as)['missing']['code'] ?? null);
        $this->assertSame('classScheduled', $this->yoursOf($coming, $as)['missing']['code'] ?? null);
        [, $member] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        $this->assertSame(['classRequest' => null, 'mayRequest' => true, 'missing' => null, 'instructor' => null, 'instructorApplication' => null, 'mayApply' => true], ApiTestCase::withoutTags($this->yoursOf($members, $member)));

        // Outside the people who may ask: where only members may, a nonmember is told so of a course for everyone.
        $this->settings->set(ClassRequestSettings::CLASS_REQUESTS_FROM, ClassRequestsFrom::Members->value);
        $yours = $this->yoursOf($open, $as);
        $refusal = $this->ask($person, ['courseId' => $open->id], $as)->assertStatus(403)->json('error');
        $this->assertSame([false, 'audienceExcludes', $refusal['message']], [$yours['mayRequest'], $yours['missing']['code'] ?? null, $yours['missing']['words'] ?? null]);
        $this->assertSame(['classRequest' => null, 'mayRequest' => true, 'missing' => null, 'instructor' => null, 'instructorApplication' => null, 'mayApply' => true], ApiTestCase::withoutTags($this->yoursOf($open, $member)));
    }

    public function test_the_next_class_is_the_coming_published_class_that_starts_first_and_the_list_filters_on_it(): void
    {
        $two = $this->course();
        $later = $this->classOf($two, 9);
        $sooner = $this->classOf($two, 4);
        $none = $this->course();
        $this->classOf($none, 3, publish: false);
        $this->classOf($none, 3, publish: false, private: true);
        $this->classOf($none, start: CarbonImmutable::now()->subMinutes(30)->toDateTimeImmutable());
        $canceled = $this->classOf($none, 2);
        $this->assertInstanceOf(Event::class, $this->app->make(EventRepository::class)->cancel($canceled, 'The instructor is ill.'));
        [, $as] = $this->signedIn();

        $next = $this->itemOf($as, $two->id)['nextClass'];
        $this->assertSame([$sooner->public_id, $two->name], [$next['id'] ?? null, $next['title'] ?? null]);
        $this->assertNotSame($later->public_id, $next['id'] ?? null);
        $this->assertArrayNotHasKey('nextClass', $this->itemOf($as, $none->id));
        $this->callOperation('GET', '/api/v1/courses/'.$two->id, headers: $as)->assertJsonPath('nextClass.id', $sooner->public_id);
        $this->assertSame([$two->id], $this->listedAmong($as, [$two->id, $none->id], '&scheduled=true'));
        $this->assertSame([$none->id], $this->listedAmong($as, [$two->id, $none->id], '&scheduled=false'));
    }

    public function test_the_lists_pages_are_whole_when_courses_for_members_are_left_out(): void
    {
        $kept = [];
        $left = [];
        for ($made = 0; $made < 4; $made++) {
            $left[] = $this->ground->membersCourse($this->money(0))->id;
            $kept[] = $this->course()->id;
        }
        [, $as] = $this->signedIn();

        $seen = [];
        $cursor = null;
        do {
            $response = $this->callOperation('GET', '/api/v1/courses?limit=2'.($cursor === null ? '' : '&cursor='.$cursor), headers: $as)->assertStatus(200);
            $items = (array) $response->json('items');
            $next = $response->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
            if ($cursor !== null) {
                $this->assertCount(2, $items, 'A page before the last is full.');
            }
            foreach ($items as $item) {
                $seen[] = (string) ((array) $item)['id'];
            }
        } while ($cursor !== null);

        $this->assertSame([], array_values(array_intersect($left, $seen)));
        $this->assertSame($kept, array_values(array_intersect($kept, $seen)));
    }

    public function test_a_page_of_ten_courses_is_read_in_the_statements_of_a_page_of_three(): void
    {
        [, $admin] = $this->signedIn([Permission::EventsCourseView, Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete]);
        [$person, $as] = $this->signedIn();
        // The twelve share a word of their own, and the pages are searched by it, so they hold this test's
        // courses alone whatever courses other tests of the run left, and none of them leads another's list.
        $word = $this->unknownId()->value;
        for ($made = 0; $made < 12; $made++) {
            $course = $this->course();
            $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course->id, ['name' => sprintf('Course %02d %s', $made, $word)], $admin)->assertStatus(200);
            if ($made % 3 === 0) {
                $this->classOf($course, 3 + $made);
            } elseif ($made % 3 === 1) {
                $this->ask($person, ['courseId' => $course->id], $as)->assertStatus(201);
            }
        }

        $three = $this->statementsOf(fn (): mixed => $this->callOperation('GET', '/api/v1/courses?limit=3&search='.$word, headers: $as)->assertStatus(200));
        $ten = $this->statementsOf(fn (): mixed => $this->callOperation('GET', '/api/v1/courses?limit=10&search='.$word, headers: $as)->assertStatus(200));
        $page = (array) $this->callOperation('GET', '/api/v1/courses?limit=10&search='.$word, headers: $as)->json('items');

        $this->assertCount(10, $page);
        $this->assertGreaterThan(0, count(array_filter($page, static fn (mixed $item): bool => is_array($item) && ($item['nextClass'] ?? null) !== null)));
        $this->assertGreaterThan(0, count(array_filter($page, static fn (mixed $item): bool => is_array($item) && is_array($item['yours']) && $item['yours']['classRequest'] !== null)));
        $this->assertSame($three, $ten);
    }

    public function test_the_instructors_list_is_refused_to_every_reader_by_the_relationship_as_its_contract_declares_and_each_refusal_is_counted(): void
    {
        $everyone = $this->course();
        $members = $this->ground->membersCourse($this->money(0));
        [$nonmemberPerson, $nonmember] = $this->signedIn();
        [$memberPerson, $member] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());

        foreach ([[$nonmemberPerson, $nonmember], [$memberPerson, $member]] as [$person, $as]) {
            foreach ([$everyone, $members] as $course) {
                $before = $this->refusalsCountedFor($person);
                $refused = $this->callOperation('GET', '/api/v1/courses/'.$course->id.'/instructors', headers: $as)->assertStatus(403)
                    ->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::EventsCourseInstructorView->value);
                $this->assertRespondsAsDeclared($refused);
                $this->assertSame($before + 1, $this->refusalsCountedFor($person), 'A refusal of the list is counted as any permission\'s.');
            }
        }
        [, $viewer] = $this->signedIn([Permission::EventsCourseView, Permission::EventsCourseInstructorView]);
        $this->callOperation('GET', '/api/v1/courses/'.$members->id.'/instructors', headers: $viewer)->assertStatus(200);
    }

    public function test_a_members_personal_token_is_told_it_may_ask_and_asks(): void
    {
        $open = $this->course();
        [$person] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());
        [, $personal] = $this->signedInWithPersonalToken(person: $person);

        $this->assertTrue($this->yoursOf($open, $personal)['mayRequest']);
        $this->ask($person, ['courseId' => $open->id], $personal)->assertStatus(201);
    }

    public function test_another_persons_open_request_is_nothing_to_the_caller(): void
    {
        $course = $this->course();
        [$asker, $askerAs] = $this->signedIn();
        $this->ask($asker, ['courseId' => $course->id], $askerAs)->assertStatus(201);
        [, $other] = $this->signedIn();
        [, $admin] = $this->eventsAdmin();

        foreach ([$other, $admin] as $as) {
            $this->assertSame(['classRequest' => null, 'mayRequest' => true, 'missing' => null, 'instructor' => null, 'instructorApplication' => null, 'mayApply' => false], ApiTestCase::withoutTags($this->yoursOf($course, $as)));
        }
        $this->assertNotNull($this->yoursOf($course, $askerAs)['classRequest']);
    }

    public function test_a_reader_by_the_relationship_is_told_what_a_course_requires_and_grants_as_a_class_of_it_names_them(): void
    {
        $course = $this->course();
        [, $keeper] = $this->signedIn([Permission::CertificationsCertificationCreate, Permission::CertificationsCertificationDelete, Permission::CertificationsCertificationEdit, Permission::CertificationsCertificationDocumentCreate, Permission::CertificationsCertificationView, Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView]);
        $shop = (string) $this->callOperationFromRead('POST', '/api/v1/certifications', ['name' => 'Shop safety '.$this->unknownId()->value], $keeper)->assertStatus(201)->json('id');
        $saw = (string) $this->callOperationFromRead('POST', '/api/v1/certifications', ['name' => 'Saw '.$this->unknownId()->value, 'courseId' => $course->id], $keeper)->assertStatus(201)->json('id');
        $gone = (string) $this->callOperationFromRead('POST', '/api/v1/certifications', ['name' => 'Gone '.$this->unknownId()->value, 'courseId' => $course->id], $keeper)->assertStatus(201)->json('id');
        $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course->id, ['requiredCertificationIds' => [$shop]], $keeper)->assertStatus(200);
        $this->callOperationFromRead('DELETE', '/api/v1/certifications/'.$gone, headers: $keeper)->assertStatus(200);
        [, $nonmember] = $this->signedIn();
        [, $member] = $this->memberSignedIn(fn (): Membership => $this->fixture->inGoodStanding());

        foreach ([$nonmember, $member] as $as) {
            $read = (array) $this->callOperation('GET', '/api/v1/courses/'.$course->id, headers: $as)->assertStatus(200)->json();
            $listed = $this->itemOf($as, $course->id);
            foreach ([$read, $listed] as $answer) {
                $this->assertSame([$shop], array_column((array) $answer['requiredCertifications'], 'id'));
                $this->assertSame([$saw], array_column((array) $answer['grantedCertifications'], 'id'), 'One deleted is left out.');
                $this->assertStringStartsWith('Saw ', (string) (((array) $answer['grantedCertifications'])[0]['name'] ?? ''));
            }
        }
    }

    public function test_a_key_that_manages_courses_alone_is_given_back_what_it_sets(): void
    {
        $course = $this->course();

        $changed = $this->callOperationFromRead('PATCH', '/api/v1/courses/'.$course->id, ['name' => 'Renamed '.$this->unknownId()->value], $this->key([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete]))->assertStatus(200);

        $this->assertArrayHasKey('access', (array) $changed->json());
        $this->assertArrayHasKey('instructorCertification', (array) $changed->json());
    }

    /**
     * The refusals for a missing permission counted against a person (SEC-28).
     *
     * @param  Person  $person  The person.
     */
    private function refusalsCountedFor(Person $person): int
    {
        return (int) DB::table('security_events')->where('type', 'permissionRefused')->where('subject', 'person:'.$person->public_id)->sum('count');
    }

    /**
     * The ids among some that the list gives a caller, in the list's order, every page read.
     *
     * @param  array<string, string>  $as  Who calls.
     * @param  list<string>  $among  The course ids looked for.
     * @param  string  $query  More of the query.
     * @return list<string>
     */
    private function listedAmong(array $as, array $among, string $query = ''): array
    {
        $ids = [];
        foreach ($this->listedItems($as, $query) as $item) {
            if (in_array($item['id'], $among, true)) {
                $ids[] = (string) $item['id'];
            }
        }
        $order = array_flip($among);
        usort($ids, static fn (string $one, string $other): int => $order[$one] <=> $order[$other]);

        return $ids;
    }

    /**
     * One course as the list gives it to a caller.
     *
     * @param  array<string, string>  $as  Who calls.
     * @param  string  $id  The course's id.
     * @return array<string, mixed>
     */
    private function itemOf(array $as, string $id): array
    {
        foreach ($this->listedItems($as) as $item) {
            if ($item['id'] === $id) {
                return $item;
            }
        }
        $this->fail('The course is not listed.');
    }

    /**
     * Every course the list gives a caller.
     *
     * @param  array<string, string>  $as  Who calls.
     * @param  string  $query  More of the query.
     * @return list<array<string, mixed>>
     */
    private function listedItems(array $as, string $query = ''): array
    {
        $items = [];
        $cursor = null;
        do {
            $response = $this->callOperation('GET', '/api/v1/courses?limit=200'.$query.($cursor === null ? '' : '&cursor='.$cursor), headers: $as)->assertStatus(200);
            foreach ((array) $response->json('items') as $item) {
                /** @var array<string, mixed> $item */
                $items[] = $item;
            }
            $next = $response->json('nextCursor');
            $cursor = is_string($next) ? $next : null;
        } while ($cursor !== null);

        return $items;
    }

    /**
     * What a course is to the caller, as reading it by its id answers.
     *
     * @param  CourseDetails  $course  The course.
     * @param  array<string, string>  $as  Who calls.
     * @return array{classRequest: ?array<string, mixed>, mayRequest: bool, missing: ?array<string, mixed>}
     */
    private function yoursOf(CourseDetails $course, array $as): array
    {
        /** @var array{classRequest: ?array<string, mixed>, mayRequest: bool, missing: ?array<string, mixed>} */
        return (array) $this->callOperation('GET', '/api/v1/courses/'.$course->id, headers: $as)->assertStatus(200)->json('yours');
    }

    /**
     * A key that calls alone, given some permissions, and the header that names it.
     *
     * @param  list<Permission>  $permissions  What it is given; none for one that may read every event and nothing of the courses.
     * @return array<string, string>
     */
    private function key(array $permissions): array
    {
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::EventsCourseView, Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsEventView, Permission::EventsEventPublisherView]);
        $key = $this->callOperationFromRead('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->ids->next()->value,
            'expiresAt' => CarbonImmutable::now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions === [] ? [Permission::EventsEventView, Permission::EventsEventPublisherView] : $permissions),
        ], $admin)->assertStatus(201)->json('key');

        return ['MH-Integration-Key' => (string) $key];
    }

    /**
     * How many statements some work runs.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function statementsOf(\Closure $work): int
    {
        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });
        $before = $count;
        $work();

        return $count - $before;
    }
}
