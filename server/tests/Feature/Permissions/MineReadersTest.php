<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\ReauthenticationVerifier;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Catalogue\TokenScope;
use App\Enums\SignIn\SignInFactor;
use App\Models\AccessCards\AccessCard;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Services\AccessCards\AccessCards;
use App\Services\Programs\ProgramInstructors;
use App\Services\SecondFactor\SecondFactorService;
use App\Services\Sessions\SessionInstructors;
use App\Support\AccessCards\AccessCardNumber;
use App\Support\ActedBy;
use App\Support\Refusal;
use PragmaRX\Google2FA\Google2FA;
use Tests\Feature\Registrations\RegistrationsTestCase;
use Tests\Support\Api\ScriptedReauthentications;

/**
 * The readers away from a route that ask a resource's every-record key and its mine twin together, one of each
 * class: a guard of the route, a field shown with a permission, an include, a report and a task list. Each was asked
 * for a key that a role and a relationship both gave, and each must still answer the person a relationship gives
 * it, as it answered them before the key became two (docs/design.md PRM-15). A reader that asked the every-record
 * key alone would answer roles alone, and each test here would fail.
 */
final class MineReadersTest extends RegistrationsTestCase
{
    public function test_a_guard_asks_a_recent_reauthentication_of_an_admin_and_not_of_the_person_acting_on_their_own_record(): void
    {
        $this->swap(ReauthenticationVerifier::class, new ScriptedReauthentications);
        [$member, $asMember] = $this->holding([]);
        $own = $this->cardOf($member);
        [, $asAdmin] = $this->holding([Permission::MembersPersonView, Permission::AccessAccessCardView, Permission::AccessAccessCardDelete]);
        $other = $this->people->person();
        $theirs = $this->cardOf($other);

        $this->callOperationFromRead('DELETE', '/api/v1/people/'.$other->public_id.'/accessCards/'.$theirs->public_id, headers: $asAdmin)
            ->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->callOperationFromRead('DELETE', '/api/v1/people/'.$member->public_id.'/accessCards/'.$own->public_id, headers: $asMember)->assertStatus(200);
        $this->assertNotNull($this->stored(AccessCard::class)->whereKey($own->id)->value('unassigned_at'));
    }

    public function test_a_field_shown_with_a_permission_is_given_to_the_instructor_of_the_class_whose_roster_it_is(): void
    {
        $session = $this->classOf();
        $this->registrations->byAdmin($session, $this->people->person(), $this->people->person());
        [$instructor, $asInstructor] = $this->holding([]);
        $this->teach($session, [$instructor]);

        $items = (array) $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/registrations', headers: $asInstructor)->assertStatus(200)->json('items');

        $this->assertCount(1, $items);
        $this->assertArrayHasKey('emailHint', $items[0]);
    }

    public function test_an_include_is_given_to_the_person_whose_record_it_is(): void
    {
        [$member, $asMember] = $this->holding([]);
        $this->cardOf($member);

        $read = $this->callOperation('GET', '/api/v1/people/'.$member->public_id.'?include=accessCards', headers: $asMember)->assertStatus(200);

        $this->assertCount(1, (array) $read->json('included.accessCards.items'));
    }

    public function test_a_report_of_people_gives_an_instructor_their_students_and_nobody_else(): void
    {
        $session = $this->classOf();
        $student = $this->people->person();
        $this->registrations->byAdmin($session, $student, $this->people->person());
        $this->people->person();
        [$instructor, $asInstructor] = $this->holding([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView]);
        $this->teach($session, [$instructor]);

        $rows = (array) $this->callOperation('POST', '/api/v1/reports/peopleList/runs', [], $asInstructor)->assertStatus(202)->json('result.rows');

        $this->assertSame([$student->public_id], array_column($rows, 'personId'));
    }

    public function test_a_report_of_people_gives_no_row_to_a_holder_of_the_list_of_people_without_the_permission_to_view_people(): void
    {
        $this->people->person();
        [, $asLister] = $this->holding([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonListView]);

        $rows = (array) $this->callOperation('POST', '/api/v1/reports/peopleList/runs', [], $asLister)->assertStatus(202)->json('result.rows');

        $this->assertSame([], $rows, 'The list of people gives such a caller nobody, their own row included.');
    }

