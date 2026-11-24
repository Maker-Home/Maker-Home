<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Services\Billing\RenewalsByInvoice;
use App\Services\Memberships\PlanService;
use App\Support\ActedBy;
use App\Support\Billing\BillingDay;
use App\Support\Memberships\PlanChange;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Api\GuardedWrites;
use Tests\Support\IntegrationKeys\KeyActorChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * The writes of billing take their membership's tag (docs/design.md API-26, MIG-27, PAY-13), the clock
 * stopped: having it renew by invoice, clearing that, and resuming a renewal held. Each is refused without it
 * and from a tag another's change moved past, with nothing written and no audit entry, and taken from the
 * current one, answering the membership with its new tag. A weak tag and `*` are refused as malformed, and a
 * personal token and an integration key are held to it as a person is, and a token its person narrowed is
 * asked it where it reads the membership and not where it does not. What a payer's account shows, worked
 * out at each read, holds still as the clock moves.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class BillingTagsTest extends BillingTestCase
{
    use GuardedWrites;

    /** What an admin of billing holds, with the classes that read the answer whole. */
    private const array ADMIN = [Permission::MoneyAccountChargeDue, Permission::MoneyMembershipRenewalDelete, Permission::MoneyMembershipRenewalEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView];

    /** The billing day the memberships start on, a month before the day the test runs on. */
    private string $start;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->start = $this->billingToday();
        $this->onDay((new BillingDay($this->start))->monthsAfter($this->start, 1));
        $this->freezeTime();
    }

    public function test_each_write_of_billing_is_refused_without_the_tag_and_from_a_stale_one_and_taken_from_the_current_one(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);

        $this->assertRefusedWithoutTag($this->writes(), $as);
        $this->assertStaleRefusedAndCurrentTaken($this->writes(), $as);
    }

    public function test_a_weak_tag_and_any_tag_are_refused_as_malformed(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);

        $this->assertWeakAndAnyRefused($this->writes()['setRenewalByInvoice'], $as);
    }

    public function test_a_personal_token_and_an_integration_key_are_held_to_the_tag_as_a_person_is(): void
    {
        [, $token] = $this->signedInWithPersonalToken(self::ADMIN, KeyActorChecks::withFactor($this->app, $this->people));
        $key = KeysAlone::headers(KeysAlone::make($this->app, $this->people, self::ADMIN));

        $this->assertGuardedFor($this->writes()['setRenewalByInvoice'], $token, 'A personal token');
        $this->assertGuardedFor($this->writes()['resumeRenewal'], $key, 'An integration key');
    }

    public function test_a_token_its_person_narrowed_is_asked_the_tag_where_it_reads_the_membership_and_none_where_it_does_not(): void
    {
        $person = KeyActorChecks::withFactor($this->app, $this->people);
        $this->give($person, self::ADMIN);
        $reads = $this->callers->withPersonalToken($person, [TokenScope::MoneyChange, TokenScope::MembersRead, TokenScope::RolePowers])['headers'];
        // Money changed with the admin work and nothing of members: it sets the renewal and does not read the membership.
        $writesOnly = $this->callers->withPersonalToken($person, [TokenScope::MoneyChange, TokenScope::RolePowers])['headers'];
        [, $as] = $this->signedIn(self::ADMIN);
        $write = $this->writes()['setRenewalByInvoice'];

        $read = ($write['record'])();
        $refused = ($write['write'])($read, $reads);
        $this->assertSame([428, 'ifMatchNeeded'], [$refused->getStatusCode(), $refused->json('error.code')], 'A token that reads the membership is asked its tag.');
        $this->assertSame(200, ($write['write'])($read, $this->withTagOf($read, $reads))->getStatusCode(), 'It is taken with the tag.');

        $this->assertTakenWithoutReading($write, $writesOnly, $as);
    }

    public function test_a_clear_sent_from_a_form_drawn_before_another_admins_set_is_refused_and_the_set_stands(): void
    {
        [, $first] = $this->signedIn([...self::ADMIN, Permission::MoneyAccountView]);
        [, $second] = $this->signedIn([...self::ADMIN, Permission::MoneyAccountView]);
        $membership = $this->paidMembership($this->payer(), $this->planOf(), $this->start, MembershipTermDays::lastOf(new BillingDay($this->start), $this->start));
        $read = '/api/v1/memberships/'.$membership->public_id;
        $drawn = $this->withTagOf($read, $second);
        $this->callOperation('GET', $read, null, $second)->assertOk()->assertJsonPath('renewsByInvoice', false);

        $this->callOperationFromRead('PUT', $read.'/renewalByInvoice', null, $first)->assertOk()->assertJsonPath('renewsByInvoice', true);

        $this->callOperation('DELETE', $read.'/renewalByInvoice', null, $drawn)->assertStatus(412)->assertJsonPath('error.code', 'changedSinceRead');
        $this->assertTrue($this->app->make(RenewalsByInvoice::class)->renewsByInvoice($membership), 'The first admin\'s set stands.');
    }

    /**
     * Each guarded write of billing, on a membership of its own.
     *
     * @return array<string, array{record: \Closure(): string, write: \Closure(string, array<string, string>): TestResponse<Response>, meanwhile: \Closure(string): void, stored: \Closure(string): mixed}>
     */
    private function writes(): array
    {
        $paid = fn (): string => '/api/v1/memberships/'.$this->paidMembership($this->payer(), $this->planOf(), $this->start, MembershipTermDays::lastOf(new BillingDay($this->start), $this->start))->public_id;
        $renamed = function (string $read): void {
            $plan = $this->stored(Plan::class)->whereKey($this->membershipAt($read)->plan_id)->firstOrFail();
            $this->assertNotInstanceOf(Refusal::class, $this->app->make(PlanService::class)->change($plan, new PlanChange(name: 'Renamed '.bin2hex(random_bytes(3)))));
        };
        $stored = fn (string $read): array => [
            (array) DB::table('memberships')->where('public_id', basename($read))->first(),
            DB::table('invoice_renewals')->where('membership_id', $this->membershipAt($read)->id)->count(),
            DB::table('renewal_resumptions')->where('membership_id', $this->membershipAt($read)->id)->count(),
        ];

        return [
            'setRenewalByInvoice' => ['record' => $paid, 'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('PUT', $read.'/renewalByInvoice', null, $headers), 'meanwhile' => $renamed, 'stored' => $stored],
            'clearRenewalByInvoice' => [
                'record' => function () use ($paid): string {
                    $read = $paid();
                    $this->assertTrue($this->app->make(RenewalsByInvoice::class)->change($this->membershipAt($read), true));

                    return $read;
                },
                'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('DELETE', $read.'/renewalByInvoice', null, $headers),
                'meanwhile' => $renamed,
                'stored' => $stored,
            ],
            'resumeRenewal' => ['record' => fn (): string => '/api/v1/memberships/'.$this->held()->public_id, 'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('DELETE', $read.'/renewalHold', null, $headers), 'meanwhile' => $renamed, 'stored' => $stored],
        ];
    }

    /**
     * A membership whose renewal is held: its first term began a month ago, and its renewal, raised today, was
     * voided after it was raised.
     */
    private function held(): Membership
    {
        $payer = $this->payer('neverWorks');
        $membership = $this->paidMembership($payer, $this->planOf(), $this->start, MembershipTermDays::lastOf(new BillingDay($this->start), $this->start));
        $this->runHour();
        $renewal = $this->renewals($payer)[0];
        $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($renewal, $this->linesOf($renewal)[0], LedgerAdjustmentType::Void, 2500, 'Raised by mistake.', ActedBy::system()));

        return $membership;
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
}
