<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Contracts\PermissionAnswer;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\SignIn\SignInFactor;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\InstructorPay\CoursePayArrangement;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Services\InstructorPay\PayArrangementReader;
use App\Services\Permissions\RoleGrantService;
use App\Support\Api\Caller;
use App\Support\Permissions\StartingRoles;
use App\Support\Refusal;

/**
 * Who may set how the instructors of a class are paid, and who reads it (docs/design.md INS-3, PRM-2,
 * PRM-3, PRM-12): setting stands apart from the levels and is given to the starting events and treasurer
 * roles, and to the system admin through every permission; reading is the view level of money. An
 * instructor of the class, a member and a key set nothing, and the field is left out for a reader without
 * the permission. Whoever may set it reads it too, so no answer to a set gives a caller what a read
 * withholds. A key reads it with the view permission and sets nothing, and a personal token neither sets it
 * nor reads it. A page of courses or of classes reads it in a fixed number of statements.
 */
final class PayArrangementPermissionsTest extends InstructorPayTestCase
{
    public function test_each_starting_role_sets_and_reads_as_its_permissions_say(): void
    {
        [$event] = $this->taughtClass();
        $course = $this->courseOf($event);
        $expected = [
            StartingRoles::SYSTEM_ADMIN => [true, true],
            StartingRoles::BOARD => [false, true],
            StartingRoles::MEMBERSHIP => [false, true],
            'Treasurer' => [true, true],
            StartingRoles::EVENTS => [true, true],
            'Communications' => [false, false],
            'Employee' => [false, true],
        ];

        foreach ($expected as $name => [$sets, $reads]) {
            $as = $this->holding($name);
            $set = $this->setCourse($course, ['type' => 'none'], $as);
            $this->assertSame($sets ? 200 : 403, $set->status(), "{$name} setting a course's arrangement.");
            $this->assertSame($sets ? 200 : 403, $this->setEvent($event, ['type' => 'none'], $as)->status(), "{$name} setting a class's.");
            $this->assertSame($sets ? 200 : 403, $this->clearEvent($event, $as)->status(), "{$name} clearing a class's.");
            $this->assertSame($reads, array_key_exists('payArrangement', (array) $this->managed($event, $as)->assertStatus(200)->json()), "{$name} given the class's field.");
            $this->assertSame($reads, array_key_exists('payArrangement', (array) $this->course($course, $as)->assertStatus(200)->json()), "{$name} given the course's field.");
        }
    }

    public function test_a_holder_of_the_money_view_level_reads_it_and_a_reader_without_it_is_not_given_the_field(): void
    {
        [$event] = $this->taughtClass();
        [, $admin] = $this->payAdmin();
        $this->setEvent($event, ['type' => 'perAttendee', 'amount' => $this->amount(700)], $admin)->assertStatus(200);
        [, $moneyViewer] = $this->signedIn([Permission::MoneyInstructorPayView, Permission::EventsEventViewAll, Permission::EventsCourseView]);
        [, $eventsViewer] = $this->signedIn([Permission::EventsEventViewAll, Permission::EventsCourseView]);

        $this->managed($event, $moneyViewer)->assertStatus(200)->assertJsonPath('payArrangement.type', 'perAttendee');
        $this->setEvent($event, ['type' => 'none'], $moneyViewer)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $answer = $this->managed($event, $eventsViewer)->assertStatus(200);
        $this->assertArrayNotHasKey('payArrangement', (array) $answer->json());
        $this->assertArrayNotHasKey('payArrangement', (array) $this->course($this->courseOf($event), $eventsViewer)->assertStatus(200)->json());
        $this->assertStringContainsString('no-store', (string) $this->managed($event, $moneyViewer)->headers->get('Cache-Control'));
    }

    public function test_an_instructor_of_the_class_a_member_and_a_key_set_nothing(): void
    {
        [$event, [$teacher]] = $this->taughtClass();
        $course = $this->courseOf($event);
        [, $asTeacher] = $this->signedIn(person: $teacher);
        [, $asMember] = $this->signedIn(person: $this->member(null));

        foreach (['an instructor of the class' => $asTeacher, 'a member' => $asMember] as $who => $as) {
            $this->assertContains($this->setCourse($course, ['type' => 'none'], $as)->status(), [403, 404], $who);
            $this->assertContains($this->setEvent($event, ['type' => 'none'], $as)->status(), [403, 404], $who);
            $this->assertContains($this->clearEvent($event, $as)->status(), [403, 404], $who);
            $this->assertArrayNotHasKey('payArrangement', (array) $this->course($course, $as)->json(), $who);
            $this->assertSame(403, $this->managed($event, $as)->status(), $who);
        }
        $this->course($course, $asTeacher)->assertStatus(403);
        $this->assertSame(0, $this->stored(CoursePayArrangement::class)->where('course_id', $course->id)->count());

        $key = new Caller(CredentialType::IntegrationKey, integrationKeyId: $this->unknownId());
        $this->assertInstanceOf(Refusal::class, $this->app->make(PermissionAnswer::class)->forRecord($key, Permission::MoneyPayArrangementSet, $course));
        $this->assertTrue(Permission::MoneyPayArrangementSet->personOnly(), 'No key may set it.');
        $this->assertFalse(Permission::MoneyInstructorPayView->personOnly(), 'A key may read it.');
        $this->assertNull(Permission::MoneyPayArrangementSet->level(), 'It stands apart from the levels.');
    }