    public function test_a_task_list_is_listed_to_a_person_who_holds_a_role_it_is_given_and_to_nobody_else(): void
    {
        [, $asManager] = $this->holding([Permission::SystemGlobalAdmin]);
        [, $asWorker, $role] = $this->holdingRole([Permission::MembersPersonView]);
        [, $asOther] = $this->holding([Permission::MembersPersonView]);
        $this->assertNotNull($role);
        $this->callOperationFromRead('PATCH', '/api/v1/taskLists/'.TaskListKey::GoneQuiet->value, ['roleIds' => [$role->public_id]], $asManager)->assertStatus(200);

        $this->assertContains(TaskListKey::GoneQuiet->value, array_column((array) $this->callOperation('GET', '/api/v1/taskLists', headers: $asWorker)->assertStatus(200)->json('items'), 'key'));
        $this->assertNotContains(TaskListKey::GoneQuiet->value, array_column((array) $this->callOperation('GET', '/api/v1/taskLists', headers: $asOther)->assertStatus(200)->json('items'), 'key'));
    }

    public function test_a_narrowed_token_is_asked_the_admin_work_where_its_operation_is_built_in_for_nobody_whoever_its_resource_s_other_operations_are(): void
    {
        $person = $this->people->withSignIn();
        $this->grantRoleWithPermissions($person, [Permission::SystemRoleView, Permission::MoneyInvoiceView, Permission::MoneyAccountView, Permission::MembersPersonView]);
        $factors = $this->app->make(SecondFactorService::class);
        $secret = $factors->newAuthenticator($person)->secret;
        $this->assertNotInstanceOf(Refusal::class, $factors->setUpAuthenticator($person, 'Phone', $secret, $this->app->make(Google2FA::class)->getCurrentOtp($secret)));
        $narrowed = $this->tokenOf($person, [TokenScope::SystemRead, TokenScope::MoneyRead, TokenScope::MembersRead]);
        $whole = $this->tokenOf($person, [TokenScope::SystemRead, TokenScope::MoneyRead, TokenScope::MembersRead, TokenScope::RolePowers]);

        foreach (['/api/v1/roles', '/api/v1/invoices'] as $path) {
            $this->callOperation('GET', $path, headers: $narrowed)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
            $response = $this->callOperation('GET', $path, headers: $whole);
            $this->assertSame(200, $response->status(), $path.' '.$response->getContent());
        }
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/permissions', headers: $narrowed)->assertStatus(200);
    }

    /**
     * A person signed in with a second factor just proven, who holds a role of exactly some permissions.
     *
     * @param  list<Permission>  $permissions  What the role holds; none for no role.
     * @return array{0: Person, 1: array<string, string>} The person, and the header that names them.
     */
    private function holding(array $permissions): array
    {
        [$person, $headers] = $this->holdingRole($permissions);

        return [$person, $headers];
    }

    /**
     * A person signed in with a second factor just proven, with the role of exactly some permissions they hold.
     *
     * @param  list<Permission>  $permissions  What the role holds; none for no role.
     * @return array{0: Person, 1: array<string, string>, 2: ?Role} The person, the header that names them, and the role.
     */
    private function holdingRole(array $permissions): array
    {
        $made = $this->callers->signedIn();
        $this->app->make(SignInSessionRepository::class)->verifyFactor($made['session'], SignInFactor::AuthenticatorCode);

        return [$made['person'], $made['headers'], $permissions === [] ? null : $this->grantRoleWithPermissions($made['person'], $permissions)];
    }

    /**
     * The header of a personal token of a person, with some scopes.
     *
     * @param  Person  $person  Whose it is.
     * @param  list<TokenScope>  $scopes  What it may do.
     * @return array<string, string>
     */
    private function tokenOf(Person $person, array $scopes): array
    {
        return $this->callers->withPersonalToken($person, $scopes)['headers'];
    }

    /**
     * A card assigned to a person through the part's service.
     *
     * @param  Person  $person  Whose it is.
     */
    private function cardOf(Person $person): AccessCard
    {
        $number = AccessCardNumber::parse(substr(bin2hex(random_bytes(12)), 0, 24));
        $this->assertNotNull($number);
        $card = $this->app->make(AccessCards::class)->assign($person, $number, 'Sample card', null, ActedBy::system());
        $this->assertInstanceOf(AccessCard::class, $card);

        return $card;
    }

    /**
     * A session of a program.
     */
    private function classOf(): Session
    {
        $program = $this->ground->twoPriceProgram($this->money(3000), $this->money(4500), $this->money(0));

        return $this->sessions->twoPriceClass($this->ground->area(), $this->category, $program, $this->at(10));
    }

    /**
     * Make people instructors of a class and its program.
     *
     * @param  Session  $session  The class.
     * @param  list<Person>  $people  The instructors.
     */
    private function teach(Session $session, array $people): void
    {
        $program = $this->stored(Program::class)->whereKey($session->program_id)->sole();
        foreach ($people as $person) {
            $this->app->make(ProgramInstructors::class)->add(null, $program, $person);
        }
        $this->assertTrue($this->app->make(SessionInstructors::class)->set($session, $people));
    }
}
