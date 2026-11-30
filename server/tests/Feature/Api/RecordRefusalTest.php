<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\AnswerWithheld;
use App\Support\Api\OperationDeclaration;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\ResolvedPath;
use App\Support\Permissions\HoldingLimit;
use App\Support\Refusal;
use Database\Fixtures\AreaFixture;
use Database\Fixtures\CourseFixture;
use Database\Fixtures\LedgerFixture;
use Database\Fixtures\MembershipFixture;
use Database\Fixtures\PersonFixture;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Tests\Feature\IntegrationKeys\IntegrationKeysTestCase;

/**
 * Not permitted is refused whether or not the record exists, and not found is answered only to a caller
 * permitted to be told it (docs/design.md SEC-10, PRM-8): a record the caller does not reach and an id that
 * names nothing are refused with the same body, naming the same key, never one the caller holds; a part of a
 * record is looked for only under a parent the caller reached.
 */
final class RecordRefusalTest extends IntegrationKeysTestCase
{
    /** The tests of the website directory's operations, skipped while it is switched off until its form is decided again (DIR-1 to DIR-5). */
    private const array SWITCHED_OFF = ['test_an_operation_built_in_alone_names_its_mine_key_for_a_stranger_and_for_nobody'];

    private PersonFixture $people;

    #[\Override]
    protected function setUp(): void
    {
        if (in_array($this->name(), self::SWITCHED_OFF, true)) {
            $this->markTestSkipped('The website directory is switched off until its form is decided again (DIR-1 to DIR-5).');
        }
        parent::setUp();
        $this->people = $this->app->make(PersonFixture::class);
    }

    public function test_an_id_of_none_is_not_found_to_a_public_operation_and_to_a_holder_of_the_every_record_key(): void
    {
        $holder = $this->person([Permission::MembersPersonView]);

        $this->assertSame('notFound', $this->callOperation('GET', '/api/v1/events/'.$this->none())->assertStatus(404)->json('error.code'));
        $this->assertSame('notFound', $this->callOperation('GET', '/api/v1/people/'.$this->none(), headers: $holder)->assertStatus(404)->json('error.code'));
    }

    public function test_an_operation_on_the_callers_own_records_answers_an_id_of_none_not_found(): void
    {
        $member = $this->people->withSignIn();
        // No route names a record beside the mark today, so the declaration of a read of a person is marked here.
        $declared = new OperationDeclaration(...[...get_object_vars($this->declared('GET', '/api/v1/people/'.$member->public_id)), 'ownRecordsOnly' => true]);

        $answer = $this->app->make(RecordPermissions::class)->missing($declared, $this->callers->caller($member), 'personId', []);

        $this->assertSame('notFound', $answer->code->value);
    }

    public function test_a_part_under_a_parent_the_caller_reached_is_not_found_and_under_one_not_reached_is_never_looked_for(): void
    {
        $member = $this->people->withSignIn();
        $as = $this->callers->signedIn($member)['headers'];
        $stranger = $this->people->withSignIn();
        $strangersSession = $this->callers->signedIn($stranger)['session'];

        $own = $this->callOperation('DELETE', '/api/v1/people/'.$member->public_id.'/signInSessions/'.$this->none(), headers: $as);
        $anothers = $this->callOperation('DELETE', '/api/v1/people/'.$member->public_id.'/signInSessions/'.$strangersSession->public_id, headers: $as);
        $real = $this->callOperation('DELETE', '/api/v1/people/'.$stranger->public_id.'/signInSessions/'.$strangersSession->public_id, headers: $as);
        $none = $this->callOperation('DELETE', '/api/v1/people/'.$stranger->public_id.'/signInSessions/'.$this->none(), headers: $as);

        $this->assertSame('notFound', $own->assertStatus(404)->json('error.code'));
        $this->assertSame($own->getContent(), $anothers->getContent(), 'A part of another parent, under a parent the caller reached, is answered as an id of none.');
        $this->assertSame(['permissionMissing', 'members.signInSession.delete'], [$real->assertStatus(403)->json('error.code'), $real->json('error.permission')]);
        $this->assertSame($real->getContent(), $none->getContent());
        $this->assertNull(DB::table('sign_in_sessions')->where('public_id', $strangersSession->public_id)->value('ended_at'), 'The stranger\'s session is not ended.');
    }

