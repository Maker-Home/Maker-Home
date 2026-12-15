<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\Authorizer;
use App\Contracts\Permissions\BatchVisibility;
use App\Contracts\Permissions\KeyPermissions;
use App\Contracts\Permissions\RecordAuthorization;
use App\Contracts\Permissions\RolePowers;
use App\Contracts\Permissions\ScopeSubjectResolver;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\CredentialType;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Services\Permissions\PermissionFunction;
use App\Support\Api\Caller;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Permissions\RecordsUnderSubjects;
use App\Support\Refusal;
use Database\Fixtures\MembershipFixture;
use Illuminate\Database\Eloquent\Model;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\ApiTestCase;
use Tests\Support\Permissions\FixedKeyPermissions;
use Tests\Support\Permissions\FixedScopeSubjectResolver;
use Tests\Support\Permissions\ForAudience;
use Tests\Support\Permissions\SwitchedRolePowers;
use Tests\Support\Permissions\UnderSubject;
use Tests\Unit\Api\Catalogue\Scopes;

/**
 * What the permission function answers through standing, a set of people and a scoped token's subject
 * (docs/design.md DIR-2, CNT-1, CNT-2, PRM-11, API-24, SEC-32, SEC-33): a permission held in good standing
 * is held by a person in good standing or grace and by nobody else, a record for a set of people is
 * reached by the people in it and refused to others with the set named, and a link's token reaches the
 * record it was issued for and what is under it, and nothing else.
 */
final class StandingAudienceAndSubjectsTest extends PermissionsTestCase
{
    /** The tests of the website directory's operations, skipped while it is switched off until its form is decided again (DIR-1 to DIR-5). */
    private const array SWITCHED_OFF = ['test_a_permission_held_in_good_standing_needs_no_role_and_no_second_factor_and_no_narrower_credential_holds_it'];

    private MembershipFixture $memberships;

    private FixedScopeSubjectResolver $subjects;

    #[\Override]
    protected function setUp(): void
    {
        if (in_array($this->name(), self::SWITCHED_OFF, true)) {
            $this->markTestSkipped('The website directory is switched off until its form is decided again (DIR-1 to DIR-5).');
        }
        parent::setUp();
        $this->memberships = $this->app->make(MembershipFixture::class);
        $this->subjects = new FixedScopeSubjectResolver;
        $this->swap(ScopeSubjectResolver::class, $this->subjects);
        $this->swap(RecordsUnderSubjects::class, new RecordsUnderSubjects);
    }

    public function test_a_person_in_good_standing_or_grace_holds_the_directory_and_a_lapsed_one_does_not(): void
    {
        $answers = $this->getAuthorizer();
        $good = $this->holder($this->asSomeone(fn (): Membership => $this->memberships->inGoodStanding()));
        $grace = $this->holder($this->asSomeone(fn (): Membership => $this->memberships->inGrace()));
        $lapsed = $this->holder($this->asSomeone(fn (): Membership => $this->memberships->lapsed()));

        foreach (['good' => $good, 'grace' => $grace] as $name => $person) {
            $this->assertTrue($answers->checkOperation($this->callerOf($person), Permission::AccessToolView), $name);
            $this->assertTrue($answers->checkAllRecords($this->callerOf($person), Permission::AccessToolView), $name);
        }
        $this->assertRefused('permissionMissing', $answers->checkOperation($this->callerOf($lapsed), Permission::AccessToolView));
        $this->assertRefused('permissionMissing', $answers->checkOperation($this->callerOf($this->person()), Permission::AccessToolView), 'A person with no membership does not hold it.');
        $this->assertRefused('permissionMissing', $answers->checkOperation($this->callerOf($good), Permission::MembersPersonListView), 'Standing gives only what is marked as held in good standing.');
    }

