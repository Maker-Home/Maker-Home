<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Contracts\Memberships\Memberships;
use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\Ledger\Invoice;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Services\Audit\MigrationWindow;
use App\Services\Billing\FirstTermInvoices;
use App\Services\Billing\MembershipTermPaid;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Ledger\PaidLineHandlers;
use App\Services\Memberships\MembershipService;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Checkouts\CheckoutsTestCase;
use Tests\Support\IntegrationKeys\KeyActorChecks;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key assigns, cancels, takes back the cancellation of and ends a membership (docs/design.md
 * MEM-9, MEM-11, API-22, AUD-1): a key given the permissions does each as an admin does, once for one press.
 * A sponsored membership names the key as who assigned it and no person, and its answer shows the assignment
 * with the key given only to a reader who may see integration keys; one to be paid records nobody, its
 * invoice raised as for an admin. A cancellation names the key, and taking it back clears both. Every
 * audit entry's actor is the key. A key without the permission is refused and nothing changes. A person's
 * acts name the person, and so do those by a personal token and by the frontend's key beside a person's
 * token. Until the migration that keeps the key has run, a key's sponsored membership and cancellation are
 * refused and a person's are taken.
 */
final class KeyMembershipTest extends CheckoutsTestCase
{
    /** What a key, or an admin, who assigns and ends memberships is given. */
    private const array ASSIGNS = [Permission::MembersFreeMonthGrantCreate, Permission::MembersFreeMonthGrantDelete, Permission::MembersMembershipCreate, Permission::MembersMembershipEnd, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];

    /** What a key, or an admin, who cancels memberships and takes cancellations back is given. */
    private const array CHANGES = [Permission::MembersMembershipCancel, Permission::MembersMembershipReactivate, Permission::MembersMembershipPlanChangeCreate, Permission::MembersMembershipPlanChangeDelete, Permission::MembersMembershipPlanChangePreview, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];

