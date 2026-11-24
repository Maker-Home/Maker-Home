<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Payments\PaymentsChargeState;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use App\Services\Payments\ChargeWorker;
use App\Support\Payments\PaymentsSettings;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Api\GuardedWrites;

/**
 * settleChargeByHand through the whole API layer (docs/design.md PAY-16, PRM-14, SEC-10, SEC-17, SEC-59,
 * SEC-62, API-4): an admin who has looked at the payment company's records settles a charge stuck past
 * the setting's age, taken, as the worker would have recorded it, once for one key, or not taken, which
 * frees its lines; a settling rolled back leaves no payment, job or hook; a charge not yet stuck is refused; a member, a key and an unknown charge are refused;
 * an undeclared field and a taken charge without its reference are refused; and no answer may be stored.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class SettleChargeByHandTest extends PaymentsTestCase
{
    use GuardedWrites;

    public function test_an_admin_settles_a_stuck_charge_taken_once_and_it_is_recorded_as_the_worker_would_have(): void
    {
        [$charge, $invoice] = $this->stuckCharge();
        [$admin, $as] = $this->signedIn([Permission::MoneyChargeSettle, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->reauthentications->given = true;
        $headers = [...$as, 'Idempotency-Key' => 'hand-'.$this->unknownId()->value];
        $body = ['outcome' => 'taken', 'companyReference' => 'fake-ch-found-by-hand', 'takenOn' => $this->ledgerRows->day(-1)];

        $response = $this->callOperationFromRead('POST', $this->path($charge), $body, $headers)->assertStatus(200)
            ->assertJsonPath('id', $charge->public_id)->assertJsonPath('state', 'succeeded')->assertHeader('Cache-Control', 'no-store');
        $this->callOperationFromRead('POST', $this->path($charge), $body, $headers)->assertStatus(200)->assertJsonPath('state', $response->json('state'));

        $payment = $this->stored(Payment::class)->where('reference', $charge->public_id)->sole();
        $this->assertSame([$this->ledgerRows->day(-1), 1800, $invoice->payer_person_id], [$payment->received_on, $payment->amount, $payment->payer_person_id]);
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($invoice)->owed());
        $this->assertSame('fake-ch-found-by-hand', $this->stored(Charge::class)->whereKey($charge->id)->sole()->company_reference);
        $entry = DB::table('audit_entries')->where('record_public_id', $charge->public_id)->orderByDesc('id')->first();
        $this->assertNotNull($entry);
        $this->assertSame([$admin->public_id, 'settleChargeByHand'], [$entry->actor_person_id, $entry->operation_id]);
        $this->callOperationFromRead('POST', $this->path($charge), $body, [...$as, 'Idempotency-Key' => 'hand-'.$this->unknownId()->value])->assertStatus(409)->assertJsonPath('error.code', 'chargeNotStuck');
        $this->assertSame([], $this->company->taken, 'The company was never asked to take it again.');
    }

    public function test_a_stuck_charge_not_taken_is_failed_and_its_lines_can_be_paid_again(): void
    {
        [$charge, $invoice] = $this->stuckCharge();
        [, $as] = $this->signedIn([Permission::MoneyChargeSettle, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->reauthentications->given = true;

        $this->callOperationFromRead('POST', $this->path($charge), ['outcome' => 'notTaken'], [...$as, 'Idempotency-Key' => 'hand-'.$this->unknownId()->value])->assertStatus(200)
            ->assertJsonPath('state', 'failed')->assertJsonPath('failureReason', PaymentFailureReason::CompanyFault->value);

        $this->assertSame(0, $this->stored(Payment::class)->where('reference', $charge->public_id)->count());
        $this->assertSame(1, $this->hooksAbout('payment.failed', 'chargeId', $charge->public_id));
        $again = $this->payments->charge($invoice);
        $this->assertNotSame($charge->id, $again->id, 'Its lines are free.');
    }

    #[Group('slow')]
    public function test_a_charge_whose_send_is_never_answered_and_never_found_is_stuck_from_its_first_send_and_settled_as_not_taken(): void
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $this->savedFake($payer, $plugin);
        $invoice = $this->ledgerRows->invoice($payer, [1800]);
        $charge = $this->payments->charge($invoice);
        $this->script->misbehave($plugin->name(), 'chargeSavedMethod', 'throw');
        $this->work();
        $firstSent = $this->stored(Charge::class)->whereKey($charge->id)->sole()->sent_at;
        $this->assertNotNull($firstSent);

        for ($minutes = 11; $minutes <= 25 * 60; $minutes += 11) {
            $this->travelTo($firstSent->addMinutes($minutes));
            $this->settle();
            $this->work();
        }

        $sending = $this->stored(Charge::class)->whereKey($charge->id)->sole();
        $this->assertSame(PaymentsChargeState::Sending, $sending->state);
        $this->assertGreaterThan($firstSent, $sending->sent_at, 'It was sent again all day.');
        $this->assertTrue($this->app->make(ChargeWorker::class)->isStuck($sending), 'Sending it again never makes it younger.');
        [, $as] = $this->signedIn([Permission::MoneyChargeSettle, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->reauthentications->given = true;
        $this->callOperationFromRead('POST', $this->path($charge), ['outcome' => 'notTaken'], [...$as, 'Idempotency-Key' => 'hand-'.$this->unknownId()->value])->assertStatus(200)->assertJsonPath('state', 'failed');
        $this->script->misbehave($plugin->name(), 'chargeSavedMethod', 'none');
        $this->assertNotSame($charge->id, $this->payments->charge($invoice)->id, 'Its lines are free.');
    }

    public function test_a_settling_by_hand_rolled_back_leaves_no_payment_no_job_and_no_hook(): void
    {
        [$charge, $invoice] = $this->stuckCharge();
        $hooks = DB::table('hook_outbox')->count();
        $jobs = $this->waiting();

        foreach ([['fake-ch-rolled-back', $this->ledgerRows->day(-1)], [null, null]] as [$reference, $day]) {
            try {
                DB::transaction(function () use ($charge, $reference, $day): void {
                    $settled = $this->app->make(ChargeWorker::class)->settleByHand($charge, $reference, $day);
                    $this->assertInstanceOf(Charge::class, $settled);
                    $this->assertTrue($settled->state->isSettled());

                    throw new \RuntimeException('The operation failed after the charge was settled.');
                });
            } catch (\RuntimeException) {
            }
        }

        $this->assertSame(PaymentsChargeState::Pending, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);
        $this->assertSame(0, $this->stored(Payment::class)->where('reference', $charge->public_id)->count());
        $this->assertSame(1800, $this->app->make(LedgerReader::class)->view($invoice)->owed());
        $this->assertSame($hooks, DB::table('hook_outbox')->count());
        $this->assertSame($jobs, $this->waiting());
    }

    public function test_a_charge_not_yet_stuck_is_refused_and_a_recent_reauthentication_and_a_key_are_asked(): void
    {
        [, $as] = $this->signedIn([Permission::MoneyChargeSettle, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [$charge] = $this->stuckCharge(stuck: false);
        $body = ['outcome' => 'notTaken'];

        $this->reauthentications->given = false;
        $this->callOperationFromRead('POST', $this->path($charge), $body, [...$as, 'Idempotency-Key' => 'hand-'.$this->unknownId()->value])->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->assertContains([Reauthentication::Recent, 'settleChargeByHand', [$charge->public_id]], $this->reauthentications->asked, 'A standing reauthentication is asked, not one for this call alone.');
        $this->reauthentications->given = true;
        $this->freshKeyForEachWrite = false;
        $this->callOperationFromRead('POST', $this->path($charge), $body, $as)->assertStatus(400)->assertJsonPath('error.code', 'idempotencyKeyNeeded');
        $this->callOperationFromRead('POST', $this->path($charge), $body, [...$as, 'Idempotency-Key' => 'hand-'.$this->unknownId()->value])->assertStatus(409)->assertJsonPath('error.code', 'chargeNotStuck');

        $this->assertSame(PaymentsChargeState::Pending, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);
    }

    public function test_a_member_an_unknown_charge_and_input_the_operation_does_not_take_are_refused(): void
    {
        [$charge] = $this->stuckCharge();
        $payer = $this->stored(Charge::class)->whereKey($charge->id)->sole()->person_id;
        [, $own] = $this->signedIn(person: $this->stored(Person::class)->whereKey($payer)->sole());
        [, $admin] = $this->signedIn([Permission::MoneyChargeSettle, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->reauthentications->given = true;
        $key = fn (): array => ['Idempotency-Key' => 'hand-'.$this->unknownId()->value];

        $this->callOperationFromRead('POST', $this->path($charge), ['outcome' => 'notTaken'], [...$own, ...$key()])->assertStatus(403)->assertJsonPath('error.permission', 'money.charge.settle');
        $this->callOperationFromRead('POST', '/api/v1/charges/'.$this->unknownId()->value.'/settle', ['outcome' => 'notTaken'], [...$admin, ...$key()])->assertStatus(404);
        $this->callOperationFromRead('POST', $this->path($charge), ['outcome' => 'notTaken', 'amount' => 1], [...$admin, ...$key()])->assertStatus(400)->assertJsonPath('error.code', 'malformed');
        $this->callOperationFromRead('POST', $this->path($charge), ['outcome' => 'taken'], [...$admin, ...$key()])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['companyReference']]]);
        $this->callOperationFromRead('POST', $this->path($charge), ['outcome' => 'notTaken', 'takenOn' => $this->ledgerRows->day(0)], [...$admin, ...$key()])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['takenOn']]]);
        $this->callOperationFromRead('POST', $this->path($charge), ['outcome' => 'taken', 'companyReference' => 'fake-ch-x', 'takenOn' => $this->ledgerRows->day(1)], [...$admin, ...$key()])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['takenOn']]]);

        $this->assertSame(PaymentsChargeState::Pending, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state, 'Nothing was settled.');
    }

    public function test_settling_a_charge_by_hand_is_refused_without_its_tag_and_from_a_stale_one_and_taken_from_the_current_one(): void
    {
        // Stuck charges are made first, since a charge sticks only as time passes, and the admin signs in after.
        $stuck = [$this->stuckCharge(false)[0], $this->stuckCharge(false)[0]];
        $this->travel(PaymentsSettings::DEFAULT_STUCK_AFTER_SECONDS + 1)->seconds();
        [, $as] = $this->signedIn([Permission::MoneyChargeSettle, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->reauthentications->given = true;
        $writes = [
            'settleChargeByHand' => [
                'record' => function () use (&$stuck): string {
                    $charge = array_shift($stuck);
                    $this->assertInstanceOf(Charge::class, $charge);

                    return '/api/v1/charges/'.$charge->public_id;
                },
                'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('POST', $read.'/handSettlements', ['outcome' => 'notTaken'], [...$headers, 'Idempotency-Key' => 'hand-'.$this->unknownId()->value]),
                // The payment company's word that contradicts nothing, as a report of it brings: the charge as shown moved.
                'meanwhile' => function (string $read): void {
                    DB::transaction(function () use ($read): void {
                        $charge = $this->stored(Charge::class)->where('public_id', basename($read))->firstOrFail();
                        $charge->description = 'Described again meanwhile';
                        $charge->save();
                    });
                },
                'stored' => fn (string $read): array => [(array) DB::table('charges')->where('public_id', basename($read))->first(), DB::table('payments')->count()],
            ],
        ];

        $this->assertRefusedWithoutTag($writes, $as);
        $this->assertStaleRefusedAndCurrentTaken($writes, $as);
    }

    public function test_the_check_of_the_tag_takes_the_writers_locks_and_then_the_charges_row_before_the_write_reads_it(): void
    {
        [$charge] = $this->stuckCharge();
        [, $as] = $this->signedIn([Permission::MoneyChargeSettle, Permission::MoneyPaymentView, Permission::MoneyChargeView, Permission::MoneyRefundOrderView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->reauthentications->given = true;
        $headers = $this->withTagOf('/api/v1/charges/'.$charge->public_id, [...$as, 'Idempotency-Key' => 'hand-'.$this->unknownId()->value]);
        $statements = [];
        DB::listen(static function (QueryExecuted $query) use (&$statements): void {
            $statements[] = [$query->sql, $query->bindings];
        });

        $this->callOperation('POST', $this->path($charge), ['outcome' => 'taken', 'companyReference' => 'fake-ch-found-by-hand', 'takenOn' => $this->ledgerRows->day(-1)], $headers)->assertStatus(200)->assertJsonPath('state', 'succeeded');

        $workerLock = array_keys(array_filter($statements, static fn (array $statement): bool => str_contains($statement[0], 'advisory') && in_array(ChargeWorker::lockOf($charge->public_id), $statement[1], true)));
        $rowLocks = array_keys(array_filter($statements, static fn (array $statement): bool => str_contains($statement[0], 'from "charges"') && str_contains($statement[0], 'for update')));
        $this->assertGreaterThanOrEqual(2, count($workerLock), 'The check and the write each take the worker\'s lock.');
        $this->assertNotSame([], $rowLocks);
        $this->assertLessThan($workerLock[1], $rowLocks[0], 'The check locks the charge\'s row before the write begins, so a report of it waits until the settling ends.');
    }

    /**
     * A charge pending at its payment company, stuck past the setting's age or not, with its invoice.
     *
     * @param  bool  $stuck  Whether the clock is moved past the setting's age.
     * @return array{0: Charge, 1: Invoice}
     */
    private function stuckCharge(bool $stuck = true): array
    {
        $plugin = $this->fakePlugin();
        $payer = $this->people->person();
        $this->savedFake($payer, $plugin, 'pending');
        $invoice = $this->ledgerRows->invoice($payer, [1800]);
        $charge = $this->payments->charge($invoice);
        $this->work();
        $this->company->taken = [];
        $this->assertSame(PaymentsChargeState::Pending, $this->stored(Charge::class)->whereKey($charge->id)->sole()->state);
        if ($stuck) {
            $this->travel(PaymentsSettings::DEFAULT_STUCK_AFTER_SECONDS + 1)->seconds();
        }

        return [$charge, $invoice];
    }

    /**
     * The operation's path for a charge.
     *
     * @param  Charge  $charge  The charge.
     */
    private function path(Charge $charge): string
    {
        return '/api/v1/charges/'.$charge->public_id.'/settle';
    }
}