    public function test_a_permission_held_in_good_standing_needs_no_role_and_no_second_factor_and_no_narrower_credential_holds_it(): void
    {
        $powers = new SwitchedRolePowers;
        $powers->live = false;
        $this->swap(RolePowers::class, $powers);
        $keyId = $this->ids->next();
        $this->swap(KeyPermissions::class, new FixedKeyPermissions([$keyId->value => [Permission::from('members.websiteDirectory.view')]]));
        $answers = $this->getAuthorizer();
        $good = $this->holder($this->asSomeone(fn (): Membership => $this->memberships->inGoodStanding()));

        $this->assertTrue($answers->checkOperation($this->callerOf($good), Permission::from('members.websiteDirectory.view')));
        $this->assertTrue($answers->checkOperation($this->personalTokenCallerOf($good), Permission::from('members.websiteDirectory.view')), 'A personal token searches as its person does.');
        $this->assertRefused('permissionMissing', $answers->checkOperation($this->callerOf($good, TokenScope::PayLink), Permission::from('members.websiteDirectory.view')));
        $this->assertRefused('permissionMissing', $answers->checkOperation(new Caller(CredentialType::IntegrationKey, integrationKeyId: $keyId), Permission::from('members.websiteDirectory.view')), 'Nor can a key, even one given it.');
    }

    public function test_good_standing_gives_referrals_for_the_persons_own_record_alone_and_a_key_given_it_holds_it_for_everyone(): void
    {
        $keyId = $this->ids->next();
        $this->swap(KeyPermissions::class, new FixedKeyPermissions([$keyId->value => [Permission::MembersPersonReferralView, Permission::MembersReferralCodeEdit]]));
        $answers = $this->getAuthorizer();
        $good = $this->holder($this->asSomeone(fn (): Membership => $this->memberships->inGoodStanding()));
        $other = $this->holder($this->asSomeone(fn (): Membership => $this->memberships->inGoodStanding()));
        $lapsed = $this->holder($this->asSomeone(fn (): Membership => $this->memberships->lapsed()));
        $key = new Caller(CredentialType::IntegrationKey, integrationKeyId: $keyId);

        $this->assertTrue($answers->checkOperation($this->callerOf($good), Permission::MembersPersonReferralView, Permission::MembersPersonReferralMineView));
        $this->assertTrue($answers->checkRecord($this->callerOf($good), [Permission::MembersPersonReferralView, Permission::MembersPersonReferralMineView], $good));
        $this->assertTrue($answers->checkRecord($this->personalTokenCallerOf($good), [Permission::MembersPersonReferralView, Permission::MembersPersonReferralMineView], $good), 'A personal token reaches its person\'s own.');
        $this->assertRefused('permissionMissing', $answers->checkRecord($this->callerOf($good), [Permission::MembersPersonReferralView, Permission::MembersPersonReferralMineView], $other));
        $this->assertRefused('permissionMissing', $answers->checkAllRecords($this->callerOf($good), Permission::MembersPersonReferralView), 'Good standing gives it for no record but the person\'s own.');
        $this->assertRefused('permissionMissing', $answers->checkOperation($this->callerOf($lapsed), Permission::MembersPersonReferralView, Permission::MembersPersonReferralMineView));
        $this->assertRefused('permissionMissing', $answers->checkRecord($this->callerOf($lapsed), [Permission::MembersPersonReferralView, Permission::MembersPersonReferralMineView], $lapsed));
        $this->assertTrue($answers->checkRecord($key, [Permission::MembersPersonReferralView, Permission::MembersPersonReferralMineView], $other), 'A key given it holds it for every person.');
    }