    public function test_a_holder_of_the_set_permission_alone_reads_it_wherever_it_is_given(): void
    {
        [$event] = $this->taughtClass();
        $course = $this->courseOf($event);
        [, $setter] = $this->signedIn([Permission::MoneyPayArrangementSet, Permission::EventsEventViewAll, Permission::EventsCourseView]);

        $this->setCourse($course, ['type' => 'perAttendee', 'amount' => $this->amount(900)], $setter)->assertStatus(200)->assertJsonPath('type', 'perAttendee');
        $this->course($course, $setter)->assertStatus(200)->assertJsonPath('payArrangement.type', 'perAttendee');
        $this->managed($event, $setter)->assertStatus(200)->assertJsonPath('payArrangement.type', 'perAttendee')->assertJsonPath('payArrangement.fromCourse', true);
        $this->clearEvent($event, $setter)->assertStatus(200)->assertJsonPath('type', 'perAttendee');
        // Every page is followed: the courses other tests of the run left come before this one.
        $listed = null;
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/courses?limit=100'.($cursor === null ? '' : '&cursor='.$cursor), headers: $setter)->assertStatus(200);
            $listed = array_column((array) $page->json('items'), null, 'id')[$course->public_id] ?? null;
            $cursor = $page->json('nextCursor');
        } while ($listed === null && is_string($cursor));
        $this->assertSame('perAttendee', $listed['payArrangement']['type'] ?? null);
    }

    public function test_a_key_reads_it_with_the_view_permission_and_sets_nothing_and_a_personal_token_neither_sets_nor_reads_it(): void
    {
        [$event] = $this->taughtClass();
        $course = $this->courseOf($event);
        [, $admin] = $this->payAdmin();
        $this->setCourse($course, ['type' => 'perAttendee', 'amount' => $this->amount(700)], $admin)->assertStatus(200);
        $made = $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Pay reader '.$this->unknownId()->value, 'permissions' => [Permission::MoneyInstructorPayView->value, Permission::EventsEventViewAll->value, Permission::EventsCourseView->value], 'expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z')], $this->holding(StartingRoles::SYSTEM_ADMIN));
        $made->assertStatus(201);
        $key = ['MH-Integration-Key' => (string) $made->json('key')];

        $this->managed($event, $key)->assertStatus(200)->assertJsonPath('payArrangement.type', 'perAttendee');
        $this->course($course, $key)->assertStatus(200)->assertJsonPath('payArrangement.type', 'perAttendee');
        $this->setCourse($course, ['type' => 'none'], $key)->assertStatus(403);
        $this->setEvent($event, ['type' => 'none'], $key)->assertStatus(403);
        $this->clearEvent($event, $key)->assertStatus(403);

        [, $token] = $this->signedIn([Permission::MoneyPayArrangementSet, Permission::MoneyInstructorPayView, Permission::EventsEventViewAll, Permission::EventsCourseView], TokenScope::PersonalToken);
        $this->setCourse($course, ['type' => 'none'], $token)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->setEvent($event, ['type' => 'none'], $token)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->clearEvent($event, $token)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->managed($event, $token)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->assertSame('perAttendee', $this->stored(CoursePayArrangement::class)->where('course_id', $course->id)->sole()->type);
    }

    public function test_a_page_of_ten_reads_the_arrangements_in_as_many_statements_as_a_page_of_two(): void
    {
        [, $as] = $this->payAdmin();
        $make = function (int $count) use ($as): array {
            $events = [];
            for ($index = 0; $index < $count; $index++) {
                [$event, $people] = $this->taughtClass(2);
                $this->setCourse($this->courseOf($event), ['type' => 'flat', 'amount' => $this->amount(5000), 'per' => 'class'], $as)->assertStatus(200);
                if ($index % 2 === 0) {
                    $this->setEvent($event, ['type' => 'none', 'shares' => [['personId' => $people[0]->public_id, 'percent' => 60], ['personId' => $people[1]->public_id, 'percent' => 40]]], $as)->assertStatus(200);
                }
                $events[] = $event;
            }

            return $events;
        };
        $two = $make(2);
        $ten = $make(10);
        $reader = $this->app->make(PayArrangementReader::class);
        $reader->ofEvents($two);

        $this->assertSame($this->statementsOf(static fn (): array => $reader->ofEvents($two)), $this->statementsOf(static fn (): array => $reader->ofEvents($ten)), 'A page of classes.');
        $twoCourses = array_map(fn (Event $event): Course => $this->courseOf($event), $two);
        $tenCourses = array_map(fn (Event $event): Course => $this->courseOf($event), $ten);
        $this->assertSame($this->statementsOf(static fn (): array => $reader->ofCourses($twoCourses)), $this->statementsOf(static fn (): array => $reader->ofCourses($tenCourses)), 'A page of courses.');
        $this->assertSame(1, $this->statementsOf(static fn (): array => $reader->ofCourses($tenCourses)));
    }

    /**
     * A person who holds a starting role, with a live second factor, and the header that names them.
     *
     * @param  string  $name  The role's starting name.
     * @return array<string, string>
     */
    private function holding(string $name): array
    {
        $person = $this->people->withSignIn();
        $role = $this->stored(Role::class)->where('starting_key', StartingRoles::keyOf($name))->sole();
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($person, $role, null, null));
        $made = $this->callers->signedIn($person);
        $this->app->make(SignInSessions::class)->prove($made['session'], SignInFactor::AuthenticatorCode);

        return $made['headers'];
    }
}
