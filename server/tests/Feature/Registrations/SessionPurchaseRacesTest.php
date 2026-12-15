<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PaymentReports;
use App\Contracts\People\GuardianshipRepository;
use App\Contracts\People\SignInAddressRepository;
use App\Contracts\Pricing\PriceQuotes;
use App\Enums\Integrations\PaymentReportType;
use App\Enums\Integrations\PaymentStatus;
use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Enums\Payments\PaymentsChargeState;
use App\Enums\Sessions\WaitlistMode;
use App\Models\Checkouts\Checkout;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\People\SignInAddressChange;
use App\Models\Pricing\DiscountCode;
use App\Models\Purchases\Purchase;
use App\Models\Registrations\Registration;
use App\Models\Registrations\SessionPurchase;
use App\Services\PaymentReports\AutomaticRefunds;
use App\Services\PaymentReports\RefundWorker;
use App\Services\Pricing\DiscountRedemptions;
use App\Services\Pricing\PricingQuotes;
use App\Services\Purchases\PurchasePlacing;
use App\Services\Registrations\Waitlists;
use App\Support\Refusal;
use App\Support\Sessions\WaitlistSettings;
use Database\Fixtures\PricingFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FakeActorContext;
use Tests\Support\Payments\ConcurrentPaymentsWork;
use Tests\Support\Purchases\ShownPurchaseTotal;
use Tests\Support\Registrations\ConcurrentAddressConfirmation;
use Tests\Support\Registrations\ConcurrentCheckoutCompletion;
use Tests\Support\Registrations\ConcurrentFreeCompletion;
use Tests\Support\Registrations\ConcurrentPurchaseCheckout;
use Tests\Support\Registrations\ConcurrentRegistration;
use Tests\Support\Registrations\ConcurrentSessionPurchase;
use Tests\Support\TestClock;