    public function test_a_record_for_a_set_of_people_is_reached_by_the_people_in_it_and_refused_to_others_with_the_set_named(): void
    {
        $answers = $this->getAuthorizer();
        $good = $this->holder($this->asSomeone(fn (): Membership => $this->memberships->inGoodStanding()));
        $lapsed = $this->holder($this->asSomeone(fn (): Membership => $this->memberships->lapsed()));
        $forMembers = new ForAudience(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        $role = $this->role();
        $holder = $this->person();
        $this->grantRoleTo($holder, $role);
        $forRole = new ForAudience(new PeopleSetChoice(PeopleSetKey::RoleHolders, $role->public_id));

        $this->assertTrue($answers->checkOperation($this->callerOf($lapsed), Permission::MessagesDocumentMineView), 'Each page decides.');
        $this->assertTrue($answers->checkRecord($this->callerOf($good), Permission::MessagesDocumentMineView, $forMembers));
        $refused = $answers->checkRecord($this->callerOf($lapsed), Permission::MessagesDocumentMineView, $forMembers);
        $this->assertRefused('audienceExcludes', $refused);
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertStringContainsString('members in good standing', $refused->message);
        $this->assertEquals(new PeopleSetChoice(PeopleSetKey::GoodStanding), $refused->audience, 'The refusal names the set in a field of its own.');
        $toRole = $answers->checkRecord($this->callerOf($good), Permission::MessagesDocumentMineView, $forRole);
        $this->assertInstanceOf(Refusal::class, $toRole);
        $this->assertEquals(new PeopleSetChoice(PeopleSetKey::RoleHolders, $role->public_id), $toRole->audience, 'A set that names a role carries the role\'s id.');
        $this->assertStringContainsString($role->name, $toRole->message, 'The message names the role by its name.');
        $this->assertTrue($answers->checkRecord($this->callerOf($holder), Permission::MessagesDocumentMineView, $forRole));
        $this->assertRefused('audienceExcludes', $answers->checkRecord($this->callerOf($good), Permission::MessagesDocumentMineView, $forRole));
        $this->assertRefused('permissionMissing', $answers->checkRecord($this->callerOf($good), Permission::MessagesDocumentMineView, new \stdClass), 'A record for no set is reached by nobody.');
    }

    public function test_a_record_for_every_person_signed_in_is_reached_by_each_of_them_and_by_no_link_and_no_key(): void
    {
        $answers = $this->getAuthorizer();
        $forEveryone = new ForAudience(null);
        $lapsed = $this->holder($this->asSomeone(fn (): Membership => $this->memberships->lapsed()));
        $nobody = $this->person();
        $keyId = $this->ids->next();
        $this->swap(KeyPermissions::class, new FixedKeyPermissions([$keyId->value => []]));

        $this->assertTrue($answers->checkRecord($this->callerOf($lapsed), [Permission::EventsProgramView, Permission::EventsProgramMineView], $forEveryone));
        $this->assertTrue($answers->checkRecord($this->callerOf($nobody), [Permission::EventsProgramView, Permission::EventsProgramMineView], $forEveryone), 'A person with no membership is signed in all the same.');
        $this->assertTrue($answers->checkRecord($this->personalTokenCallerOf($nobody), [Permission::EventsProgramView, Permission::EventsProgramMineView], $forEveryone), 'A personal token reads it as the calendar answers such a token.');
        $this->assertNotTrue($answers->checkRecord($this->callerOf($nobody, TokenScope::PayLink), [Permission::EventsProgramView, Permission::EventsProgramMineView], $forEveryone), 'A link\'s token is for its one record.');
        $this->assertNotTrue($this->getAuthorizer()->checkRecord(new Caller(CredentialType::IntegrationKey, integrationKeyId: $keyId), [Permission::EventsProgramView, Permission::EventsProgramMineView], $forEveryone), 'A key has nobody to be.');
        $this->assertRefused('permissionMissing', $answers->checkOperation($this->callerOf($nobody), Permission::EventsProgramInstructorView), 'Who teaches a program is no relationship\'s.');
    }

    public function test_the_list_of_a_person_s_permissions_names_what_they_hold_by_standing(): void
    {
        $grace = $this->holder($this->asSomeone(fn (): Membership => $this->memberships->inGrace()));
        $lapsed = $this->holder($this->asSomeone(fn (): Membership => $this->memberships->lapsed()));

        $items = (array) $this->callOperation('GET', '/api/v1/people/'.$grace->public_id.'/permissions?limit=200', headers: $this->signedIn($grace))->assertStatus(200)->json('items');
        $this->assertSame([
            ['permission' => Permission::AccessToolView->value, 'roles' => [], 'certifications' => [], 'limitedTo' => [], 'grantedInGoodStanding' => true],
            ['permission' => Permission::EventsSessionAreaView->value, 'roles' => [], 'certifications' => [], 'limitedTo' => [], 'grantedInGoodStanding' => true],
            ['permission' => Permission::MembersPersonReferralMineView->value, 'roles' => [], 'certifications' => [], 'limitedTo' => [], 'grantedInGoodStanding' => true],
            ['permission' => Permission::MembersReferralCodeMineEdit->value, 'roles' => [], 'certifications' => [], 'limitedTo' => [], 'grantedInGoodStanding' => true],
        ], ApiTestCase::withoutTags($items), 'A member in grace may see the tools and the areas a class names, and refer new members, with no role.');
        $this->assertSame([], $this->callOperation('GET', '/api/v1/people/'.$lapsed->public_id.'/permissions?limit=200', headers: $this->signedIn($lapsed))->assertStatus(200)->json('items'), 'A lapsed member holds nothing by standing.');
    }

    /**
     * The scopes of a token issued for one record, from the catalogue's table written by hand.
     *
     * @return array<string, array{TokenScope}>
     */
    public static function scopesForOneRecord(): array
    {
        $scopes = [];
        foreach (Scopes::ROWS as $scope => $details) {
            if ($details['issuedForOneRecord']) {
                $scopes[$scope] = [TokenScope::from($scope)];
            }
        }

        return $scopes;
    }

    #[DataProvider('scopesForOneRecord')]
    public function test_a_scoped_caller_with_no_subject_reaches_nothing(TokenScope $scope): void
    {
        $answers = $this->getAuthorizer();
        $membership = $this->asSomeone(fn (): Membership => $this->memberships->inGoodStanding());
        $person = $this->holder($membership);
        $scoped = $this->callerOf($person, $scope);

        $this->assertRefused('permissionMissing', $answers->checkRecord($scoped, [Permission::MoneyInvoiceView, Permission::MoneyInvoiceMineView], $membership));
        $this->assertRefused('permissionMissing', $answers->checkRecord($scoped, [Permission::MoneyInvoiceView, Permission::MoneyInvoiceMineView], $person), 'Not even the person\'s own record.');
        $this->assertRefused('permissionMissing', $answers->checkRecord($scoped, [Permission::MoneyInvoiceView, Permission::MoneyInvoiceMineView], new UnderSubject($membership)));
        $this->assertSame([], $answers->visibleClasses($scoped, $person->publicId()));
    }

    #[DataProvider('scopesForOneRecord')]
    public function test_a_scoped_caller_reaches_its_subject_and_a_record_under_it_and_no_other(TokenScope $scope): void
    {
        $answers = $this->getAuthorizer();
        $membership = $this->asSomeone(fn (): Membership => $this->memberships->inGoodStanding());
        $other = $this->asSomeone(fn (): Membership => $this->memberships->inGoodStanding());
        $person = $this->holder($membership);
        $scoped = $this->callerOf($person, $scope);
        $this->subjects->issue($scoped, $membership);
        $this->app->make(RecordsUnderSubjects::class)->add(Membership::class, static fn (object $record, Model $subject): bool => $subject instanceof Membership && $record instanceof Plan && $record->id === $subject->plan_id);
        $plan = $this->stored(Plan::class)->findOrFail($membership->plan_id);
        $otherPlan = $this->stored(Plan::class)->findOrFail($other->plan_id);

        $this->assertTrue($answers->checkRecord($scoped, [Permission::MoneyInvoiceView, Permission::MoneyInvoiceMineView], $membership), 'The record the token was issued for.');
        $this->assertTrue($answers->checkRecord($scoped, [Permission::MoneyInvoiceView, Permission::MoneyInvoiceMineView], new UnderSubject($membership)), 'A record that says it is under it.');
        $this->assertTrue($answers->checkRecord($scoped, [Permission::MoneyInvoiceView, Permission::MoneyInvoiceMineView], $plan), 'A record the subject\'s own part says is under it.');
        $this->assertRefused('permissionMissing', $answers->checkRecord($scoped, [Permission::MoneyInvoiceView, Permission::MoneyInvoiceMineView], $other));
        $this->assertRefused('permissionMissing', $answers->checkRecord($scoped, [Permission::MoneyInvoiceView, Permission::MoneyInvoiceMineView], new UnderSubject($other)));
        $this->assertRefused('permissionMissing', $answers->checkRecord($scoped, [Permission::MoneyInvoiceView, Permission::MoneyInvoiceMineView], $otherPlan));
        $this->assertRefused('permissionMissing', $answers->checkRecord($scoped, [Permission::MoneyInvoiceView, Permission::MoneyInvoiceMineView], $person), 'Its person\'s own records are not under it.');
        $this->assertRefused('permissionMissing', $answers->checkRecord($scoped, Permission::MembersPersonView, $membership), 'Only a permission given through scopeSubject reaches it.');

        $full = $this->callerOf($person);
        $this->subjects->issue($full, $membership);
        $this->assertRefused('permissionMissing', $answers->checkRecord($full, [Permission::MoneyInvoiceView, Permission::MoneyInvoiceMineView], new UnderSubject($membership)), 'A token issued for no record never reaches through a subject.');

        $own = [VisibilityClass::Profile, VisibilityClass::Account, VisibilityClass::Private, VisibilityClass::Roles, VisibilityClass::Messages, VisibilityClass::Money];
        $otherPerson = $this->holder($other);
        $this->assertSame($own, $answers->visibleClasses($scoped, $person->publicId()), 'Of the subject\'s own person it sees what that person sees of their own record.');
        $this->assertSame([], $answers->visibleClasses($scoped, $otherPerson->publicId()), 'Of any other person it sees nothing.');
        $many = $this->app->make(BatchVisibility::class)->listVisibleClasses($scoped, [$person, $otherPerson]);
        $this->assertSame([$person->public_id => $own, $otherPerson->public_id => []], $many, 'Many people at once are answered alike.');
    }

    public function test_a_hand_over_s_token_sees_its_person_s_own_classes_and_nobody_else_s(): void
    {
        $answers = $this->getAuthorizer();
        $person = $this->person();
        $guardian = $this->person();
        $handOver = $this->callerOf($person, TokenScope::HandOver);
        $this->subjects->issue($handOver, $person);

        $this->assertTrue($answers->checkRecord($handOver, Permission::MembersAgreementSignatureMineCreate, $person));
        $this->assertContains(VisibilityClass::Private, $answers->visibleClasses($handOver, $person->publicId()));
        $this->assertNotContains(VisibilityClass::Admin, $answers->visibleClasses($handOver, $person->publicId()), 'Only what own shows.');
        $this->assertSame([], $answers->visibleClasses($handOver, $guardian->publicId()));
        $this->assertSame([Relationship::ScopeSubject], $this->app->make(RecordAuthorization::class)->listGrantingRelationships($handOver, Permission::MembersAgreementSignatureMineCreate, $person), 'It reached the person through its subject alone.');
        $this->assertSame([Relationship::Own], $this->app->make(RecordAuthorization::class)->listGrantingRelationships($this->callerOf($person), Permission::MembersAgreementSignatureMineCreate, $person));
    }

    /**
     * Assert an answer is a refusal with a code.
     *
     * @param  string  $code  The code expected.
     * @param  true|Refusal  $result  The answer.
     * @param  string  $message  What the assertion is about.
     */
    private function assertRefused(string $code, true|Refusal $result, string $message = ''): void
    {
        $this->assertInstanceOf(Refusal::class, $result, $message);
        $this->assertSame($code, $result->code->value, $message);
    }

    /**
     * Who holds a membership.
     *
     * @param  Membership  $membership  The membership.
     */
    private function holder(Membership $membership): Person
    {
        return $this->stored(Person::class)->findOrFail($membership->person_id);
    }

    /**
     * The permission function made again, so it takes the contracts the test bound.
     */
    private function getAuthorizer(): Authorizer
    {
        $this->app->forgetInstance(Authorizer::class);
        $this->app->forgetInstance(PermissionFunction::class);

        return $this->app->make(Authorizer::class);
    }
}