    /** The plan every membership a test assigns is on, made once. */
    private ?Plan $plan = null;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->make(PaidLineHandlers::class)->register(InvoiceLineType::MembershipTerm, fn (): MembershipTermPaid => $this->app->make(MembershipTermPaid::class));
        // The memberships are read afresh, so their invoices go through this test's ledger and price quote.
        $this->forgetMemberships();
        $this->reauthentications->given = true;
    }

    public function test_a_key_assigns_a_sponsored_membership_once_and_its_assignment_names_the_key(): void
    {
        $this->freezeTime();
        $holder = $this->people->person();
        $made = KeysAlone::make($this->app, $this->people, [...self::ASSIGNS, Permission::SystemIntegrationKeyView]);
        $headers = KeysAlone::headers($made);

        $first = $this->assign($holder, true, $headers)->assertStatus(201)->assertHeader('Cache-Control', 'no-store')
            ->assertJsonPath('assignedWithoutCharge', true)->assertJsonPath('assignment.reason', 'Sponsored by a local business.')
            ->assertJsonPath('assignment.assignedByPersonId', null)->assertJsonPath('assignment.assignedByIntegrationKeyId', $made->key->public_id);
        $this->assertSame($first->json(), $this->assign($holder, true, $headers)->assertStatus(201)->json(), 'The repeat answers the first.');

        $membership = $this->stored(Membership::class)->where('person_id', $holder->id)->sole();
        $this->assertSame([null, $made->key->id], [$membership->assigned_by_person_id, $membership->assigned_by_integration_key_id]);
        KeyActorChecks::assertActorIsTheKey($this, $membership->public_id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'memberships', $membership->id, 'assigned', $this->people->person()->id);
        [, $unseeing] = $this->signedIn(self::ASSIGNS);
        $this->callOperation('GET', '/api/v1/memberships/'.$membership->public_id, headers: $unseeing)->assertStatus(200)
            ->assertJsonPath('assignment.reason', 'Sponsored by a local business.')->assertJsonMissingPath('assignment.assignedByIntegrationKeyId');
    }

    public function test_a_key_assigns_one_to_be_paid_with_one_invoice_and_records_nobody(): void
    {
        $this->freezeTime();
        $holder = $this->people->person();
        $made = KeysAlone::make($this->app, $this->people, self::ASSIGNS);

        $this->assign($holder, false, KeysAlone::headers($made))->assertStatus(201)->assertJsonPath('standing', 'pending')->assertJsonPath('assignment', null);

        $membership = $this->stored(Membership::class)->where('person_id', $holder->id)->sole();
        $this->assertSame([null, null], [$membership->assigned_by_person_id, $membership->assigned_by_integration_key_id]);
        $this->assertSame(1, $this->stored(Invoice::class)->where('payer_person_id', $holder->id)->count(), 'One invoice.');
        KeyActorChecks::assertActorIsTheKey($this, $membership->public_id, $made);
    }

    public function test_a_key_cancels_takes_back_and_ends_a_membership_and_the_cancellation_names_the_key(): void
    {
        $this->freezeTime();
        $membership = $this->fixture->inGoodStanding();
        $made = KeysAlone::make($this->app, $this->people, self::CHANGES);
        $ender = KeysAlone::make($this->app, $this->people, self::ASSIGNS);
        $headers = KeysAlone::headers($made);

        $canceled = $this->cancel($membership, $headers)->assertStatus(200)->assertHeader('Cache-Control', 'no-store');
        $this->assertSame($canceled->json(), $this->cancel($membership, $headers)->assertStatus(200)->json(), 'The repeat answers the first.');
        $stored = $this->stored(Membership::class)->whereKey($membership->id)->sole();
        $this->assertSame([null, $made->key->id], [$stored->canceled_by_person_id, $stored->canceled_by_integration_key_id]);
        KeyActorChecks::assertActorIsTheKey($this, $membership->public_id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'memberships', $membership->id, 'canceled', $this->people->person()->id);

        $this->reactivate($membership, KeysAlone::headers($made))->assertStatus(200)->assertJsonPath('canceledAt', null);
        $stored = $this->stored(Membership::class)->whereKey($membership->id)->sole();
        $this->assertSame([null, null, null], [$stored->canceled_at, $stored->canceled_by_person_id, $stored->canceled_by_integration_key_id]);

        $this->end($membership, KeysAlone::headers($ender))->assertStatus(200)->assertJsonPath('endsOn', $this->fixture->day(-1));
        $this->assertSame($this->fixture->day(-1), $this->stored(Membership::class)->whereKey($membership->id)->sole()->ends_on);
        KeyActorChecks::assertActorIsTheKey($this, $membership->public_id, $ender);
    }

    public function test_a_key_without_the_permission_is_refused_and_nothing_changes_and_a_persons_acts_name_the_person(): void
    {
        $this->freezeTime();
        $holder = $this->people->person();
        $membership = $this->fixture->inGoodStanding();
        $unable = KeysAlone::make($this->app, $this->people, [Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $headers = KeysAlone::headers($unable);
        [$admin, $as] = $this->signedIn([...self::ASSIGNS, Permission::MembersMembershipCancel, Permission::MembersMembershipReactivate, Permission::MembersMembershipPlanChangeCreate, Permission::MembersMembershipPlanChangeDelete, Permission::MembersMembershipPlanChangePreview]);

        $this->assign($holder, true, $headers)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assign($holder, false, KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->cancel($membership, $headers)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->reactivate($membership, $headers)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->end($membership, $headers)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame(0, $this->stored(Membership::class)->where('person_id', $holder->id)->count(), 'Nothing is assigned.');
        $stored = $this->stored(Membership::class)->whereKey($membership->id)->sole();
        $this->assertSame([null, $membership->ends_on], [$stored->canceled_at, $stored->ends_on], 'Nothing is canceled or ended.');

        $this->assign($holder, true, $as)->assertStatus(201)->assertJsonPath('assignment.assignedByPersonId', $admin->public_id)->assertJsonMissingPath('assignment.assignedByIntegrationKeyId');
        $this->cancel($membership, $as)->assertStatus(200);

        $sponsored = $this->stored(Membership::class)->where('person_id', $holder->id)->sole();
        $this->assertSame([$admin->id, null], [$sponsored->assigned_by_person_id, $sponsored->assigned_by_integration_key_id]);
        $stored = $this->stored(Membership::class)->whereKey($membership->id)->sole();
        $this->assertSame([$admin->id, null], [$stored->canceled_by_person_id, $stored->canceled_by_integration_key_id]);
    }

    public function test_a_personal_token_and_the_frontends_key_beside_a_persons_token_each_record_the_person(): void
    {
        $this->freezeTime();
        $both = [...self::ASSIGNS, Permission::MembersMembershipCancel, Permission::MembersMembershipReactivate, Permission::MembersMembershipPlanChangeCreate, Permission::MembersMembershipPlanChangeDelete, Permission::MembersMembershipPlanChangePreview];
        [$owner, $token] = $this->signedInWithPersonalToken($both, KeyActorChecks::withFactor($this->app, $this->people));
        [$beside, $as] = $this->signedIn($both);
        $frontend = [...$as, ...KeyActorChecks::frontendKey($this->app)];

        foreach ([[$token, $owner], [$frontend, $beside]] as [$headers, $person]) {
            $holder = $this->people->person();
            $paid = $this->fixture->inGoodStanding();
            $this->assign($holder, true, $headers)->assertStatus(201);
            $this->cancel($paid, $headers)->assertStatus(200);

            $sponsored = $this->stored(Membership::class)->where('person_id', $holder->id)->sole();
            $canceled = $this->stored(Membership::class)->whereKey($paid->id)->sole();
            $this->assertSame([$person->id, null, $person->id, null], [$sponsored->assigned_by_person_id, $sponsored->assigned_by_integration_key_id, $canceled->canceled_by_person_id, $canceled->canceled_by_integration_key_id]);
        }
    }

    public function test_while_the_columns_are_pending_a_key_is_refused_and_a_persons_acts_are_taken(): void
    {
        $this->freezeTime();
        $holder = $this->people->person();
        $other = $this->people->person();
        $membership = $this->fixture->inGoodStanding();
        $made = KeysAlone::make($this->app, $this->people, [...self::ASSIGNS, Permission::MembersMembershipCancel, Permission::MembersMembershipReactivate, Permission::MembersMembershipPlanChangeCreate, Permission::MembersMembershipPlanChangeDelete, Permission::MembersMembershipPlanChangePreview]);
        [$admin, $as] = $this->signedIn([...self::ASSIGNS, Permission::MembersMembershipCancel, Permission::MembersMembershipReactivate, Permission::MembersMembershipPlanChangeCreate, Permission::MembersMembershipPlanChangeDelete, Permission::MembersMembershipPlanChangePreview]);
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE memberships DROP COLUMN assigned_by_integration_key_id');
                DB::statement('ALTER TABLE memberships DROP COLUMN canceled_by_integration_key_id');
            });
            $this->app->instance(KeyColumns::class, new KeyColumns($this->app->make(ConnectionResolverInterface::class)));
            $this->forgetMemberships();

            $this->assign($holder, true, KeysAlone::headers($made))->assertStatus(503)->assertJsonPath('error.code', 'unavailable')
                ->assertJsonPath('error.message', "You can't assign sponsored memberships with an integration key until the update finishes.");
            $this->cancel($membership, KeysAlone::headers($made))->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
            $this->assign($other, false, KeysAlone::headers($made))->assertStatus(201)->assertJsonPath('standing', 'pending');
            $this->assertSame(0, $this->stored(Membership::class)->where('person_id', $holder->id)->count());
            $this->assign($holder, true, $as)->assertStatus(201)->assertJsonPath('assignment.assignedByPersonId', $admin->public_id);
            $this->cancel($membership, $as)->assertStatus(200);

            $this->assertSame($admin->id, $this->stored(Membership::class)->whereKey($membership->id)->sole()->canceled_by_person_id);
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Assign a person a membership of the fixture's plan, under a fresh idempotency key unless the headers
     * carry one.
     *
     * @param  Person  $person  Who is given it.
     * @param  bool  $withoutCharge  Whether it is sponsored.
     * @param  array<string, string>  $headers  The headers.
     * @return TestResponse<Response>
     */
    private function assign(Person $person, bool $withoutCharge, array $headers): TestResponse
    {
        $this->plan ??= $this->fixture->plan();
        $body = ['personId' => $person->public_id, 'planId' => $this->plan->public_id, 'withoutCharge' => $withoutCharge];

        return $this->callOperationFromRead('POST', '/api/v1/memberships', $withoutCharge ? [...$body, 'reason' => 'Sponsored by a local business.'] : $body, ['Idempotency-Key' => 'assign-'.$this->unknownId()->value, ...$headers]);
    }

    /**
     * Cancel a membership through the API.
     *
     * @param  Membership  $membership  The membership.
     * @param  array<string, string>  $headers  The headers.
     * @return TestResponse<Response>
     */
    private function cancel(Membership $membership, array $headers): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/memberships/'.$membership->public_id.'/cancel', null, $headers);
    }

    /**
     * Take a membership's cancellation back through the API.
     *
     * @param  Membership  $membership  The membership.
     * @param  array<string, string>  $headers  The headers.
     * @return TestResponse<Response>
     */
    private function reactivate(Membership $membership, array $headers): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/memberships/'.$membership->public_id.'/reactivate', null, $headers);
    }

    /**
     * End a membership at once through the API.
     *
     * @param  Membership  $membership  The membership.
     * @param  array<string, string>  $headers  The headers.
     * @return TestResponse<Response>
     */
    private function end(Membership $membership, array $headers): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/memberships/'.$membership->public_id.'/end', ['reason' => 'Asked to stop.'], $headers);
    }

    /**
     * Forget the memberships' services, so the next call makes them afresh.
     */
    private function forgetMemberships(): void
    {
        $this->app->forgetInstance(MembershipService::class);
        $this->app->forgetInstance(Memberships::class);
        $this->app->forgetInstance(FirstTermInvoices::class);
    }
}
