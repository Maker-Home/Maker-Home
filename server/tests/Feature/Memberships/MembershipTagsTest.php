<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\Memberships\Memberships;
use App\Enums\Catalogue\Permission;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\Memberships\PlanTerm;
use App\Models\Ledger\Invoice;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPlanChange;
use App\Models\Memberships\Plan;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Memberships\GraceExtensionWriter;
use App\Services\Memberships\MembershipPlanChanges;
use App\Services\Memberships\PlanService;
use App\Support\ActedBy;
use App\Support\Billing\BillingDay;
use App\Support\Memberships\NewMembership;
use App\Support\Memberships\PlanChange;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Billing\BillingTestCase;
use Tests\Feature\Billing\MembershipTermDays;
use Tests\Support\Api\GuardedWrites;
use Tests\Support\IntegrationKeys\KeyActorChecks;
use Tests\Support\IntegrationKeys\KeysAlone;
use Tests\Support\Memberships\ShownPlanChange;

/**
 * The writes of memberships and plans take their record's tag (docs/design.md API-26, MEM-6, MEM-7, MEM-9,
 * MEM-11, PAY-26), the clock stopped: a cancellation, its taking back, an end, an extension of grace and its
 * clearing take the membership's, a change of a plan takes the plan's, and a change of a membership's plan
 * takes the membership's. Each is refused without it and from a tag another's change moved past, with nothing
 * written and no audit entry, and taken from the current one, answering the record with its new tag. A weak
 * tag and `*` are refused as malformed, and a personal token and an integration key are held to it as a
 * person is. Fields worked out from other records, the holder's name and the days paid, leave the tag.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class MembershipTagsTest extends BillingTestCase
{
    use GuardedWrites;

    /** What the admin who makes each write holds, with the classes that read the answer whole. */
    private const array ADMIN = [
        Permission::MembersMembershipCancel, Permission::MembersMembershipReactivate, Permission::MembersMembershipPlanChangeCreate, Permission::MembersMembershipPlanChangeDelete, Permission::MembersMembershipPlanChangePreview, Permission::MembersFreeMonthGrantCreate, Permission::MembersFreeMonthGrantDelete, Permission::MembersMembershipCreate, Permission::MembersMembershipEnd, Permission::MoneyGraceExtensionDelete, Permission::MoneyGraceExtensionEdit, Permission::MoneyRecoveryCaseClose, Permission::MoneyRecoveryCaseEdit, Permission::MoneyRecoveryCaseHold, Permission::MoneyRecoveryCaseRelease, Permission::MoneyRecoveryCaseSendReminder,
        Permission::MembersPlanCreate, Permission::MembersPlanEdit, Permission::MembersPlanView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView,
    ];

    /** The reason an admin gives. */
    private const string REASON = 'For the test of the tag.';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_each_write_of_memberships_is_refused_without_the_tag_and_from_a_stale_one_and_taken_from_the_current_one(): void
    {
        [$admin, $as] = $this->signedIn(self::ADMIN);

        $this->assertRefusedWithoutTag($this->writes($admin), $as);
        $this->assertStaleRefusedAndCurrentTaken($this->writes($admin), $as);
    }

    public function test_a_weak_tag_and_any_tag_are_refused_as_malformed(): void
    {
        [$admin, $as] = $this->signedIn(self::ADMIN);

        $this->assertWeakAndAnyRefused($this->writes($admin)['cancelMembership'], $as);
    }

    public function test_a_personal_token_and_an_integration_key_are_held_to_the_tag_as_a_person_is(): void
    {
        [$admin] = $this->signedIn(self::ADMIN);
        [, $token] = $this->signedInWithPersonalToken(self::ADMIN, KeyActorChecks::withFactor($this->app, $this->people));
        $key = KeysAlone::headers(KeysAlone::make($this->app, $this->people, self::ADMIN));

        $this->assertGuardedFor($this->writes($admin)['cancelMembership'], $token, 'A personal token');
        $this->assertGuardedFor($this->writes($admin)['endMembership'], $key, 'An integration key');
    }

    public function test_a_change_of_plan_is_refused_from_a_stale_tag_with_nothing_charged_and_taken_from_the_current_one(): void
    {
        $start = $this->billingToday();
        $payer = $this->payer();
        $from = $this->planOf(PlanTerm::Monthly, 2500);
        $to = $this->planOf(PlanTerm::Monthly, 4000);
        $last = MembershipTermDays::lastOf(new BillingDay($start), $start);
        $membership = $this->app->make(Memberships::class)->open(new NewMembership($payer, $from));
        $this->assertInstanceOf(Membership::class, $membership);
        $this->firstTerm($payer, $membership, $start, $last, 2500);
        $today = MembershipTermDays::after($start, 10);
        $this->onDay($today);
        [, $as] = $this->signedIn(person: $payer);
        $read = '/api/v1/memberships/'.$membership->public_id;
        $path = $read.'/planChanges';
        $body = ShownPlanChange::body($this->app->make(MembershipPlanChanges::class), $membership, ['planId' => $to->public_id, 'effectiveOn' => $today]);
        $invoices = $this->stored(Invoice::class)->count();
        $charges = $this->stored(Charge::class)->count();

        $this->assertSame([428, 'ifMatchNeeded'], $this->codeOf($this->callOperation('POST', $path, $body, [...$as, 'Idempotency-Key' => 'change-'.$this->unknownId()->value])));
        $stale = $this->withTagOf($read, [...$as, 'Idempotency-Key' => 'change-'.$this->unknownId()->value]);
        $this->rename($membership);
        $entries = $this->auditEntries();
        $this->assertSame([412, 'changedSinceRead'], $this->codeOf($this->callOperation('POST', $path, $body, $stale)));
        $this->assertSame([$invoices, $charges, 0, $entries], [$this->stored(Invoice::class)->count(), $this->stored(Charge::class)->count(), $this->stored(MembershipPlanChange::class)->where('membership_id', $membership->id)->count(), $this->auditEntries()], 'Nothing is invoiced, charged or written.');

        $this->callOperation('POST', $path, $body, $this->withTagOf($read, [...$as, 'Idempotency-Key' => 'change-'.$this->unknownId()->value]))->assertStatus(202)->assertJsonPath('state', 'pending');
        $this->assertSame($charges + 1, $this->stored(Charge::class)->count(), 'Taken from the current tag, it charges once.');
    }

    public function test_the_holders_name_and_the_days_paid_are_worked_out_at_each_read_and_leave_the_tag(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $membership = $this->fixture->inGoodStanding();
        $read = '/api/v1/memberships/'.$membership->public_id;
        $before = $this->callOperation('GET', $read, headers: $as)->assertStatus(200);

        $holder = $this->stored(Person::class)->whereKey($membership->person_id)->firstOrFail();
        DB::transaction(static function () use ($holder): void {
            $holder->display_name = 'Renamed '.bin2hex(random_bytes(3));
            $holder->save();
        });
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Memberships::class)->recordPeriod($membership, $this->fixture->day(21), $this->fixture->day(50), MembershipWriter::Payment));

        $after = $this->callOperation('GET', $read, headers: $as)->assertStatus(200);
        $this->assertNotSame($before->json('paidThrough'), $after->json('paidThrough'), 'A payment moved the days paid.');
        $this->assertSame($before->json('etag'), $after->json('etag'));
    }

    /**
     * Each guarded write of memberships and plans, on a record of its own.
     *
     * @param  Person  $admin  The admin the records are made by.
     * @return array<string, array{record: \Closure(): string, write: \Closure(string, array<string, string>): TestResponse<Response>, meanwhile: \Closure(string): void, stored: \Closure(string): mixed}>
     */
    private function writes(Person $admin): array
    {
        $memberships = $this->app->make(Memberships::class);
        $paid = fn (): string => '/api/v1/memberships/'.$this->fixture->inGoodStanding()->public_id;
        $inGrace = function (): string {
            $membership = $this->app->make(Memberships::class)->open(new NewMembership($this->people->person(), $this->fixture->plan()));
            $this->assertInstanceOf(Membership::class, $membership);
            $this->assertNotInstanceOf(Refusal::class, $this->app->make(Memberships::class)->recordPeriod($membership, $this->fixture->day(-33), $this->fixture->day(-3), MembershipWriter::Payment));

            return '/api/v1/memberships/'.$membership->public_id;
        };
        $renamed = function (string $read): void {
            $this->rename($this->membershipAt($read));
        };
        $stored = fn (string $read): array => [
            (array) DB::table('memberships')->where('public_id', basename($read))->first(),
            DB::table('grace_extensions')->where('membership_id', $this->membershipAt($read)->id)->count(),
        ];

        return [
            'cancelMembership' => ['record' => $paid, 'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('POST', $read.'/cancel', null, $headers), 'meanwhile' => $renamed, 'stored' => $stored],
            'reactivateMembership' => [
                'record' => function () use ($paid, $memberships, $admin): string {
                    $read = $paid();
                    $this->assertNotInstanceOf(Refusal::class, $memberships->cancel($this->membershipAt($read), ActedBy::person($admin)));

                    return $read;
                },
                'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('POST', $read.'/reactivate', null, $headers),
                'meanwhile' => $renamed,
                'stored' => $stored,
            ],
            'endMembership' => [
                'record' => function () use ($memberships, $admin): string {
                    $assigned = $memberships->assign($this->people->person(), $this->fixture->plan(), 'Sample assignment.', $this->fixture->day(60), ActedBy::person($admin));
                    $this->assertInstanceOf(Membership::class, $assigned);

                    return '/api/v1/memberships/'.$assigned->public_id;
                },
                'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('PUT', $read.'/end', ['reason' => self::REASON], $headers),
                'meanwhile' => $renamed,
                'stored' => $stored,
            ],
            'extendGrace' => ['record' => $inGrace, 'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('PUT', $read.'/graceExtension', ['until' => $this->fixture->day(20), 'reason' => self::REASON], $headers), 'meanwhile' => $renamed, 'stored' => $stored],
            'clearGraceExtension' => [
                'record' => function () use ($inGrace, $admin): string {
                    $read = $inGrace();
                    $this->assertNotInstanceOf(Refusal::class, $this->app->make(GraceExtensionWriter::class)->extend($this->membershipAt($read), ActedBy::person($admin), $this->fixture->day(10), self::REASON));

                    return $read;
                },
                'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('DELETE', $read.'/graceExtension', null, $headers),
                'meanwhile' => $renamed,
                'stored' => $stored,
            ],
            'changePlan' => [
                'record' => fn (): string => '/api/v1/plans/'.$this->fixture->plan()->public_id,
                'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('PATCH', $read, ['name' => 'Changed '.bin2hex(random_bytes(3))], $headers),
                'meanwhile' => function (string $read): void {
                    $this->renamePlan($this->stored(Plan::class)->where('public_id', basename($read))->firstOrFail());
                },
                'stored' => static fn (string $read): array => (array) DB::table('plans')->where('public_id', basename($read))->first(),
            ],
        ];
    }

    /**
     * Rename a membership's plan, as another admin would, so the membership's tag moves.
     *
     * @param  Membership  $membership  The membership.
     */
    private function rename(Membership $membership): void
    {
        $this->renamePlan($this->stored(Plan::class)->whereKey($membership->fresh()?->plan_id)->firstOrFail());
    }

    /**
     * Rename a plan, as another admin would.
     *
     * @param  Plan  $plan  The plan.
     */
    private function renamePlan(Plan $plan): void
    {
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(PlanService::class)->change($plan, new PlanChange(name: 'Renamed '.bin2hex(random_bytes(3)))));
    }

    /**
     * The membership a read's path names.
     *
     * @param  string  $read  The path of its read.
     */
    private function membershipAt(string $read): Membership
    {
        return $this->stored(Membership::class)->where('public_id', basename($read))->firstOrFail();
    }

    /**
     * The status and the code of a refusal.
     *
     * @param  TestResponse<Response>  $response  The answer.
     * @return array{0: int, 1: mixed}
     */
    private function codeOf(TestResponse $response): array
    {
        return [$response->getStatusCode(), $response->json('error.code')];
    }
}
