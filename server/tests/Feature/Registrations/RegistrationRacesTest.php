<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PaymentReports;
use App\Enums\Integrations\PaymentDisputeState;
use App\Enums\Integrations\PaymentReportType;
use App\Enums\Purchases\PurchaseState;
use App\Enums\Sessions\ProgramAudience;
use App\Models\Checkouts\Checkout;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Refund;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Ledger\LedgerReader;
use App\Services\Purchases\Purchases;
use App\Services\Registrations\RegistrationNotices;
use App\Services\Sessions\SessionRepository;
use App\Support\Sessions\PricingLevelInput;
use App\Support\Sessions\SeatsTaken;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Payments\ConcurrentPaymentsWork;
use Tests\Support\Registrations\ConcurrentRegistration;
use Tests\Support\Registrations\ConcurrentRegistrationCall;
use Tests\Support\Registrations\ConcurrentSessionCancel;
use Tests\Support\TestClock;

/**
 * Registrations sent together: of two members wanting the last seat one takes it and the other is refused before any
 * invoice, one member registering twice at once holds one registration and is charged once, a member registering with
 * their saved card while a nonmember's purchase of a seat is settled both end with neither waiting on the other, and a
 * canceled session's hook run by two workers at once gives one refund (EVT-4, EVT-6, PAY-16, API-28).
 *
 * Out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class RegistrationRacesTest extends SessionPurchasesTestCase
{
    public function test_two_members_wanting_the_last_seat_at_once_one_gets_it_and_the_other_is_refused_before_any_invoice(): void
    {
        $session = $this->membersClass(seats: 1, price: 2500);
        $first = $this->member();
        $second = $this->member();
        $gate = 'test.gate:registration-'.bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, [
            ConcurrentRegistration::command($first->public_id, $session->public_id, self::CURRENCY, $this->folders->root, $gate),
            ConcurrentRegistration::command($second->public_id, $session->public_id, self::CURRENCY, $this->folders->root, $gate),
        ]);

        $sorted = $responses;
        sort($sorted);
        $this->assertSame(['registered', 'sessionFull'], $sorted);
        $winner = $responses[0] === 'registered' ? $first : $second;
        $loser = $responses[0] === 'registered' ? $second : $first;
        $this->assertSame($winner->id, $this->stored(Registration::class)->where('session_id', $session->id)->sole()->person_id);
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $winner->id)->count());
        $this->assertSame(0, $this->stored(Invoice::class)->where('payer_person_id', $loser->id)->count());
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $loser->id)->count());
    }

    public function test_a_member_registering_twice_at_once_holds_one_registration_and_is_charged_once(): void
    {
        $session = $this->membersClass(seats: 4, price: 2500);
        $member = $this->member();
        $gate = 'test.gate:registrationTwice-'.bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, [
            ConcurrentRegistration::command($member->public_id, $session->public_id, self::CURRENCY, $this->folders->root, $gate),
            ConcurrentRegistration::command($member->public_id, $session->public_id, self::CURRENCY, $this->folders->root, $gate),
        ]);

        $sorted = $responses;
        sort($sorted);
        $this->assertSame(['alreadyRegistered', 'registered'], $sorted);
        $this->assertSame(1, $this->stored(Registration::class)->where('session_id', $session->id)->where('person_id', $member->id)->count());
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $member->id)->count());
    }

    public function test_two_members_with_guests_who_together_pass_the_seats_left_one_is_refused(): void
    {
        $session = $this->programmedSession('Sample open night', [new PricingLevelInput(null, null, null, $this->money(0), $this->money(0), null, null)], 3, ProgramAudience::Everyone, false, [], $this->at(10), guestLimit: 2);
        $first = $this->member();
        $second = $this->member();
        $gate = 'test.gate:guests-'.bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, [
            ConcurrentRegistration::command($first->public_id, $session->public_id, self::CURRENCY, $this->folders->root, $gate, 1),
            ConcurrentRegistration::command($second->public_id, $session->public_id, self::CURRENCY, $this->folders->root, $gate, 1),
        ]);

        $sorted = $responses;
        sort($sorted);
        $this->assertSame(['registered', 'sessionFull'], $sorted);
        $this->assertSame([$session->id => 2], $this->app->make(SeatsTaken::class)->of([$session->id]));
    }

    public function test_a_member_registering_with_their_saved_card_and_a_nonmembers_purchase_settled_at_once_both_end_without_waiting_on_each_other(): void
    {
        $session = $this->openClass(seats: 3);
        $started = $this->buy($session, $this->nonmember())->assertStatus(201);
        $purchaseId = (string) $started->json('purchase.id');
        [$checkoutId] = $this->pay($purchaseId, (string) $started->json('secret'), 'pending');
        $charge = $this->stored(Charge::class)->where('public_id', $this->stored(Checkout::class)->where('public_id', $checkoutId)->sole()->charge_reference)->sole();
        $member = $this->member();
        [, $own] = $this->signedIn(person: $member);
        $path = '/api/v1/people/'.$member->public_id.'/registrations';
        $body = ['sessionId' => $session->public_id, ...$this->shownTotal($session, $member)];
        $headers = $this->withTagOfWritten('POST', $path, $body, [...$own, 'Idempotency-Key' => 'register-'.self::idempotencyKey()]);
        $gate = 'test.gate:registrationAndSettlement-'.bin2hex(random_bytes(4));
        $log = (string) tempnam(sys_get_temp_dir(), 'registrationAndSettlementLog');

        try {
            $responses = $this->runTogether($gate, [
                ConcurrentRegistrationCall::command(['method' => 'POST', 'path' => $path, 'body' => $body, 'headers' => $headers, 'currency' => self::CURRENCY, 'folders' => $this->folders->root, 'queue' => $this->queue, 'gate' => $gate]),
                ConcurrentPaymentsWork::command('carryOutTaken', [$charge->public_id, 'unused-'.$charge->public_id], self::CURRENCY, $this->folders->root, $gate),
            ], $log);
            $written = (string) file_get_contents($log);
        } finally {
            unlink($log);
        }

        $this->assertSame(['201', 'taken 0'], [explode(' ', $responses[0], 2)[0], $responses[1]], 'Both end.');
        $this->assertStringContainsString('Purchase placed', $written, 'The log read is the one the processes wrote.');
        $this->assertStringNotContainsString('A write was run again after the database stopped it', $written, 'The registration is not run again.');
        $this->assertStringNotContainsString('A purchase\'s type failed while placing it', $written, 'The placing is not run again.');
        $this->assertStringNotContainsStringIgnoringCase('deadlock', $written);
        $purchase = $this->purchase($purchaseId);
        $this->assertSame(PurchaseState::Completed, $this->app->make(Purchases::class)->stateOf($purchase));
        $this->assertSame($purchase->buyer_person_id, $this->stored(Registration::class)->where('purchase_id', $purchase->id)->sole()->person_id, 'The purchase\'s registration is made.');
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($this->stored(Invoice::class)->whereKey($purchase->invoice_id)->sole())->owed(), 'The purchase\'s invoice is paid.');
        $this->assertSame([$session->id => 2], $this->app->make(SeatsTaken::class)->of([$session->id]));
        $this->work();
        $this->assertNotNull($this->stored(Registration::class)->where('session_id', $session->id)->where('person_id', $member->id)->sole()->confirmed_at, 'The member holds a registration, paid.');
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $member->id)->count(), 'The member is charged once.');
    }

    public function test_a_canceled_events_hook_run_twice_at_once_gives_one_refund_ordered_by_nobody(): void
    {
        $session = $this->membersClass(seats: 4, price: 2500);
        $member = $this->member();
        $this->registrations->registered($session, $member);
        $this->work();
        $this->assertInstanceOf(Session::class, $this->app->make(SessionRepository::class)->cancel($session, 'The instructor is ill.'));
        $gate = 'test.gate:sessionCancel-'.bin2hex(random_bytes(4));
        $hookId = $this->unknownId()->value;

        $responses = $this->runTogether($gate, [
            ConcurrentSessionCancel::command($hookId, $session->public_id, self::CURRENCY, $this->folders->root, $gate, $this->queue),
            ConcurrentSessionCancel::command($hookId, $session->public_id, self::CURRENCY, $this->folders->root, $gate, $this->queue),
        ]);

        $this->assertSame(['done', 'done'], $responses);
        $order = $this->stored(RefundOrder::class)->where('person_id', $member->id)->sole();
        $this->assertSame([2500, null, null], [$order->amount, $order->ordered_by_person_id, $order->confirmed_by_person_id]);
        $this->work();
        $this->assertSame(1, $this->stored(Refund::class)->where('payment_id', $order->payment_id)->count(), 'One refund on the ledger.');
        $this->assertNotNull($this->stored(Registration::class)->where('session_id', $session->id)->where('person_id', $member->id)->sole()->canceled_at);
    }

    public function test_a_canceled_events_hook_run_twice_at_once_on_a_disputed_registration_cancels_it_once_orders_nothing_and_tells_once(): void
    {
        $session = $this->membersClass(seats: 4, price: 2500);
        $member = $this->member();
        $registration = $this->registrations->registered($session, $member)->registrations[0];
        $this->work();
        $reference = (string) $this->stored(Charge::class)->where('person_id', $member->id)->sole()->provider_reference;
        DB::transaction(function () use ($reference): void {
            $this->app->make(PaymentReports::class)->record($this->plugin, new PaymentReport(PaymentReportType::Dispute, str_replace('fake-ch-', 'fake-dp-', $reference), new \DateTimeImmutable('-1 hour'), chargeProviderReference: $reference, amount: $this->money(2500), disputeStatus: PaymentDisputeState::Opened));
        });
        $this->assertInstanceOf(Session::class, $this->app->make(SessionRepository::class)->cancel($session, 'The instructor is ill.'));
        $gate = 'test.gate:disputedEventCancel-'.bin2hex(random_bytes(4));
        $hookId = $this->unknownId()->value;
        $audited = DB::table('audit_entries')->where('record_public_id', $registration->public_id)->count();

        $responses = $this->runTogether($gate, [
            ConcurrentSessionCancel::command($hookId, $session->public_id, self::CURRENCY, $this->folders->root, $gate, $this->queue),
            ConcurrentSessionCancel::command($hookId, $session->public_id, self::CURRENCY, $this->folders->root, $gate, $this->queue),
        ]);

        $this->assertSame(['done', 'done'], $responses);
        $this->assertNotNull($this->stored(Registration::class)->whereKey($registration->id)->sole()->canceled_at);
        $this->assertSame(1, DB::table('audit_entries')->where('record_public_id', $registration->public_id)->count() - $audited, 'Canceled once.');
        $this->assertSame(0, $this->stored(RefundOrder::class)->where('person_id', $member->id)->count(), 'No refund is ordered.');
        $this->assertSame(1, count(array_filter($this->noticesFor($registration->public_id), static fn (string $key): bool => $key === RegistrationNotices::CANCELED)), 'Told once.');
    }

    /**
     * Run several processes at once, each held at the gate until all are ready, and give what each printed.
     *
     * @param  string  $gate  The session lock each waits at.
     * @param  list<string>  $commands  The `php -r` code of each.
     * @param  ?string  $log  A file the processes write their log to; null for the log the run is given.
     * @return list<string> In the order of the commands.
     */
    private function runTogether(string $gate, array $commands, ?string $log = null): array
    {
        $environment = $log === null ? null : [...getenv(), 'MH_LOG_WRITE' => 'file', 'MH_LOG_FILE' => $log];
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $started = [];
        foreach ($commands as $command) {
            $process = proc_open([PHP_BINARY, '-r', TestClock::carriedInto($command)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3), $environment);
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
