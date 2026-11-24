<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Models\Billing\RenewalResumption;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Memberships\Membership;
use App\Services\Audit\MigrationWindow;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\ActedBy;
use App\Support\Billing\BillingDay;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeyActorChecks;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key resumes a renewal a term given back holds (docs/design.md PAY-6, PAY-10, API-22,
 * AUD-1): a key given the permission to run billing resumes it, once for one press, and the resumption names
 * the key and no person, with the key as its audit entry's actor. It charges nothing now. A key without the
 * permission is refused and nothing is written. A person's resumption names the person, and so does one by
 * a personal token and one by the frontend's key beside a person's token. Until the migration that keeps the
 * key has run, a key is refused and a person's resumption is taken.
 */
final class KeyResumeRenewalTest extends BillingTestCase
{
    /** What a key, or an admin, who resumes a renewal is given. */
    private const array RESUMES = [Permission::MoneyAccountChargeDue, Permission::MoneyMembershipRenewalDelete, Permission::MoneyMembershipRenewalEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView];

    public function test_a_key_resumes_a_renewal_once_and_the_resumption_names_the_key(): void
    {
        [$membership] = $this->held(1);
        $made = KeysAlone::make($this->app, $this->people, self::RESUMES);
        $headers = KeysAlone::headers($made);

        $first = $this->resume($membership, $headers)->assertStatus(200)->assertHeader('Cache-Control', 'no-store')->assertJsonPath('renewalHoldReasons', []);
        $this->assertSame($first->json(), $this->resume($membership, $headers)->assertStatus(200)->json(), 'The repeat answers the first.');
        $this->resume($membership, KeysAlone::headers($made))->assertStatus(200);

        $resumption = $this->stored(RenewalResumption::class)->where('membership_id', $membership->id)->sole();
        $this->assertSame([null, $made->key->id], [$resumption->resumed_by_person_id, $resumption->resumed_by_integration_key_id]);
        KeyActorChecks::assertActorIsTheKey($this, $resumption->public_id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'renewal_resumptions', $resumption->id, 'resumed', $this->people->person()->id);
    }

    public function test_a_key_without_the_permission_is_refused_and_a_persons_resumption_names_the_person(): void
    {
        [$membership] = $this->held(1);
        $unable = KeysAlone::make($this->app, $this->people, [Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView]);
        [$admin, $as] = $this->signedIn(self::RESUMES);

        $this->resume($membership, KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame(0, $this->stored(RenewalResumption::class)->where('membership_id', $membership->id)->count(), 'Nothing is written.');
        $this->resume($membership, $as)->assertStatus(200)->assertJsonPath('renewalHoldReasons', []);

        $resumption = $this->stored(RenewalResumption::class)->where('membership_id', $membership->id)->sole();
        $this->assertSame([$admin->id, null], [$resumption->resumed_by_person_id, $resumption->resumed_by_integration_key_id]);
    }

    public function test_a_personal_token_and_the_frontends_key_beside_a_persons_token_each_record_the_person(): void
    {
        [$first, $second] = $this->held(2);
        [$owner, $token] = $this->signedInWithPersonalToken(self::RESUMES, KeyActorChecks::withFactor($this->app, $this->people));
        [$beside, $as] = $this->signedIn(self::RESUMES);

        $this->resume($first, $token)->assertStatus(200);
        $this->resume($second, [...$as, ...KeyActorChecks::frontendKey($this->app)])->assertStatus(200);

        foreach ([[$first, $owner->id], [$second, $beside->id]] as [$membership, $person]) {
            $resumption = $this->stored(RenewalResumption::class)->where('membership_id', $membership->id)->sole();
            $this->assertSame([$person, null], [$resumption->resumed_by_person_id, $resumption->resumed_by_integration_key_id]);
        }
    }

    public function test_while_the_column_is_pending_a_key_is_refused_and_a_persons_resumption_is_taken(): void
    {
        [$membership] = $this->held(1);
        $made = KeysAlone::make($this->app, $this->people, self::RESUMES);
        [$admin, $as] = $this->signedIn(self::RESUMES);
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE renewal_resumptions DROP COLUMN resumed_by_integration_key_id');
            });
            $this->app->instance(KeyColumns::class, new KeyColumns($this->app->make(ConnectionResolverInterface::class)));

            $this->resume($membership, KeysAlone::headers($made))->assertStatus(503)->assertJsonPath('error.code', 'unavailable')
                ->assertJsonPath('error.message', "You can't resume renewals with an integration key until the update finishes.");
            $this->resume($membership, $as)->assertStatus(200);

            $this->assertSame([$admin->id], $this->stored(RenewalResumption::class)->where('membership_id', $membership->id)->pluck('resumed_by_person_id')->all());
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Resume a membership's renewal through the API.
     *
     * @param  Membership  $membership  The membership.
     * @param  array<string, string>  $headers  The headers.
     * @return TestResponse<Response>
     */
    private function resume(Membership $membership, array $headers): TestResponse
    {
        $this->reauthentications->given = true;

        return $this->callOperationFromRead('DELETE', '/api/v1/memberships/'.$membership->public_id.'/renewalHold', headers: $headers);
    }

    /**
     * Some memberships whose first term was paid and whose renewal, not paid on its due day, was voided
     * whole, so each renewal is held; the clock is left on the due day.
     *
     * @param  int  $count  How many.
     * @return list<Membership>
     */
    private function held(int $count): array
    {
        $today = $this->billingToday();
        $billingDay = new BillingDay($today);
        $made = [];
        for ($i = 0; $i < $count; $i++) {
            $payer = $this->payer('neverWorks');
            $made[] = [$payer, $this->paidMembership($payer, $this->planOf(), $today, MembershipTermDays::lastOf($billingDay, $today))];
        }
        $this->onDay($billingDay->monthsAfter($today, 1));
        $this->runHour();
        $held = [];
        foreach ($made as [$payer, $membership]) {
            $renewal = $this->renewals($payer)[0];
            $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($renewal, $this->linesOf($renewal)[0], LedgerAdjustmentType::Void, 2500, 'Raised by mistake.', ActedBy::system()));
            $held[] = $membership;
        }
        $this->freezeTime();

        return $held;
    }
}
