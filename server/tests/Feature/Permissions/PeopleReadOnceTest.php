<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use App\Contracts\Authorizer;
use App\Contracts\Memberships\MembershipRepository;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Models\Memberships\Membership;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\People\HouseholdService;
use App\Services\People\PersonMergeService;
use App\Services\People\PersonRecordService;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\Api\OperationDeclarations;
use App\Support\Refusal;
use Database\Fixtures\MembershipFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Psr\Log\LoggerInterface;
use Tests\Support\MemoryLogger;
use Tests\Support\Permissions\PeopleMemoTry;
use Tests\Support\Permissions\SharedOwnRecord;

/**
 * The permission function reads the caller's person once for the caller's life, and each person a record is
 * about once for each person (docs/design.md SEC-48, PRM-11, PRM-15): asking of many records of one person
 * costs what asking of one does. What it keeps are records, kept by the caller, so a new caller, as a try
 * run again is given, reads them afresh, and a write that changes a person, a household, a membership or a
 * role in the caller's life is answered as it now stands.
 */
final class PeopleReadOnceTest extends PermissionsTestCase
{
    public function test_many_records_of_one_person_cost_the_people_reads_of_one_and_each_other_person_one_more(): void
    {
        $person = $this->person();
        [$other, $third] = [$this->person(), $this->person()];

        $one = $this->peopleReadsOf($this->callerOf($person), [$person]);
        $many = $this->peopleReadsOf($this->callerOf($person), [$person, $person, $person, $person]);
        $withOther = $this->peopleReadsOf($this->callerOf($person), [$person, $other]);
        $otherOften = $this->peopleReadsOf($this->callerOf($person), [$person, $other, $other, $other]);
        $withThird = $this->peopleReadsOf($this->callerOf($person), [$person, $other, $third]);

        $this->assertGreaterThan(0, $one, 'The first question reads the people it needs.');
        $this->assertSame($one, $many, 'Four records of the caller\'s own cost the reads of one.');
        $this->assertSame($withOther, $otherOften, 'Three records of another person cost the reads of one.');
        $this->assertSame($withOther + 1, $withThird, 'Each other person a record is about is read once.');
    }

    public function test_a_new_caller_reads_the_people_again_and_the_same_caller_does_not(): void
    {
        $person = $this->person();
        $caller = $this->callerOf($person);

        $first = $this->peopleReadsOf($caller, [$person]);
        $again = $this->peopleReadsOf($caller, [$person]);
        $copy = $this->peopleReadsOf(clone $caller, [$person]);

        $this->assertGreaterThan(0, $first);
        $this->assertSame(0, $again, 'The same caller reads nobody again.');
        $this->assertSame($first, $copy, 'A new caller with the same credential reads them again.');
    }

    public function test_a_try_run_again_finds_the_callers_person_afresh(): void
    {
        $this->swap(LoggerInterface::class, new MemoryLogger);
        $operation = new PeopleMemoTry;
        $operation->people = [$this->person(), $this->person()];
        $this->swap(PeopleMemoTry::class, $operation);
        Route::prefix('api/v1')->middleware(OperationDeclarations::GROUP)->group(static function (): void {
            Route::post('/peopleMemoTries', PeopleMemoTry::class)->middleware([
                CheckPermission::allPermissions(),
                RateLimit::using(RateLimitClass::Admin),
                CheckReauthentication::using(Reauthentication::None),
                CheckScope::using(TokenScope::Everything),
                KeepIdempotency::class,
                DeclareRefusals::using(RefusalCode::InChargeElsewhere),
            ]);
        });

        $admin = $this->admin();
        $this->callOperation('POST', '/api/v1/peopleMemoTries', ['name' => 'tried'], [...$this->signedIn($admin), 'Idempotency-Key' => 'people-memo-'.bin2hex(random_bytes(6))])
            ->assertStatus(200)->assertJsonPath('run', 2);

        // The first try is given the admin, whom the check of the operation's permission read for the caller before it.
        $this->assertSame([$admin->public_id, $operation->people[1]->public_id], $operation->seen, 'The second try is not given what the first found.');
    }

    public function test_a_change_to_the_callers_own_person_is_answered_as_it_now_stands(): void
    {
        ['household' => $household, 'payer' => $payer] = $this->asSomeone(fn (): array => $this->fixture->household());
        $member = $this->person();
        $records = $this->app->make(PersonRecordService::class);
        $this->asSomeone(static fn (): Person => $records->correctDateOfBirth($member, null));
        $this->assertTrue($this->asSomeone(fn (): true|Refusal => $this->app->make(HouseholdService::class)->add($household, $member)));
        $caller = $this->callerOf($member);

        $this->assertContains(VisibilityClass::Account, $this->listVisibleClasses($caller, $payer), 'With no date of birth on record they are an adult of the household, as the oldest band.');
        $this->asSomeone(static function () use ($member): void {
            DB::transaction(static function () use ($member): void {
                $member->setAttribute('stated_age', 'under18');
                $member->save();
            });
        });

        $this->assertNotContains(VisibilityClass::Account, $this->listVisibleClasses($caller, $payer), 'An age saved as under 18 makes them a person under 18 of it.');
        $this->asSomeone(fn (): Person => $records->correctDateOfBirth($member, $this->fixture->bornYearsAgo(30)));

        $this->assertContains(VisibilityClass::Account, $this->listVisibleClasses($caller, $payer), 'Their date of birth given, they are an adult of it.');
        $this->assertSame([], $this->leave($household, $member));
    }