    public function test_a_caller_with_the_mine_key_alone_is_refused_a_stranger_and_nobody_alike_naming_the_every_record_key(): void
    {
        $as = $this->callers->signedIn($this->people->withSignIn())['headers'];
        $stranger = $this->people->person();

        $strangers = $this->callOperation('GET', '/api/v1/people/'.$stranger->public_id, headers: $as);
        $nobodys = $this->callOperation('GET', '/api/v1/people/'.$this->none(), headers: $as);

        $this->assertSame(['permissionMissing', 'members.person.view'], [$strangers->assertStatus(403)->json('error.code'), $strangers->json('error.permission')]);
        $this->assertSame("You can't do that, or it doesn't exist.", $strangers->json('error.message'));
        $this->assertSame($strangers->getContent(), $nobodys->getContent());
    }

    public function test_a_holder_who_does_not_see_the_persons_name_is_refused_a_stranger_and_nobody_alike_naming_the_view_of_people(): void
    {
        $made = $this->callOperation('POST', '/api/v1/integrationKeys', ['name' => 'Key '.$this->none(), 'permissions' => ['members.membership.view', 'members.freeMonthGrant.view'], 'expiresAt' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z')], $this->admin([...self::everyPermissionOf([Area::System, Area::Members]), Permission::ReportsReportRunExportPersonalData])['headers']);
        $this->assertSame(201, $made->getStatusCode(), (string) $made->getContent());
        $key = ['key' => (string) $made->json('key')];
        $holder = $this->people->person();
        $this->app->make(MembershipFixture::class)->inGoodStanding(null, $holder);

        $hidden = $this->callOperation('GET', '/api/v1/people/'.$holder->public_id.'/memberships?limit=1', headers: $this->withKey($key['key']));
        $nobody = $this->callOperation('GET', '/api/v1/people/'.$this->none().'/memberships?limit=1', headers: $this->withKey($key['key']));

        $this->assertSame(['permissionMissing', 'members.person.view'], [$hidden->assertStatus(403)->json('error.code'), $hidden->json('error.permission')]);
        $this->assertSame($hidden->getContent(), $nobody->getContent());
    }

    public function test_an_operation_built_in_alone_names_its_mine_key_for_a_stranger_and_for_nobody(): void
    {
        $as = $this->callers->signedIn($this->people->withSignIn())['headers'];

        $strangers = $this->callOperation('GET', '/api/v1/people/'.$this->people->person()->public_id.'/websiteDirectoryListing', headers: $as);
        $nobodys = $this->callOperation('GET', '/api/v1/people/'.$this->none().'/websiteDirectoryListing', headers: $as);

        $this->assertSame('permissionMissing', $strangers->assertStatus(403)->json('error.code'));
        $this->assertTrue(Permission::from((string) $strangers->json('error.permission'))->isMine(), 'The mine key is named.');
        $this->assertSame($strangers->getContent(), $nobodys->getContent());
    }

    public function test_a_holder_whose_powers_are_not_live_is_asked_the_second_factor_for_a_stranger_and_for_nobody(): void
    {
        $as = $this->person([Permission::MembersPersonView], false);

        $strangers = $this->callOperation('GET', '/api/v1/people/'.$this->people->person()->public_id, headers: $as);
        $nobodys = $this->callOperation('GET', '/api/v1/people/'.$this->none(), headers: $as);

        $this->assertSame('secondFactorNeeded', $strangers->assertStatus(403)->json('error.code'));
        $this->assertSame($strangers->getContent(), $nobodys->getContent());
    }

    public function test_an_id_of_none_stamps_no_holding_as_used(): void
    {
        $person = $this->people->withSignIn();
        $grant = $this->grantPermissions($person, [Permission::MembersPersonView]);
        $records = $this->app->make(RecordPermissions::class);
        $declared = $this->declared('GET', '/api/v1/people/'.$person->public_id);

        $answer = $records->missing($declared, $this->callers->caller($person), 'personId', []);

        $this->assertSame('notFound', $answer->code->value);
        $this->assertSame(0, DB::table('role_grant_uses')->where('role_grant_id', $grant->id)->count(), 'Asking what an id of none is answered is no use of a role.');
    }

    public function test_a_payer_is_refused_a_stranger_and_nobody_on_their_membership_and_a_holder_is_told_nobody_is_not_found(): void
    {
        $payer = $this->people->withSignIn();
        $membership = $this->app->make(MembershipFixture::class)->inGoodStanding(null, $payer);
        $asPayer = $this->callers->signedIn($payer)['headers'];
        $asHolder = $this->person([Permission::MembersMembershipPersonDelete, Permission::MembersPersonView, Permission::MembersMembershipView]);
        $path = '/api/v1/memberships/'.$membership->public_id.'/people/';

        $stranger = $this->callOperation('DELETE', $path.$this->people->person()->public_id, headers: $asPayer);
        $nobody = $this->callOperation('DELETE', $path.$this->none(), headers: $asPayer);
        $toHolder = $this->callOperation('DELETE', $path.$this->none(), headers: $asHolder);

        $this->assertSame(['permissionMissing', 'members.membershipPerson.delete'], [$stranger->assertStatus(403)->json('error.code'), $stranger->json('error.permission')]);
        $this->assertSame($stranger->getContent(), $nobody->getContent());
        $this->assertSame('notFound', $toHolder->assertStatus(404)->json('error.code'));
    }

    public function test_a_record_outside_a_limit_and_no_record_are_refused_alike_and_one_inside_is_answered(): void
    {
        $areas = $this->app->make(AreaFixture::class);
        $inside = $areas->area('Inside area');
        $outside = $areas->area('Outside area');
        $person = $this->people->withSignIn();
        $this->grantPermissions($person, [Permission::AccessAreaView], new HoldingLimit(HoldingLimitType::Area, $inside->id));
        $as = $this->callers->signedIn($person)['headers'];

        $this->callOperation('GET', '/api/v1/areas/'.$inside->id, headers: $as)->assertStatus(200);
        $outsideAnswer = $this->callOperation('GET', '/api/v1/areas/'.$outside->id, headers: $as);
        $nobodys = $this->callOperation('GET', '/api/v1/areas/'.$this->none(), headers: $as);

        $this->assertSame(['permissionMissing', 'access.area.view'], [$outsideAnswer->assertStatus(403)->json('error.code'), $outsideAnswer->json('error.permission')]);
        $this->assertSame($outsideAnswer->getContent(), $nobodys->getContent());
    }

    public function test_a_caller_who_stands_in_a_relationship_the_operation_is_not_open_to_is_refused_at_the_operations_step(): void
    {
        $person = $this->people->withSignIn();
        $grant = $this->grantPermissions($person, [Permission::MembersPersonView]);
        $as = $this->callers->signedIn($person)['headers'];
        $roleId = (string) DB::table('roles')->where('id', $grant->role_id)->value('public_id');

        $own = $this->callOperation('GET', '/api/v1/roles/'.$roleId, headers: $as);

        $this->assertSame(['permissionMissing', 'system.role.view'], [$own->assertStatus(403)->json('error.code'), $own->json('error.permission')]);
        $this->assertSame('You do not have permission to do that.', $own->json('error.message'), 'Refused at the step for the operation, in its words.');
    }

    public function test_the_refusal_at_the_records_never_names_a_key_the_caller_holds(): void
    {
        $person = $this->people->withSignIn();
        $this->grantPermissions($person, [Permission::MembersMembershipPersonDelete]);
        $as = $this->callers->signedIn($person)['headers'];
        $membership = $this->app->make(MembershipFixture::class)->inGoodStanding();
        $held = ['members.membershipPerson.delete'];

        $answers = [
            $this->callOperation('DELETE', '/api/v1/memberships/'.$membership->public_id.'/people/'.$this->people->person()->public_id, headers: $as),
            $this->callOperation('DELETE', '/api/v1/memberships/'.$membership->public_id.'/people/'.$this->none(), headers: $as),
            $this->callOperation('GET', '/api/v1/people/'.$this->none().'/memberships?limit=1', headers: $as),
        ];

        foreach ($answers as $answer) {
            $this->assertSame([403, 'permissionMissing'], [$answer->getStatusCode(), $answer->json('error.code')], (string) $answer->getContent());
            $this->assertNotContains($answer->json('error.permission'), $held, (string) $answer->getContent());
        }
    }

    public function test_an_answer_the_writer_withholds_is_refused_at_the_records_and_counted(): void
    {
        $caller = $this->people->withSignIn();
        // Every permission of money but the one that shows a payer's money, which the invoice is.
        $this->grantPermissions($caller, array_values(array_filter(self::everyPermissionOf([Area::Money]), static fn (Permission $permission): bool => $permission !== Permission::MoneyAccountView)));
        $as = $this->callers->signedIn($caller)['headers'];
        $invoice = $this->app->make(LedgerFixture::class)->invoice($this->people->person(), [700]);
        $before = $this->refusals('person:'.$caller->public_id);

        $withheld = $this->callOperation('GET', '/api/v1/invoices/'.$invoice->public_id, headers: $as);

        $this->assertSame(['permissionMissing', 'money.account.view'], [$withheld->assertStatus(403)->json('error.code'), $withheld->json('error.permission')]);
        $this->assertSame($before + 1, $this->refusals('person:'.$caller->public_id), 'Counted once the transaction has ended.');
        $this->assertSame($withheld->getContent(), $this->callOperation('GET', '/api/v1/invoices/'.$this->none(), headers: $as)->getContent());
    }

    public function test_an_invoice_raised_for_a_payer_the_caller_does_not_reach_is_refused_as_for_nobody_and_raises_nothing(): void
    {
        $caller = $this->people->withSignIn();
        $this->grantPermissions($caller, self::everyPermissionOf([Area::Money]));
        $as = $this->callers->signedIn($caller)['headers'];
        $stranger = $this->people->person();
        $currency = $this->app->make(LedgerReader::class)->currency();
        $raise = fn (string $personId): array => (array) $this->callOperation('POST', '/api/v1/invoices', ['personId' => $personId, 'lines' => [['type' => 'fee', 'words' => 'A fee', 'amount' => ['amount' => 900, 'currency' => $currency]]], 'reason' => 'A fee.'], [...$as, 'Idempotency-Key' => 'raise-'.$this->none()])->assertStatus(422)->json('error');

        $this->assertSame($raise($this->none()), $raise($stranger->public_id), 'A payer the caller reaches by no permission or relationship is answered as an id of none, whatever name every person signed in is given.');
        $this->assertSame(0, DB::table('invoices')->where('payer_person_id', $stranger->id)->count());
    }

    public function test_an_answer_the_writer_withholds_whole_is_refused_naming_the_class_it_could_not_leave_out_and_writes_nothing(): void
    {
        $caller = $this->people->withSignIn();
        $this->grantPermissions($caller, [Permission::MembersPersonCreate]);
        $as = $this->callers->signedIn($caller)['headers'];
        $name = 'Withheld '.$this->none();
        $before = $this->refusals('person:'.$caller->public_id);

        $withheld = $this->callOperation('POST', '/api/v1/people', ['legalName' => $name], $as);

        $this->assertSame(['permissionMissing', 'members.person.view'], [$withheld->assertStatus(403)->json('error.code'), $withheld->json('error.permission')], 'Never the key to create people, which the caller holds.');
        $this->assertSame($withheld->getContent(), $this->callOperation('GET', '/api/v1/people/'.$this->none(), headers: $as)->getContent(), 'The one refusal at the records, as an id of none is answered.');
        $this->assertSame($before + 2, $this->refusals('person:'.$caller->public_id), 'Each counted once.');
        $this->assertSame(0, DB::table('people')->where('legal_name', $name)->count(), 'What the operation wrote is rolled back.');
    }

    public function test_a_badly_shaped_id_is_answered_as_an_id_of_none_to_a_holder_and_to_a_caller_without_the_key(): void
    {
        $holder = $this->person([Permission::MembersPersonView]);
        $member = $this->callers->signedIn($this->people->withSignIn())['headers'];

        foreach ([$holder, $member] as $as) {
            $this->assertSame(
                $this->callOperation('GET', '/api/v1/people/'.$this->none(), headers: $as)->getContent(),
                $this->callOperation('GET', '/api/v1/people/not-an-id', headers: $as)->getContent(),
            );
        }
    }

    public function test_a_record_not_reached_and_an_id_of_none_each_count_one_refusal(): void
    {
        $member = $this->people->withSignIn();
        $as = $this->callers->signedIn($member)['headers'];
        $subject = 'person:'.$member->public_id;

        $before = $this->refusals($subject);
        $this->callOperation('GET', '/api/v1/people/'.$this->people->person()->public_id, headers: $as)->assertStatus(403);
        $afterStranger = $this->refusals($subject);
        $this->callOperation('GET', '/api/v1/people/'.$this->none(), headers: $as)->assertStatus(403);

        $this->assertSame([$before + 1, $before + 2], [$afterStranger, $this->refusals($subject)]);
    }

    public function test_an_id_of_the_body_that_names_nobody_and_a_person_not_reached_are_answered_alike_as_unknown_and_each_counted(): void
    {
        $caller = $this->people->withSignIn();
        $this->grantPermissions($caller, [Permission::EventsCourseInstructorCreate]);
        $as = $this->callers->signedIn($caller)['headers'];
        $path = '/api/v1/courses/'.$this->app->make(CourseFixture::class)->forMembers()->public_id.'/instructors';
        $before = $this->refusals('person:'.$caller->public_id);

        $stranger = $this->callOperation('POST', $path, ['personId' => $this->people->person()->public_id], $as);
        $nobody = $this->callOperation('POST', $path, ['personId' => $this->none()], $as);

        $this->assertSame(['unknownReference', ['personId']], [$stranger->assertStatus(422)->json('error.code'), array_keys((array) $stranger->json('error.fields'))]);
        $this->assertSame($stranger->getContent(), $nobody->getContent());
        $this->assertSame($before + 2, $this->refusals('person:'.$caller->public_id), 'Each counted, the stranger and nobody alike.');
    }

    public function test_an_operation_that_asks_each_record_itself_names_its_key_for_an_id_of_none_that_is_no_person(): void
    {
        $caller = $this->callers->caller($this->people->withSignIn());
        // No route asks each record and names a record but a person today, so the declaration of a read of an area is marked here.
        $declared = new OperationDeclaration(...[...get_object_vars($this->declared('GET', '/api/v1/areas/'.$this->none())), 'asksEachRecord' => true]);

        $answer = $this->app->make(RecordPermissions::class)->missing($declared, $caller, 'areaId', []);

        $this->assertSame(['permissionMissing', 'access.area.view'], [$answer->code->value, $this->keyOf($answer)]);
    }

    public function test_a_sites_refusal_names_the_key_or_the_class_it_asked_and_is_counted_after_the_transaction(): void
    {
        $byKey = Request::create('/');
        $byClass = Request::create('/');

        $keyed = RecordPermissions::notPermitted($byKey, Permission::AccessAreaView);
        $classed = RecordPermissions::notPermitted($byClass, Permission::MembersPersonView);

        $this->assertSame(['permissionMissing', 'access.area.view'], [$keyed->code->value, $this->keyOf($keyed)]);
        $this->assertSame(['permissionMissing', 'members.person.view'], [$classed->code->value, $this->keyOf($classed)]);
        $this->assertTrue(AnswerWithheld::of($byKey) && AnswerWithheld::of($byClass), 'Marked for the transaction step to count.');
    }

    public function test_a_sites_refusal_of_a_person_it_reached_is_what_an_id_of_none_is_answered_and_names_the_key_asked_to_a_holder(): void
    {
        $member = $this->people->withSignIn();
        $holder = $this->people->withSignIn();
        $this->grantPermissions($holder, [Permission::MembersPersonView, Permission::MembersPersonListView]);
        $records = $this->app->make(RecordPermissions::class);
        $path = '/api/v1/people/'.$this->none().'/requirements';

        $toMember = $records->notPermittedAt($this->requestOf($member, 'GET', $path), 'personId', Permission::CertificationsCertificationHoldingCreate);
        $none = $records->asMissing($this->requestOf($member, 'GET', $path), 'personId');
        $toHolder = $records->notPermittedAt($this->requestOf($holder, 'GET', $path), 'personId', Permission::CertificationsCertificationHoldingCreate);

        $this->assertEquals($none, $toMember, 'The same refusal as for nobody, naming the same key.');
        $this->assertSame(['permissionMissing', 'members.personList.view'], [$toMember->code->value, $this->keyOf($toMember)]);
        $this->assertSame(['permissionMissing', 'certifications.certificationHolding.create'], [$toHolder->code->value, $this->keyOf($toHolder)]);
    }

    public function test_an_id_of_none_answered_as_the_callers_own_record_is_what_the_path_answers(): void
    {
        $member = $this->people->withSignIn();
        $request = $this->requestOf($member, 'GET', '/api/v1/people/'.$this->none());

        $answer = $this->app->make(RecordPermissions::class)->asMissing($request, 'personId');

        $this->assertSame(['permissionMissing', 'members.person.view'], [$answer->code->value, $this->keyOf($answer)]);
        $this->assertTrue(AnswerWithheld::of($request));
    }

    /**
     * A request by a person, for the operation at a method and path, past the step that resolved its path.
     *
     * @param  Person  $person  The caller.
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, with ids.
     */
    private function requestOf(Person $person, string $method = 'GET', string $path = '/api/v1/areas'): Request
    {
        $request = Request::create($path, $method);
        $route = $this->app->make(Router::class)->getRoutes()->match($request);
        $request->setRouteResolver(static fn (): Route => $route);
        $this->callers->caller($person)->keepOn($request);
        (new ResolvedPath([], []))->keepOn($request);

        return $request;
    }

    /**
     * The key a refusal names, as its answer writes it.
     *
     * @param  Refusal  $refusal  The refusal.
     */
    private function keyOf(Refusal $refusal): ?string
    {
        return $refusal->permission instanceof Permission ? $refusal->permission->value : $refusal->permission;
    }

    /**
     * A well-formed id that names no record.
     */
    private function none(): string
    {
        return $this->ids->next()->value;
    }

    /**
     * How many refusals of a permission are counted against a caller.
     *
     * @param  string  $subject  The caller as the log names it.
     */
    private function refusals(string $subject): int
    {
        return (int) DB::table('security_events')->where('type', 'permissionRefused')->where('subject', $subject)->sum('count');
    }

    /**
     * What the operation at a method and path declares.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, with ids.
     */
    private function declared(string $method, string $path): OperationDeclaration
    {
        $route = $this->app->make(Router::class)->getRoutes()->match(Request::create($path, $method));

        return $this->app->make(OperationDeclarations::class)->read($route);
    }

    /**
     * A person signed in, holding a role of exactly these permissions.
     *
     * @param  list<Permission>  $permissions  The role's permissions.
     * @param  bool  $live  Whether the role's powers are live in the session.
     * @return array<string, string> The headers that carry their token.
     */
    private function person(array $permissions, bool $live = true): array
    {
        $person = $this->people->withSignIn();
        $this->grantPermissions($person, $permissions);

        return $this->callers->signedIn($person, null, $live)['headers'];
    }
}
