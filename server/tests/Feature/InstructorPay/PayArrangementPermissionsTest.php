<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorPay;

use App\Contracts\Authorizer;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Enums\SignIn\SignInFactor;
use App\Models\InstructorPay\ProgramPayArrangement;
use App\Models\Permissions\Role;
use App\Models\Permissions\RoleGrant;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Services\InstructorPay\PayArrangementReader;
use App\Services\Permissions\RoleGrantService;
use App\Support\ActedBy;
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
 * nor reads it. A page of programs or of classes reads it in a fixed number of statements.
 */
final class PayArrangementPermissionsTest extends InstructorPayTestCase
{
    public function test_each_starting_role_sets_and_reads_as_its_permissions_say(): void
    {
        [$session] = $this->taughtClass();
        $program = $this->programOf($session);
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
            $set = $this->setProgram($program, ['type' => 'none'], $as);
            $this->assertSame($sets ? 200 : 403, $set->status(), "{$name} setting a program's arrangement.");
            $this->assertSame($sets ? 200 : 403, $this->setSession($session, ['type' => 'none'], $as)->status(), "{$name} setting a class's.");
            $this->assertSame($sets ? 200 : 403, $this->clearSession($session, $as)->status(), "{$name} clearing a class's.");
            $this->assertSame($reads, array_key_exists('payArrangement', (array) $this->managed($session, $as)->assertStatus(200)->json()), "{$name} given the class's field.");
            $this->assertSame($reads, array_key_exists('payArrangement', (array) $this->program($program, $as)->assertStatus(200)->json()), "{$name} given the program's field.");
        }
    }

    public function test_a_holder_of_the_money_view_level_reads_it_and_a_reader_without_it_is_not_given_the_field(): void
    {
        [$session] = $this->taughtClass();
        [, $admin] = $this->payAdmin();
        $this->setSession($session, ['type' => 'perAttendee', 'amount' => $this->amount(700)], $admin)->assertStatus(200);
        [, $moneyViewer] = $this->signedIn([Permission::MoneyPersonEarningView, Permission::MoneyPersonPaymentView, Permission::EventsSessionView, Permission::EventsSessionPublisherView, Permission::EventsProgramView]);
        [, $sessionsViewer] = $this->signedIn([Permission::EventsSessionView, Permission::EventsSessionPublisherView, Permission::EventsProgramView]);

        $this->managed($session, $moneyViewer)->assertStatus(200)->assertJsonPath('payArrangement.type', 'perAttendee');
        $this->setSession($session, ['type' => 'none'], $moneyViewer)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $response = $this->managed($session, $sessionsViewer)->assertStatus(200);
        $this->assertArrayNotHasKey('payArrangement', (array) $response->json());
        $this->assertArrayNotHasKey('payArrangement', (array) $this->program($this->programOf($session), $sessionsViewer)->assertStatus(200)->json());
        $this->assertStringContainsString('no-store', (string) $this->managed($session, $moneyViewer)->headers->get('Cache-Control'));
    }

    public function test_an_instructor_of_the_class_a_member_and_a_key_set_nothing(): void
    {
        [$session, [$teacher]] = $this->taughtClass();
        $program = $this->programOf($session);
        [, $asTeacher] = $this->signedIn(person: $teacher);
        [, $asMember] = $this->signedIn(person: $this->member(null));

        foreach (['an instructor of the class' => $asTeacher, 'a member' => $asMember] as $who => $as) {
            $this->assertContains($this->setProgram($program, ['type' => 'none'], $as)->status(), [403, 404], $who);
            $this->assertContains($this->setSession($session, ['type' => 'none'], $as)->status(), [403, 404], $who);
            $this->assertContains($this->clearSession($session, $as)->status(), [403, 404], $who);
            $this->assertArrayNotHasKey('payArrangement', (array) $this->program($program, $as)->json(), $who);
            $this->assertArrayNotHasKey('payArrangement', (array) $this->managed($session, $as)->assertStatus(200)->json(), $who);
        }
        $this->program($program, $asTeacher)->assertStatus(200);
        $this->assertSame(0, $this->stored(ProgramPayArrangement::class)->where('program_id', $program->id)->count());

        $key = new Caller(CredentialType::IntegrationKey, integrationKeyId: $this->unknownId());
        $this->assertInstanceOf(Refusal::class, $this->app->make(Authorizer::class)->checkRecord($key, Permission::MoneyPayArrangementEdit, $program));
    }

    public function test_a_holder_of_the_set_permission_alone_reads_it_wherever_it_is_given(): void
    {
        [$session] = $this->taughtClass();
        $program = $this->programOf($session);
        [, $setter] = $this->signedIn([Permission::MoneyPayArrangementDelete, Permission::MoneyPayArrangementEdit, Permission::EventsSessionView, Permission::EventsSessionPublisherView, Permission::EventsProgramView]);

        $this->setProgram($program, ['type' => 'perAttendee', 'amount' => $this->amount(900)], $setter)->assertStatus(200)->assertJsonPath('type', 'perAttendee');
        $this->program($program, $setter)->assertStatus(200)->assertJsonPath('payArrangement.type', 'perAttendee');
        $this->managed($session, $setter)->assertStatus(200)->assertJsonPath('payArrangement.type', 'perAttendee')->assertJsonPath('payArrangement.fromProgram', true);
        $this->clearSession($session, $setter)->assertStatus(200)->assertJsonPath('type', 'perAttendee');
        // Every page is followed: the programs other tests of the run left come before this one.
        $listed = null;
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/programs?limit=100'.($cursor === null ? '' : '&cursor='.$cursor), headers: $setter)->assertStatus(200);
            $listed = array_column((array) $page->json('items'), null, 'id')[$program->public_id] ?? null;
            $cursor = $page->json('nextCursor');
        } while ($listed === null && is_string($cursor));
        $this->assertSame('perAttendee', $listed['payArrangement']['type'] ?? null);
    }

    public function test_a_key_reads_it_with_the_view_permission_and_sets_nothing_and_a_personal_token_neither_sets_nor_reads_it(): void
    {
        [$session] = $this->taughtClass();
        $program = $this->programOf($session);
        [, $admin] = $this->payAdmin();
        $this->setProgram($program, ['type' => 'perAttendee', 'amount' => $this->amount(700)], $admin)->assertStatus(200);
        $made = $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Pay reader '.$this->unknownId()->value, 'permissions' => [Permission::MoneyPersonEarningView, Permission::MoneyPersonPaymentView->value, Permission::EventsSessionView, Permission::EventsSessionPublisherView->value, Permission::EventsProgramView->value], 'expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z')], $this->holding(StartingRoles::SYSTEM_ADMIN));
        $made->assertStatus(201);
        $key = ['MH-Integration-Key' => (string) $made->json('key')];

        $this->managed($session, $key)->assertStatus(200)->assertJsonPath('payArrangement.type', 'perAttendee');
        $this->program($program, $key)->assertStatus(200)->assertJsonPath('payArrangement.type', 'perAttendee');
        $this->setProgram($program, ['type' => 'none'], $key)->assertStatus(403);
        $this->setSession($session, ['type' => 'none'], $key)->assertStatus(403);
        $this->clearSession($session, $key)->assertStatus(403);
        $this->assertSame('perAttendee', $this->stored(ProgramPayArrangement::class)->where('program_id', $program->id)->sole()->type);
    }

    public function test_a_page_of_ten_reads_the_arrangements_in_as_many_statements_as_a_page_of_two(): void
    {
        [, $as] = $this->payAdmin();
        $make = function (int $count) use ($as): array {
            $sessions = [];
            for ($index = 0; $index < $count; $index++) {
                [$session, $people] = $this->taughtClass(2);
                $this->setProgram($this->programOf($session), ['type' => 'flat', 'amount' => $this->amount(5000)], $as)->assertStatus(200);
                if ($index % 2 === 0) {
                    $this->setSession($session, ['type' => 'none', 'shares' => [['personId' => $people[0]->public_id, 'percent' => 60], ['personId' => $people[1]->public_id, 'percent' => 40]]], $as)->assertStatus(200);
                }
                $sessions[] = $session;
            }

            return $sessions;
        };
        $two = $make(2);
        $ten = $make(10);
        $reader = $this->app->make(PayArrangementReader::class);
        $reader->ofSessions($two);

        $this->assertSame($this->statementsOf(static fn (): array => $reader->ofSessions($two)), $this->statementsOf(static fn (): array => $reader->ofSessions($ten)), 'A page of classes.');
        $twoPrograms = array_map(fn (Session $session): Program => $this->programOf($session), $two);
        $tenPrograms = array_map(fn (Session $session): Program => $this->programOf($session), $ten);
        $this->assertSame($this->statementsOf(static fn (): array => $reader->ofPrograms($twoPrograms)), $this->statementsOf(static fn (): array => $reader->ofPrograms($tenPrograms)), 'A page of programs.');
        $this->assertSame(1, $this->statementsOf(static fn (): array => $reader->ofPrograms($tenPrograms)));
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
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->grantRole($person, $role, null, ActedBy::system()));
        $made = $this->callers->signedIn($person);
        $this->app->make(SignInSessionRepository::class)->verifyFactor($made['session'], SignInFactor::AuthenticatorCode);

        return $made['headers'];
    }
}
