<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\KeyPermissions;
use App\Contracts\Permissions\RolePowers;
use App\Contracts\Permissions\ScopeSubjects;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialKind;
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
use Tests\Support\Permissions\FixedKeyPermissions;
use Tests\Support\Permissions\FixedScopeSubjects;
use Tests\Support\Permissions\ForAudience;
use Tests\Support\Permissions\SwitchedRolePowers;
use Tests\Support\Permissions\UnderSubject;

/**
 * What the permission function answers through standing, a set of people and a scoped token's subject
 * (docs/design.md DIR-2, CNT-1, CNT-2, PRM-11, API-24, SEC-32, SEC-33): a permission held in good standing
 * is held by a person in good standing or grace and by nobody else, a record for a set of people is
 * reached by the people in it and refused to others with the set named, and a link's token reaches the
 * record it was issued for and what is under it, and nothing else.
 */
final class StandingAudienceAndSubjectsTest extends PermissionsTestCase
{
    private MembershipFixture $memberships;

    private FixedScopeSubjects $subjects;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->memberships = $this->app->make(MembershipFixture::class);
        $this->subjects = new FixedScopeSubjects;
        $this->app->instance(ScopeSubjects::class, $this->subjects);
        $this->app->instance(RecordsUnderSubjects::class, new RecordsUnderSubjects);
    }

    public function test_a_person_in_good_standing_or_grace_holds_the_directory_and_a_lapsed_one_does_not(): void
    {
        $answers = $this->answers();
        $good = $this->holder($this->asSomeone(fn (): Membership => $this->memberships->inGoodStanding()));
        $grace = $this->holder($this->asSomeone(fn (): Membership => $this->memberships->inGrace()));
        $lapsed = $this->holder($this->asSomeone(fn (): Membership => $this->memberships->lapsed()));

        foreach (['good' => $good, 'grace' => $grace] as $name => $person) {
            $this->assertTrue($answers->forOperation($this->callerOf($person), Permission::MembersDirectorySearch), $name);
            $this->assertTrue($answers->holdsForEveryRecord($this->callerOf($person), Permission::MembersDirectorySearch), $name);
        }
        $this->assertRefused('permissionMissing', $answers->forOperation($this->callerOf($lapsed), Permission::MembersDirectorySearch));
        $this->assertRefused('permissionMissing', $answers->forOperation($this->callerOf($this->person()), Permission::MembersDirectorySearch), 'A person with no membership does not hold it.');
        $this->assertRefused('permissionMissing', $answers->forOperation($this->callerOf($good), Permission::MembersPersonList), 'Standing gives only what is marked as held in good standing.');
    }

    public function test_a_permission_held_in_good_standing_needs_no_role_and_no_second_factor_and_no_narrower_credential_holds_it(): void
    {
        $powers = new SwitchedRolePowers;
        $powers->live = false;
        $this->app->instance(RolePowers::class, $powers);
        $keyId = $this->ids->next();
        $this->app->instance(KeyPermissions::class, new FixedKeyPermissions([$keyId->value => [Permission::MembersDirectorySearch]]));
        $answers = $this->answers();
        $good = $this->holder($this->asSomeone(fn (): Membership => $this->memberships->inGoodStanding()));

        $this->assertTrue($answers->forOperation($this->callerOf($good), Permission::MembersDirectorySearch));
        $this->assertRefused('permissionMissing', $answers->forOperation($this->callerOf($good, TokenScope::PersonalToken), Permission::MembersDirectorySearch), 'A personal token cannot be used to harvest the directory.');
        $this->assertRefused('permissionMissing', $answers->forOperation($this->callerOf($good, TokenScope::PayLink), Permission::MembersDirectorySearch));
        $this->assertRefused('permissionMissing', $answers->forOperation(new Caller(CredentialKind::IntegrationKey, integrationKeyId: $keyId), Permission::MembersDirectorySearch), 'Nor can a key, even one given it.');
    }

    public function test_a_record_for_a_set_of_people_is_reached_by_the_people_in_it_and_refused_to_others_with_the_set_named(): void
    {
        $answers = $this->answers();
        $good = $this->holder($this->asSomeone(fn (): Membership => $this->memberships->inGoodStanding()));
        $lapsed = $this->holder($this->asSomeone(fn (): Membership => $this->memberships->lapsed()));
        $forMembers = new ForAudience(new PeopleSetChoice(PeopleSetKey::GoodStanding));
        $role = $this->role();
        $holder = $this->person();
        $this->give($holder, $role);
        $forRole = new ForAudience(new PeopleSetChoice(PeopleSetKey::RoleHolders, $role->public_id));

        $this->assertTrue($answers->forOperation($this->callerOf($lapsed), Permission::MessagesPageRead), 'Each page decides.');
        $this->assertTrue($answers->forRecord($this->callerOf($good), Permission::MessagesPageRead, $forMembers));
        $refused = $answers->forRecord($this->callerOf($lapsed), Permission::MessagesPageRead, $forMembers);
        $this->assertRefused('audienceExcludes', $refused);
        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertStringContainsString('members in good standing', $refused->message);
        $this->assertTrue($answers->forRecord($this->callerOf($holder), Permission::MessagesPageRead, $forRole));
        $this->assertRefused('audienceExcludes', $answers->forRecord($this->callerOf($good), Permission::MessagesPageRead, $forRole));
        $this->assertRefused('notFound', $answers->forRecord($this->callerOf($good), Permission::MessagesPageRead, new \stdClass), 'A record for no set is reached by nobody.');
    }

    public function test_a_scoped_caller_with_no_subject_reaches_nothing(): void
    {
        $answers = $this->answers();
        $membership = $this->asSomeone(fn (): Membership => $this->memberships->inGoodStanding());
        $person = $this->holder($membership);
        $scoped = $this->callerOf($person, TokenScope::PayLink);

        $this->assertRefused('notFound', $answers->forRecord($scoped, Permission::MoneyInvoiceView, $membership));
        $this->assertRefused('notFound', $answers->forRecord($scoped, Permission::MoneyInvoiceView, $person), 'Not even the person\'s own record.');
        $this->assertRefused('notFound', $answers->forRecord($scoped, Permission::MoneyInvoiceView, new UnderSubject($membership)));
        $this->assertSame([], $answers->visibleClasses($scoped, $person->publicId()));
    }

    public function test_a_scoped_caller_reaches_its_subject_and_a_record_under_it_and_no_other(): void
    {
        $answers = $this->answers();
        $membership = $this->asSomeone(fn (): Membership => $this->memberships->inGoodStanding());
        $other = $this->asSomeone(fn (): Membership => $this->memberships->inGoodStanding());
        $person = $this->holder($membership);
        $scoped = $this->callerOf($person, TokenScope::PayLink);
        $this->subjects->issue($scoped, $membership);
        $this->app->make(RecordsUnderSubjects::class)->add(Membership::class, static fn (object $record, Model $subject): bool => $subject instanceof Membership && $record instanceof Plan && $record->id === $subject->plan_id);
        $plan = $this->stored(Plan::class)->findOrFail($membership->plan_id);
        $otherPlan = $this->stored(Plan::class)->findOrFail($other->plan_id);

        $this->assertTrue($answers->forRecord($scoped, Permission::MoneyInvoiceView, $membership), 'The record the token was issued for.');
        $this->assertTrue($answers->forRecord($scoped, Permission::MoneyInvoiceView, new UnderSubject($membership)), 'A record that says it is under it.');
        $this->assertTrue($answers->forRecord($scoped, Permission::MoneyInvoiceView, $plan), 'A record the subject\'s own part says is under it.');
        $this->assertRefused('notFound', $answers->forRecord($scoped, Permission::MoneyInvoiceView, $other));
        $this->assertRefused('notFound', $answers->forRecord($scoped, Permission::MoneyInvoiceView, new UnderSubject($other)));
        $this->assertRefused('notFound', $answers->forRecord($scoped, Permission::MoneyInvoiceView, $otherPlan));
        $this->assertRefused('notFound', $answers->forRecord($scoped, Permission::MoneyInvoiceView, $person), 'Its person\'s own records are not under it.');
        $this->assertRefused('notFound', $answers->forRecord($scoped, Permission::MembersPersonView, $membership), 'Only a permission given through scopeSubject reaches it.');

        $full = $this->callerOf($person);
        $this->subjects->issue($full, $membership);
        $this->assertRefused('notFound', $answers->forRecord($full, Permission::MoneyInvoiceView, new UnderSubject($membership)), 'A token issued for no record never reaches through a subject.');
    }

    /**
     * Assert an answer is a refusal with a code.
     *
     * @param  string  $code  The code expected.
     * @param  true|Refusal  $answer  The answer.
     * @param  string  $message  What the assertion is about.
     */
    private function assertRefused(string $code, true|Refusal $answer, string $message = ''): void
    {
        $this->assertInstanceOf(Refusal::class, $answer, $message);
        $this->assertSame($code, $answer->code->value, $message);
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
     * The permission function made again, so it takes the seams the test bound.
     */
    private function answers(): PermissionAnswer
    {
        $this->app->forgetInstance(PermissionAnswer::class);
        $this->app->forgetInstance(PermissionFunction::class);

        return $this->app->make(PermissionAnswer::class);
    }
}
