<?php

declare(strict_types=1);

namespace Tests\Feature\Programs;

use App\Contracts\Memberships\MembershipRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\Programs\RosterScope;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Support\Memberships\NewMembership;
use App\Support\Refusal;

/**
 * The list of people for an instructor (docs/design.md EVT-1, API-5, PRM-15): their students alone,
 * searched by the display name and kept to one program, each row with the id, the display name and whether
 * they gave a photo and nothing else; any other filter refused. Who completed a program is asked only by a
 * caller who may view the holdings of what it grants, a holding limited to the program counting. A caller
 * who lists every person is answered, with `registeredForProgramId`, the program's registrants alone, and
 * with `completedProgramId` or `notCompletedProgramId` everyone who has, or has not, completed it. An
 * instructor of a program kept to those not completed is given exactly their roster and the members in
 * good standing who have not completed it, on full pages. A member who teaches nothing is refused as
 * before. The clock stands still in each test.
 */
final class StudentListTest extends StudentsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_an_instructor_lists_their_students_alone_by_search_and_by_program(): void
    {
        [$first, $firstProgram] = $this->scopedClass(RosterScope::Registered);
        [$second] = $this->scopedClass(RosterScope::Registered);
        $other = $this->aClass(programId: $firstProgram->public_id);
        $instructor = $this->member(null);
        $this->teach($first, [$instructor]);
        $this->teach($second, [$instructor]);
        [$one, $two, $elsewhere, $nobody] = [$this->member(null), $this->member(null), $this->member(null), $this->member(null)];
        $this->registered($first, $one);
        $this->registered($second, $two);
        $this->registered($other, $elsewhere);
        $all = [$one, $two, $elsewhere, $nobody];
        $as = $this->live($instructor);

        $this->assertEqualsCanonicalizing(self::ids($one, $two), $this->listedIds($as, $all));
        $this->assertSame(self::ids($one), $this->listedIds($as, $all, 'search='.rawurlencode($one->display_name)));
        $this->assertSame(self::ids($one), $this->listedIds($as, $all, 'registeredForProgramId='.$firstProgram->public_id));
        $this->assertEqualsCanonicalizing(self::ids($one, $two), $this->listedIds($as, $all, 'sort=-createdAt'));
        $this->callOperation('GET', '/api/v1/people?status=good', headers: $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/people', headers: $this->live($nobody))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
    }

    public function test_a_token_without_the_admin_work_of_an_instructor_who_holds_the_list_by_a_role_lists_their_students_alone(): void
    {
        [$session] = $this->scopedClass(RosterScope::Registered);
        $instructor = $this->member(null);
        $this->teach($session, [$instructor]);
        $this->grantPermissionsTo($instructor, [Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]);
        [$student, $nobody] = [$this->member(null), $this->member(null)];
        $this->registered($session, $student);
        $area = $this->personalToken($instructor, [TokenScope::MembersRead]);

        $this->assertSame(self::ids($student), $this->listedIds($area, [$student, $nobody]), 'The relationship is no admin work: their students, and nobody their role alone gives.');
        $this->assertSame(self::ids($nobody), $this->listedIds($this->personalToken($instructor), [$student, $nobody], 'search='.rawurlencode($nobody->display_name)), 'With everything, the role gives the whole list.');
    }

    public function test_a_row_holds_the_id_the_display_name_and_whether_a_photo_was_given_and_nothing_else(): void
    {
        [$session] = $this->scopedClass(RosterScope::Registered);
        $instructor = $this->member(null);
        $this->teach($session, [$instructor]);
        $student = $this->member(null);
        $this->registered($session, $student);

        $items = (array) $this->callOperation('GET', '/api/v1/people', headers: $this->live($instructor))->assertStatus(200)->assertHeader('Cache-Control', 'no-store')->json('items');

        $this->assertCount(1, $items);
        $this->assertIsArray($items[0]);
        $this->assertEqualsCanonicalizing(['id', 'etag', 'displayName', 'photoUrl'], array_keys($items[0]));
    }

    public function test_who_completed_the_program_is_refused_without_holding_view_and_given_with_the_program_limited_holding(): void
    {
        [, $program] = $this->scopedClass(RosterScope::NotCompleted);
        $instructor = $this->member(null);
        $this->listed($program, $instructor);
        $waiting = $this->member(null);
        $query = 'notCompletedProgramId='.$program->public_id;

        $this->callOperation('GET', '/api/v1/people?'.$query, headers: $this->live($instructor))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', Permission::CertificationsCertificationHoldingView->value);
        $this->carries($program, [Permission::CertificationsCertificationView, Permission::CertificationsCertificationHoldingView]);

        $this->assertSame(self::ids($waiting), $this->listedIds($this->live($instructor), [$waiting], $query));
        $this->assertSame([], $this->listedIds($this->live($instructor), [$waiting], 'completedProgramId='.$program->public_id));
    }

    public function test_a_caller_who_lists_everyone_is_given_a_programs_registrants_and_who_has_or_has_not_completed_it_each_alone(): void
    {
        [$session, $program, $certification] = $this->scopedClass(RosterScope::NotCompleted);
        [$registrant, $waiting, $completed, $nonmember, $done] = [$this->member(null), $this->member(null), $this->member(null), $this->people->withSignIn(), $this->member(null)];
        $this->registered($session, $registrant);
        $this->registered($session, $done);
        $this->holds($completed, $certification);
        $this->holds($done, $certification);
        [, $admin] = $this->signedIn([Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView, Permission::CertificationsCertificationHoldingView]);
        $all = [$registrant, $waiting, $completed, $nonmember, $done];

        $this->assertEqualsCanonicalizing(self::ids($registrant, $done), $this->listedIds($admin, $all, 'registeredForProgramId='.$program->public_id), 'Its registrants alone, whatever its roster scope.');
        $this->assertEqualsCanonicalizing(self::ids($completed, $done), $this->listedIds($admin, $all, 'completedProgramId='.$program->public_id), 'Everyone who completed it.');
        $this->assertEqualsCanonicalizing(self::ids($registrant, $waiting, $nonmember), $this->listedIds($admin, $all, 'notCompletedProgramId='.$program->public_id), 'Everyone who has not.');
        $this->assertSame(self::ids($done), $this->listedIds($admin, $all, 'registeredForProgramId='.$program->public_id.'&completedProgramId='.$program->public_id), 'The filters keep to all they name together.');
        $this->assertSame([], $this->callOperation('GET', '/api/v1/people?completedProgramId='.$this->unknownId()->value, headers: $admin)->assertStatus(200)->json('items'), 'A program of none keeps nobody.');
    }

    public function test_an_instructor_is_given_their_roster_and_the_members_in_good_standing_not_completed_and_nobody_else_on_full_pages(): void
    {
        [$session, , $certification] = $this->scopedClass(RosterScope::NotCompleted);
        $instructor = $this->member(null);
        $this->teach($session, [$instructor]);
        $word = 'Stu'.bin2hex(random_bytes(4));
        $named = fn (string $name, int $from, int $through): Person => $this->paid($this->people->person(name: "{$word} {$name}"), $from, $through);
        $waiting = array_map(static fn (string $name): Person => $named($name, -10, 20), ['Ann', 'Ben', 'Cal', 'Dee', 'Eve']);
        $this->holds($named('Fay', -10, 20), $certification);
        $onRoster = $named('Gus', -10, 20);
        $this->holds($onRoster, $certification);
        $this->registered($session, $onRoster);
        $named('Hal', -33, -3);
        $named('Ivy', -60, -30);
        $as = $this->live($instructor);

        $found = [];
        $sizes = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/people?limit=4&search='.$word.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $as)->assertStatus(200);
            $ids = array_map(static fn (mixed $item): string => is_array($item) ? (string) $item['id'] : '', (array) $page->json('items'));
            $found = [...$found, ...$ids];
            $sizes[] = count($ids);
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        $this->assertSame(self::ids(...$waiting, ...[$onRoster]), $found, 'The members in good standing who have not completed it, and the roster whatever they hold; not one in grace, lapsed or who completed it off the roster.');
        $this->assertSame([4, 2], $sizes);
        $this->assertSame($found, array_column($this->walkedWithTotal('/api/v1/people?search='.$word, $as, 4), 'id'), 'The instructor is told how many students they are given, and no one else is counted.');
    }

    /**
     * A person given a membership of one person paid over days counted from today.
     *
     * @param  Person  $person  The holder.
     * @param  int  $from  The first day.
     * @param  int  $through  The last paid day.
     */
    private function paid(Person $person, int $from, int $through): Person
    {
        $memberships = $this->app->make(MembershipRepository::class);
        $membership = $memberships->create(new NewMembership($person, $this->fixture->plan()));
        $this->assertInstanceOf(Membership::class, $membership);
        $this->assertNotInstanceOf(Refusal::class, $memberships->recordPeriod($membership, $this->fixture->day($from), $this->fixture->day($through), MembershipWriter::Payment));

        return $person;
    }

    public function test_an_instructor_of_another_program_is_answered_an_empty_page_for_this_one(): void
    {
        [$session] = $this->scopedClass(RosterScope::Registered);
        [, $program] = $this->scopedClass(RosterScope::NotCompleted);
        $instructor = $this->member(null);
        $this->teach($session, [$instructor]);
        $this->registered($session, $this->member(null));

        $this->callOperation('GET', '/api/v1/people?registeredForProgramId='.$program->public_id, headers: $this->live($instructor))->assertStatus(200)->assertJsonPath('items', []);
    }
}