/**
 * Seats bought together (docs/design.md EVT-6, SEC-13): each purchase is opened in a process of its own,
 * released together from a gate, so they truly meet. Of two nonmembers wanting the last seat, the lock on
 * the session's row lets one hold it and the other is refused that the session is full before anything of
 * theirs is made. A late payment settled by hand while another takes the last seat places nothing, so one
 * seat is held, and the late payment is refunded at once.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class SessionPurchaseRacesTest extends SessionPurchasesTestCase
{
    public function test_two_nonmembers_wanting_the_last_seat_at_once_one_holds_it_and_the_other_is_refused(): void
    {
        $session = $this->openClass(seats: 1);
        $gate = 'test.gate:sessionPurchase-'.bin2hex(random_bytes(4));
        $tail = bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, [
            ConcurrentSessionPurchase::command($session->public_id, "first-{$tail}@example.org", '192.0.2.10', self::CURRENCY, $gate),
            ConcurrentSessionPurchase::command($session->public_id, "second-{$tail}@example.org", '192.0.2.11', self::CURRENCY, $gate),
        ]);

        $sorted = $responses;
        sort($sorted);
        $this->assertSame(['sessionFull', 'held'], $sorted);
        $held = $this->stored(SessionPurchase::class)->where('session_id', $session->id)->sole();
        $this->assertSame(1, $this->stored(Purchase::class)->whereKey($held->purchase_id)->sole()->quantity, 'One purchase holds the one seat.');
    }

    public function test_two_nonmembers_wanting_the_last_of_a_level_at_once_one_holds_it_and_the_other_is_refused_with_seats_left(): void
    {
        $session = $this->leveledSession([['Regular', 2000, 3000, null], ['VIP', 2000, 3000, 2500, 1]], seats: 5);
        $vip = $this->levelIds($session)['VIP'];
        $gate = 'test.gate:levelPurchase-'.bin2hex(random_bytes(4));
        $tail = bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, [
            ConcurrentSessionPurchase::command($session->public_id, "first-{$tail}@example.org", '192.0.2.10', self::CURRENCY, $gate, levelId: $vip),
            ConcurrentSessionPurchase::command($session->public_id, "second-{$tail}@example.org", '192.0.2.11', self::CURRENCY, $gate, levelId: $vip),
        ]);

        $sorted = $responses;
        sort($sorted);
        $this->assertSame(['held', 'pricingLevelSoldOut'], $sorted, 'The level\'s number is counted under the event\'s lock, as its seats are.');
        $held = $this->stored(SessionPurchase::class)->where('session_id', $session->id)->sole();
        $this->assertSame(1, DB::table('session_purchase_seats')->where('session_purchase_id', $held->id)->sum('seats'));
    }

    public function test_two_waiting_for_a_level_wanting_its_seat_that_freed_at_once_one_holds_it_and_the_other_is_refused(): void
    {
        $this->settings->set(WaitlistSettings::MODE, WaitlistMode::Everyone->value);
        $session = $this->leveledSession([['Regular', 2000, 3000, null, 3], ['VIP', 2000, 3000, 2500, 1]]);
        $vip = $this->levelIds($session)['VIP'];
        $holding = $this->buy($session, $this->nonmember(['pricingLevelIds' => [$vip]]))->assertStatus(201);
        $tail = bin2hex(random_bytes(4));
        foreach (['first', 'second'] as $who) {
            $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/waitlistEntries', ['email' => "{$who}-{$tail}@example.org", 'pricingLevelId' => $vip], ['Idempotency-Key' => 'join-'.$this->unknownId()->value])->assertStatus(201);
        }
        $this->callOperationFromRead('POST', '/api/v1/purchases/'.$holding->json('purchase.id').'/cancel', ['secret' => (string) $holding->json('secret')])->assertStatus(200);
        $this->app->make(Waitlists::class)->runAll();
        $gate = 'test.gate:levelList-'.bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, [
            ConcurrentSessionPurchase::command($session->public_id, "first-{$tail}@example.org", '192.0.2.10', self::CURRENCY, $gate, levelId: $vip),
            ConcurrentSessionPurchase::command($session->public_id, "second-{$tail}@example.org", '192.0.2.11', self::CURRENCY, $gate, levelId: $vip),
        ]);

        $sorted = $responses;
        sort($sorted);
        $this->assertSame(['held', 'pricingLevelSoldOut'], $sorted, 'The seat that freed in the level goes to one of its list.');
    }

    public function test_a_member_completing_their_own_purchase_while_registering_another_way_ends_with_one_registration(): void
    {
        $session = $this->openClass(seats: 1, nonmember: 0, member: 0);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $started = $this->buy($session, [], $as)->assertStatus(201);
        $id = (string) $started->json('purchase.id');
        $gate = 'test.gate:registerAndComplete-'.bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, [
            ConcurrentRegistration::command($member->public_id, $session->public_id, self::CURRENCY, $this->folders->root, $gate),
            ConcurrentFreeCompletion::command($id, self::CURRENCY, $gate),
        ]);

        $this->assertContains($responses, [['registered', 'purchaseExpired'], ['alreadyRegistered', 'completed']]);
        $this->assertSame(1, $this->stored(Registration::class)->where('session_id', $session->id)->where('person_id', $member->id)->count(), 'One registration.');
        $this->assertSame(0, $this->stored(Invoice::class)->where('payer_person_id', $member->id)->count(), 'Nothing is owed or left as a credit.');
    }

    public function test_two_purchases_for_one_child_completing_their_checkouts_at_once_order_one_charge(): void
    {
        $session = $this->openClass(seats: 4);
        ['guardian' => $first, 'minor' => $child] = $this->people->guardianAndMinor();
        $second = $this->people->withSignIn(40);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(GuardianshipRepository::class)->add($second, $child));
        $checkouts = [];
        foreach ([$first, $second] as $guardian) {
            [, $as] = $this->signedIn(person: $guardian);
            $started = $this->buy($session, ['attends' => false, 'attendeeIds' => [$child->public_id]], $as)->assertStatus(201);
            $begun = $this->callOperation('POST', '/api/v1/purchases/'.$started->json('purchase.id').'/checkouts', ['secret' => (string) $started->json('secret'), 'pluginId' => $this->plugin->id->value, 'expectedTotal' => ShownPurchaseTotal::of($this->app, $started->json('purchase.id'))], [...$as, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value])->assertStatus(201);
            $checkouts[] = (string) $begun->json('checkout.id');
        }
        $gate = 'test.gate:twoCheckouts-'.bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, array_map(fn (string $checkout): string => ConcurrentCheckoutCompletion::command($checkout, self::CURRENCY, $this->folders->root, $gate), $checkouts));

        $sorted = $responses;
        sort($sorted);
        $this->assertSame(['ordered', 'paymentUnderWay'], $sorted);
        $this->assertSame(1, $this->stored(Charge::class)->whereIn('person_id', [$first->id, $second->id])->count(), 'One charge is ordered.');
    }

    public function test_two_presses_that_confirm_one_address_at_once_keep_one_outcome_and_give_the_address_once(): void
    {
        $session = $this->openClass(seats: 4, nonmember: 0, member: 0);
        $started = $this->buy($session, $this->nonmember())->assertStatus(201);
        $id = (string) $started->json('purchase.id');
        $this->callOperationFromRead('POST', '/api/v1/purchases/'.$id.'/complete', ['secret' => (string) $started->json('secret')], ['Idempotency-Key' => 'complete-'.$this->unknownId()->value])->assertStatus(200);
        $purchase = $this->stored(Purchase::class)->where('public_id', $id)->sole();
        $registration = $this->stored(Registration::class)->where('purchase_id', $purchase->id)->sole();
        $gate = 'test.gate:twoPresses-'.bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, [
            ConcurrentAddressConfirmation::command($registration->public_id, self::CURRENCY, $gate),
            ConcurrentAddressConfirmation::command($registration->public_id, self::CURRENCY, $gate),
        ]);

        $this->assertSame(['created', 'created'], $responses, 'Both answer the one outcome.');
        $buyer = $this->stored(Person::class)->whereKey($purchase->buyer_person_id)->sole();
        $this->assertNotNull($this->app->make(SignInAddressRepository::class)->findForPerson($buyer));
        $this->assertSame(1, $this->stored(SignInAddressChange::class)->where('person_id', $buyer->id)->count(), 'The address is given once.');
        $this->assertSame('created', $this->stored(SessionPurchase::class)->where('purchase_id', $purchase->id)->sole()->address_outcome?->value);
    }

    public function test_two_checkouts_of_one_purchase_against_another_purchases_checkout_for_a_codes_last_use_make_one_claim_and_a_refused_call_writes_nothing(): void
    {
        [$code, $held, $shown] = $this->heldWithCode(2);
        [$paying, $other] = $held;
        $gate = 'test.gate:checkoutsForLastUse-'.bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, [
            ConcurrentPurchaseCheckout::command($paying->public_id, $this->plugin->id->value, $shown, self::CURRENCY, $this->folders->root, $gate),
            ConcurrentPurchaseCheckout::command($paying->public_id, $this->plugin->id->value, $shown, self::CURRENCY, $this->folders->root, $gate),
            ConcurrentPurchaseCheckout::command($other->public_id, $this->plugin->id->value, $shown, self::CURRENCY, $this->folders->root, $gate),
        ]);

        $this->assertContains($responses, [['begun', 'begun', 'priceChanged'], ['priceChanged', 'priceChanged', 'begun']]);
        $holder = $responses[0] === 'begun' ? $paying : $other;
        $this->assertSame([$holder->public_id], DB::table('discount_redemptions')->where('discount_code_id', $code->id)->whereNull('released_at')->pluck('order_reference')->all(), 'One claim of the last use.');
        $this->assertSame(1, $this->app->make(DiscountRedemptions::class)->uses([$code])[$code->id]);
        foreach ([$paying, $other] as $purchase) {
            $stood = $this->stored(Purchase::class)->whereKey($purchase->id)->sole();
            $this->assertSame([$code->id, $shown], [$stood->discount_code_id, $stood->total_amount], 'A refused checkout drops nothing.');
            $amounts = $this->stored(Checkout::class)->where('purchase_id', $purchase->id)->pluck('amount')->all();
            $this->assertSame($purchase->is($holder) ? ($purchase->is($paying) ? [$shown, $shown] : [$shown]) : [], $amounts, 'A refused checkout writes nothing, and each begun is for the total shown.');
        }
    }

    public function test_two_purchases_starting_their_checkouts_together_for_a_codes_last_use_one_holds_it_and_the_other_is_refused_with_nothing_written(): void
    {
        [$code, $held, $shown] = $this->heldWithCode(2);
        $gate = 'test.gate:twoForLastUse-'.bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, array_map(fn (Purchase $purchase): string => ConcurrentPurchaseCheckout::command($purchase->public_id, $this->plugin->id->value, $shown, self::CURRENCY, $this->folders->root, $gate), $held));

        $sorted = $responses;
        sort($sorted);
        $this->assertSame(['begun', 'priceChanged'], $sorted);
        $refused = $held[$responses[0] === 'begun' ? 1 : 0];
        $this->assertSame(0, $this->stored(Checkout::class)->where('purchase_id', $refused->id)->count(), 'The refused start writes no checkout.');
        $this->assertSame(0, DB::table('discount_redemptions')->where('order_reference', $refused->public_id)->count(), 'And no claim.');
        $this->assertSame(1, $this->app->make(DiscountRedemptions::class)->uses([$code])[$code->id]);
    }

    /**
     * Nonmembers' purchases of seats, each with a code that has one use left, and the total it gives.
     *
     * @param  int  $count  How many purchases.
     * @return array{0: DiscountCode, 1: list<Purchase>, 2: int}
     */
    private function heldWithCode(int $count): array
    {
        // The price quote of the server, which the processes use too, in place of the base's stand-in.
        $this->swap(PriceQuotes::class, $this->app->make(PricingQuotes::class));
        $session = $this->openClass(seats: 4);
        $code = $this->app->make(PricingFixture::class)->shareCode(usesAllowed: 1);
        $held = [];
        $shown = 0;
        for ($i = 0; $i < $count; $i++) {
            $started = $this->buy($session, $this->nonmember())->assertStatus(201);
            $id = (string) $started->json('purchase.id');
            $shown = (int) $this->callOperationFromRead('PUT', '/api/v1/purchases/'.$id.'/discountCode', ['secret' => (string) $started->json('secret'), 'code' => $code->code])
                ->assertStatus(200)->assertJsonPath('discountCodeApplied', true)->json('price.total.amount');
            $held[] = $this->stored(Purchase::class)->where('public_id', $id)->sole();
        }

        return [$code, $held, $shown];
    }

    public function test_a_late_payment_settled_by_hand_while_another_takes_the_last_seat_leaves_one_seat_and_is_refunded(): void
    {
        $session = $this->openClass(seats: 1);
        $late = $this->buy($session, $this->nonmember())->assertStatus(201);
        $lateId = (string) $late->json('purchase.id');
        [$checkoutId] = $this->pay($lateId, (string) $late->json('secret'), 'neverWorks');
        $charge = $this->stored(Charge::class)->where('public_id', $this->stored(Checkout::class)->where('public_id', $checkoutId)->sole()->charge_reference)->sole();
        $this->assertSame(PaymentsChargeState::Failed, $charge->state);
        $this->travelTo($this->purchase($lateId)->expires_at->addSecond());
        // The company took it after all, and says so; the seat it held is free again.
        $held = $this->provider->charges[$charge->public_id];
        $this->provider->charges[$charge->public_id] = new PaymentCharge($charge->public_id, 'fake-ch-'.$charge->public_id, PaymentStatus::Succeeded, null, $held->amount, now()->toDateTimeImmutable());
        DB::transaction(function () use ($charge): void {
            $this->app->make(PaymentReports::class)->record($this->plugin, new PaymentReport(PaymentReportType::Charge, 'fake-ch-'.$charge->public_id, now()->subMinute()->toDateTimeImmutable(), $charge->public_id, null, PaymentStatus::Succeeded, null));
        });
        $gate = 'test.gate:latePaymentAndLastSeat-'.bin2hex(random_bytes(4));
        $tail = bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, [
            ConcurrentPaymentsWork::command('settleByHand', [$charge->public_id, 'fake-ch-'.$charge->public_id, now()->format('Y-m-d')], self::CURRENCY, $this->folders->root, $gate),
            ConcurrentSessionPurchase::command($session->public_id, "last-seat-{$tail}@example.org", '192.0.2.12', self::CURRENCY, $gate),
        ]);

        $this->assertSame(['succeeded', 'held'], $responses);
        $latePurchase = $this->purchase($lateId);
        $this->assertSame(PurchasePlacing::TIME_RAN_OUT, $latePurchase->unfulfilled_reason, 'The late payment places nothing.');
        $this->assertSame(0, $this->stored(Registration::class)->where('session_id', $session->id)->count(), 'No seat is given past the limit.');
        $holding = $this->stored(SessionPurchase::class)->where('session_id', $session->id)->get()->filter(fn (SessionPurchase $row): bool => $row->purchase_id !== $latePurchase->id);
        $this->assertCount(1, $holding, 'The other purchase holds the one seat.');
        $payment = $this->stored(Payment::class)->where('reference', $charge->public_id)->sole();
        $ordered = $this->stored(RefundOrder::class)->where('payment_id', $payment->id)->sole();
        // Its job went on the other process's queue: the worker carries it out here, as that job would.
        $this->actors->actingAs(FakeActorContext::job('queuedJob:payments'), function () use ($ordered): void {
            $this->app->make(RefundWorker::class)->carryOut($ordered->public_id);
        });
        $order = $this->stored(RefundOrder::class)->whereKey($ordered->id)->sole();
        $this->assertSame([PaymentReportsRefundState::Succeeded, 1, 4000], [$order->state, (int) AutomaticRefunds::isAtOnce($order), $order->amount], 'The late payment is refunded at once.');
    }

    /**
     * Run several processes at once, each held at the gate until all are ready, and give what each printed.
     *
     * @param  string  $gate  The session lock each waits at.
     * @param  list<string>  $commands  The `php -r` code of each.
     * @return list<string> In the order of the commands.
     */
    private function runTogether(string $gate, array $commands): array
    {
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $started = [];
        foreach ($commands as $command) {
            $process = proc_open([PHP_BINARY, '-r', TestClock::carriedInto($command)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
            $this->assertIsResource($process);
            $started[] = [$process, $pipes];
        }
        foreach ($started as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A process did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $responses = [];
        foreach ($started as [$process, $pipes]) {
            $answer = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A process failed: {$answer} {$errors}");
            $this->assertSame('', $errors);
            $responses[] = $answer;
        }

        return $responses;
    }
}