    public function test_a_household_left_a_membership_ended_and_a_role_given_are_answered_as_they_now_stand(): void
    {
        ['household' => $household, 'payer' => $payer, 'adult' => $adult] = $this->asSomeone(fn (): array => $this->fixture->household());
        $caller = $this->callerOf($adult);
        $this->assertContains(VisibilityClass::Account, $this->listVisibleClasses($caller, $payer));
        $this->assertSame([], $this->leave($household, $adult));
        $this->assertSame([], $this->listVisibleClasses($caller, $payer), 'The household left, the payer is nobody of theirs.');

        $authorizer = $this->app->make(Authorizer::class);
        $membership = $this->asSomeone(fn (): Membership => $this->app->make(MembershipFixture::class)->inGoodStanding());
        $holder = $this->stored(Person::class)->findOrFail($membership->person_id);
        $member = $this->callerOf($holder);
        $this->assertTrue($authorizer->checkOperation($member, Permission::AccessToolView));
        $ended = $this->asSomeone(fn (): Membership|Refusal => $this->app->make(MembershipRepository::class)->end($membership, null, 'Ended by the test.', ActedBy::person($this->person())));
        $this->assertInstanceOf(Membership::class, $ended);
        $this->assertNotTrue($authorizer->checkOperation($member, Permission::AccessToolView), 'The membership ended, they no longer hold what good standing gives.');

        $this->assertNotTrue($authorizer->checkOperation($member, Permission::MembersPersonCreate));
        $this->grantRoleTo($holder, $this->role(self::everyPermissionOf([Area::Members])));
        $this->assertTrue($authorizer->checkOperation($member, Permission::MembersPersonCreate), 'The role given, they hold what it gives.');
    }

    public function test_the_callers_own_person_merged_into_another_is_left_out_as_it_now_stands(): void
    {
        $authorizer = $this->app->make(Authorizer::class);
        [$merged, $kept] = [$this->person(), $this->person()];
        $this->grantRoleTo($merged, $this->role(self::everyPermissionOf([Area::Members])));
        $caller = $this->callerOf($merged);
        $this->assertTrue($authorizer->checkOperation($caller, Permission::MembersPersonCreate));
        $this->assertTrue($authorizer->checkRecord($caller, Permission::MembersPersonView, new SharedOwnRecord($merged->id, null)));

        $this->assertInstanceOf(Person::class, $this->asSomeone(fn (): Person|Refusal => $this->app->make(PersonMergeService::class)->merge($kept, $merged, $merged)));

        $this->assertNotTrue($authorizer->checkOperation($caller, Permission::MembersPersonCreate), 'Merged into another, the caller\'s own person is nobody, and holds nothing.');
        $this->assertNotTrue($authorizer->checkRecord($caller, Permission::MembersPersonView, new SharedOwnRecord($merged->id, null)), 'Nor is the merged record their own any more.');
        $this->assertSame([], $this->listVisibleClasses($caller, $merged), 'The merged person is left out.');
    }

    /**
     * How many statements on the people's table one caller's questions about records of some people make.
     *
     * @param  Caller  $caller  Who asks.
     * @param  list<Person>  $people  The person each record is about.
     */
    private function peopleReadsOf(Caller $caller, array $people): int
    {
        $authorizer = $this->app->make(Authorizer::class);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            foreach ($people as $person) {
                $authorizer->checkRecord($caller, Permission::MembersPersonMineView, new SharedOwnRecord($person->id, null));
            }
            $log = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        return count(array_filter($log, static fn (array $entry): bool => str_contains((string) $entry['query'], 'from "people"')));
    }

    /**
     * The classes of a person's fields the caller sees, as the function answers for one person.
     *
     * @param  Caller  $caller  Who asks.
     * @param  Person  $person  Whose fields.
     * @return list<VisibilityClass>
     */
    private function listVisibleClasses(Caller $caller, Person $person): array
    {
        return $this->app->make(Authorizer::class)->visibleClasses($caller, $person->publicId());
    }

    /**
     * Take a person out of a household, as a test puts back what it changed.
     *
     * @param  Household  $household  The household.
     * @param  Person  $person  Who leaves.
     * @return list<string> The refusal's code, where it was refused.
     */
    private function leave(Household $household, Person $person): array
    {
        $left = $this->asSomeone(fn (): true|Refusal => $this->app->make(HouseholdService::class)->remove($household, $person));

        return $left === true ? [] : [$left->code->value];
    }
}
