<?php

declare(strict_types=1);

namespace Tests\Feature\PaymentReports;

use App\Enums\Catalogue\Reauthentication;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Integrations\PluginState;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Models\Ledger\Refund;
use App\Models\PaymentReports\RefundOrder;
use App\Services\Integrations\PluginAdministration;
use App\Services\PaymentReports\RefundWorker;
use App\Support\ActedBy;
use App\Support\Payments\PaymentsSettings;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;

/**
 * The refund's worker and its settling (docs/design.md PAY-10, PAY-16, PAY-50; decision 20 of the plan): a
 * refund whose outcome is not known stays sending and is sent again under the same key once the setting's
 * time has passed, and the money goes back once; one pending is sent again until it settles; one the
 * company refuses fails and frees what it held; one stuck past the age is reported at error on each run and
 * settled by hand by an admin, once for one key, audited under the admin; a settling rolled back leaves no
 * ledger row, no job and no hook; settling by hand asks a recent reauthentication; and a plugin with a refund under way is not switched off.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class RefundWorkerTest extends PaymentReportsTestCase
{
    public function test_an_outcome_not_known_stays_sending_and_is_sent_again_under_the_same_key_giving_back_once(): void
    {
        $paid = $this->paid([1800]);
        $this->company->actsWithoutAnswering = ['refund'];
        $order = $this->confirmed($paid['payment'], 1800);

        $this->work();
        $this->assertSame(PaymentReportsRefundState::Sending, $this->fresh($order)->state, 'Never failed by a guess.');
        $this->assertSame(0, $this->stored(Refund::class)->where('reference', $order->public_id)->count());
        $this->settleRefunds();
        $this->work();
        $this->assertSame(PaymentReportsRefundState::Sending, $this->fresh($order)->state, 'A refund sent only now is left to the call that sent it.');

        $this->travel(PaymentsSettings::DEFAULT_SETTLE_SENDING_AFTER_SECONDS + 1)->seconds();
        $this->settleRefunds();
        $this->work();

        $this->assertSame(PaymentReportsRefundState::Succeeded, $this->fresh($order)->state);
        $this->assertSame([$order->public_id => 1], $this->company->givenBack, 'The company gave it back once, under the one key.');
        $this->assertSame(1, $this->stored(Refund::class)->where('reference', $order->public_id)->count());
        $this->assertSame(0, $this->stored(RefundOrder::class)->where('payment_id', $paid['payment']->id)->where('state', '!=', PaymentReportsRefundState::Succeeded->value)->count(), 'No second refund was made.');
    }

    public function test_a_pending_refund_is_sent_again_until_it_settles(): void
    {
        $paid = $this->paid([1800], refunds: 'pending');
        $order = $this->confirmed($paid['payment'], 600);

        $this->work();
        $this->assertSame(PaymentReportsRefundState::Pending, $this->fresh($order)->state);
        $this->settleRefunds();
        $this->work();
        $this->assertSame(PaymentReportsRefundState::Pending, $this->fresh($order)->state);
        $this->company->settleRefund($order->public_id, new \DateTimeImmutable);
        $this->settleRefunds();
        $this->work();

        $this->assertSame(PaymentReportsRefundState::Succeeded, $this->fresh($order)->state);
        $this->assertSame(1, $this->stored(Refund::class)->where('reference', $order->public_id)->count());
    }

    public function test_a_refund_the_company_refuses_fails_and_frees_what_it_held(): void
    {
        $paid = $this->paid([1800], refunds: PaymentFailureReason::NeverWorks->value);
        $order = $this->confirmed($paid['payment'], 1800);

        $this->work();

        $failed = $this->fresh($order);
        $this->assertSame([PaymentReportsRefundState::Failed, PaymentFailureReason::NeverWorks], [$failed->state, $failed->failure_reason]);
        $this->assertSame(0, $this->stored(Refund::class)->where('reference', $order->public_id)->count());
        $this->assertNotInstanceOf(Refusal::class, $this->orders()->order($paid['payment'], $this->ledgerRows->money(1800), null, 'Again.', ActedBy::person($this->admin()[0])), 'What it held is free.');
    }

    public function test_a_stuck_refund_is_reported_on_each_run_and_an_admin_settles_it_by_hand_once(): void
    {
        $paid = $this->paid([1800], refunds: 'pending');
        $order = $this->confirmed($paid['payment'], 700);
        $this->work();
        [$admin, $as] = $this->admin();
        $this->reauthentications->given = true;
        $body = ['outcome' => 'givenBack', 'companyReference' => 'fake-re-found-by-hand', 'givenBackOn' => $this->ledgerRows->day(0)];

        $this->callOperationFromRead('POST', $this->handPath($order), $body, [...$as, ...$this->key()])->assertStatus(409)->assertJsonPath('error.code', 'refundNotStuck');
        $this->travel(PaymentsSettings::DEFAULT_STUCK_AFTER_SECONDS + 1)->seconds();
        $log = $this->recordedLog();
        $this->forgetWorkers();
        $this->settleRefunds();
        $this->settleRefunds();
        $this->assertSame(2, count(array_filter($log->entries(), static fn (array $record): bool => $record['level'] === 'error' && ($record['context']['refundOrderId'] ?? null) === $order->public_id)));
        DB::table('jobs')->where('queue', $this->queue)->delete();

        [$admin, $as] = $this->admin();
        $this->reauthentications->given = true;
        $headers = [...$as, ...$this->key()];
        $this->callOperationFromRead('POST', $this->handPath($order), $body, $headers)->assertStatus(200)->assertJsonPath('state', 'succeeded')->assertHeader('Cache-Control', 'no-store');
        $this->callOperationFromRead('POST', $this->handPath($order), $body, $headers)->assertStatus(200)->assertJsonPath('state', 'succeeded');
        $this->callOperationFromRead('POST', $this->handPath($order), $body, [...$as, ...$this->key()])->assertStatus(409)->assertJsonPath('error.code', 'refundNotStuck');

        $this->assertSame(1, $this->stored(Refund::class)->where('reference', $order->public_id)->count());
        $settled = $this->fresh($order);
        $this->assertSame(['fake-re-found-by-hand', RefundWorker::BY_HAND_DETAIL], [$settled->company_reference, $settled->detail]);
        $entry = DB::table('audit_entries')->where('record_public_id', $order->public_id)->orderByDesc('id')->first();
        $this->assertNotNull($entry);
        $this->assertSame([$admin->public_id, 'settleRefundByHand'], [$entry->actor_person_id, $entry->operation_id]);
    }

    public function test_settling_a_refund_by_hand_asks_a_recent_reauthentication(): void
    {
        $paid = $this->paid([1800], refunds: 'pending');
        $order = $this->confirmed($paid['payment'], 700);
        $this->work();
        [, $as] = $this->admin();
        $body = ['outcome' => 'notGivenBack'];
        $this->reauthentications->given = false;

        $this->callOperationFromRead('POST', $this->handPath($order), $body, [...$as, ...$this->key()])->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->assertContains([Reauthentication::Recent, 'settleRefundByHand', [$order->public_id]], $this->reauthentications->asked, 'A standing reauthentication is asked, not one for this call alone.');
        $this->reauthentications->given = true;
        $this->callOperationFromRead('POST', $this->handPath($order), $body, [...$as, ...$this->key()])->assertStatus(409)->assertJsonPath('error.code', 'refundNotStuck');
    }

    #[Group('slow')]
    public function test_a_refund_answered_pending_every_ten_minutes_for_a_day_is_stuck_from_its_first_send_and_settled_by_hand(): void
    {
        $paid = $this->paid([1800], refunds: 'pending');
        $order = $this->confirmed($paid['payment'], 700);
        $this->work();
        $firstSent = $this->fresh($order)->sent_at;
        $this->assertNotNull($firstSent);
        $worker = $this->app->make(RefundWorker::class);

        for ($minutes = 10; $minutes <= 25 * 60; $minutes += 10) {
            $this->travelTo($firstSent->addMinutes($minutes));
            $this->settleRefunds();
            $this->work();
        }

        $pending = $this->fresh($order);
        $this->assertSame(PaymentReportsRefundState::Pending, $pending->state);
        $this->assertGreaterThan($firstSent, $pending->sent_at, 'It was sent again all day.');
        $this->assertTrue($worker->isStuck($pending), 'Sending it again never makes it younger.');
        $settled = DB::transaction(fn (): RefundOrder|Refusal => $worker->settleByHand($pending, 'fake-re-found-by-hand', $this->ledgerRows->day(0)));
        $this->assertInstanceOf(RefundOrder::class, $settled);
        $this->assertSame(PaymentReportsRefundState::Succeeded, $settled->state);
        $this->assertSame(1, $this->stored(Refund::class)->where('reference', $order->public_id)->count());
    }

    public function test_a_stuck_refund_not_given_back_fails_and_a_settling_rolled_back_leaves_nothing(): void
    {
        $paid = $this->paid([1800], refunds: 'pending');
        $order = $this->confirmed($paid['payment'], 700);
        $this->work();
        $this->travel(PaymentsSettings::DEFAULT_STUCK_AFTER_SECONDS + 1)->seconds();
        $hooks = DB::table('hook_outbox')->count();
        $jobs = $this->waiting();

        foreach ([['fake-re-rolled-back', $this->ledgerRows->day(0)], [null, null]] as [$reference, $day]) {
            try {
                DB::transaction(function () use ($order, $reference, $day): void {
                    $settled = $this->app->make(RefundWorker::class)->settleByHand($order, $reference, $day);
                    $this->assertInstanceOf(RefundOrder::class, $settled);
                    $this->assertTrue($settled->state->isSettled());

                    throw new \RuntimeException('The operation failed after the refund was settled.');
                });
            } catch (\RuntimeException) {
            }
        }
        $this->assertSame(PaymentReportsRefundState::Pending, $this->fresh($order)->state);
        $this->assertSame(0, $this->stored(Refund::class)->where('reference', $order->public_id)->count());
        $this->assertSame([$hooks, $jobs], [DB::table('hook_outbox')->count(), $this->waiting()]);

        [, $as] = $this->admin();
        $this->reauthentications->given = true;
        $this->callOperationFromRead('POST', $this->handPath($order), ['outcome' => 'notGivenBack'], [...$as, ...$this->key()])->assertStatus(200)
            ->assertJsonPath('state', 'failed')->assertJsonPath('failureReason', PaymentFailureReason::CompanyFault->value);
        $this->callOperationFromRead('POST', $this->handPath($order), ['outcome' => 'givenBack'], [...$as, ...$this->key()])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['companyReference']]]);
        $this->assertSame(0, $this->stored(Refund::class)->where('reference', $order->public_id)->count());
    }

    public function test_a_plugin_with_a_refund_under_way_is_not_switched_off(): void
    {
        $paid = $this->paid([1800], refunds: 'pending');
        $this->payments->savedMethod($this->people->person(), $paid['plugin'], $this->fakeMethod());
        $this->confirmed($paid['payment'], 500);
        $this->work();
        $administration = $this->app->make(PluginAdministration::class);

        $off = DB::transaction(fn (): mixed => $administration->changeState($this->installed($paid['plugin']->name()), PluginState::Off));

        $this->assertInstanceOf(Refusal::class, $off);
        $this->assertStringContainsString('refunds not yet settled', $off->devMessage.' '.$off->message);
    }

    public function test_settling_a_refund_by_hand_is_refused_without_its_tag_and_from_a_stale_one_and_taken_from_the_current_one(): void
    {
        $order = $this->confirmed($this->paid([1800], refunds: 'pending')['payment'], 700);
        $this->work();
        $this->travel(PaymentsSettings::DEFAULT_STUCK_AFTER_SECONDS + 1)->seconds();
        $this->forgetWorkers();
        [, $as] = $this->admin();
        $this->reauthentications->given = true;
        $read = '/api/v1/refundOrders/'.$order->public_id;
        $settle = fn (array $headers): TestResponse => $this->callOperation('POST', $this->handPath($order), ['outcome' => 'givenBack', 'companyReference' => 'fake-re-found-by-hand', 'givenBackOn' => $this->ledgerRows->day(0)], [...$headers, ...$this->key()]);
        $stored = static fn (): array => [(array) DB::table('refund_orders')->where('public_id', $order->public_id)->first(), DB::table('refunds')->count()];
        $before = $stored();

        $this->assertSame([428, 'ifMatchNeeded'], [$settle($as)->getStatusCode(), $settle($as)->json('error.code')]);
        $stale = $this->withTagOf($read, $as);
        DB::transaction(function () use ($order): void {
            $meanwhile = $this->stored(RefundOrder::class)->whereKey($order->id)->firstOrFail();
            $meanwhile->reason = 'Worded again meanwhile.';
            $meanwhile->save();
        });
        $changed = $stored();
        $entries = DB::table('audit_entries')->count();
        $refused = $settle($stale);
        $this->assertSame([412, 'changedSinceRead'], [$refused->getStatusCode(), $refused->json('error.code')]);
        $this->assertSame([$changed, $entries], [$stored(), DB::table('audit_entries')->count()], 'Nothing is written.');
        $this->assertNotSame($before, $changed);

        $taken = $settle($this->withTagOf($read, $as))->assertStatus(200)->assertJsonPath('state', 'succeeded');
        $this->assertSame($this->callOperation('GET', $read, headers: $as)->json('etag'), $taken->json('etag'), 'It answers the order with its new tag.');
    }

    /**
     * The path that settles a refund by hand.
     *
     * @param  RefundOrder  $order  The order.
     */
    private function handPath(RefundOrder $order): string
    {
        return '/api/v1/refundOrders/'.$order->public_id.'/handSettlements';
    }
}
