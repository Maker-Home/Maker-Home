<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PaymentReports;
use App\Enums\Events\EventAudience;
use App\Enums\Integrations\PaymentDisputeState;
use App\Enums\Integrations\PaymentReportType;
use App\Models\Events\Event;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Refund;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Models\Registrations\Registration;
use App\Services\Events\EventBook;
use App\Services\Registrations\RegistrationNotices;
use App\Support\Events\EventInput;
use App\Support\Events\MeetingInput;
use App\Support\Events\SeatsTaken;
use Database\Fixtures\EventFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Registrations\ConcurrentEventCancel;
use Tests\Support\Registrations\ConcurrentRegistration;
use Tests\Support\TestClock;

/**
 * Registrations sent together (docs/design.md EVT-6, PAY-16; proposal N2 of the plan): each runs in a
 * process of its own, released together from a gate, so they truly meet. Of two members wanting the last
 * seat, the lock on the event's row lets one take it and order its charge, and the other is refused that
 * the event is full before any invoice of theirs is raised; one member registering twice at once holds one
 * registration and is charged once; a canceled event's hook run by two workers at once, with no person
 * behind the cancel, gives one refund, ordered by nobody, and one refund on the ledger; and on a disputed
 * registration it cancels it once, orders nothing and tells its person once.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class RegistrationRacesTest extends RegistrationsTestCase
{
    public function test_two_members_wanting_the_last_seat_at_once_one_gets_it_and_the_other_is_refused_before_any_invoice(): void
    {
        $event = $this->membersClass(seats: 1, price: 2500);
        $first = $this->member();
        $second = $this->member();
        $gate = 'test.gate:registration-'.bin2hex(random_bytes(4));

        $answers = $this->runTogether($gate, [
            ConcurrentRegistration::command($first->public_id, $event->public_id, self::CURRENCY, $this->waiver->public_id, $this->folders->root, $gate),
            ConcurrentRegistration::command($second->public_id, $event->public_id, self::CURRENCY, $this->waiver->public_id, $this->folders->root, $gate),
        ]);

        $sorted = $answers;
        sort($sorted);
        $this->assertSame(['eventFull', 'registered'], $sorted);
        $winner = $answers[0] === 'registered' ? $first : $second;
        $loser = $answers[0] === 'registered' ? $second : $first;
        $this->assertSame($winner->id, $this->stored(Registration::class)->where('event_id', $event->id)->sole()->person_id);
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $winner->id)->count());
        $this->assertSame(0, $this->stored(Invoice::class)->where('payer_person_id', $loser->id)->count());
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $loser->id)->count());
    }

    public function test_a_member_registering_twice_at_once_holds_one_registration_and_is_charged_once(): void
    {
        $event = $this->membersClass(seats: 4, price: 2500);
        $member = $this->member();
        $gate = 'test.gate:registrationTwice-'.bin2hex(random_bytes(4));

        $answers = $this->runTogether($gate, [
            ConcurrentRegistration::command($member->public_id, $event->public_id, self::CURRENCY, $this->waiver->public_id, $this->folders->root, $gate),
            ConcurrentRegistration::command($member->public_id, $event->public_id, self::CURRENCY, $this->waiver->public_id, $this->folders->root, $gate),
        ]);

        $sorted = $answers;
        sort($sorted);
        $this->assertSame(['alreadyRegistered', 'registered'], $sorted);
        $this->assertSame(1, $this->stored(Registration::class)->where('event_id', $event->id)->where('person_id', $member->id)->count());
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $member->id)->count());
    }

    public function test_two_members_with_guests_who_together_pass_the_seats_left_one_is_refused(): void
    {
        $book = $this->app->make(EventBook::class);
        $start = $this->at(10);
        $event = $book->create(new EventInput(
            sent: ['title', 'categoryIds', 'whoCanCome', 'seats', 'prices.member', 'prices.nonmember', 'agreementsAsked', 'guestLimit'],
            title: 'Sample open night', categoryIds: [$this->category->id], audience: EventAudience::Everyone, seats: 3,
            memberPrice: $this->money(0), nonmemberPrice: $this->money(0), agreementsAsked: false, ageLines: [], guestLimit: 2,
        ), null, EventFixture::area($this->ground->area()), [new MeetingInput(null, $start, $start->modify('+2 hours'))]);
        $this->assertInstanceOf(Event::class, $event);
        $this->assertInstanceOf(Event::class, $book->publish($event));
        $first = $this->member();
        $second = $this->member();
        $gate = 'test.gate:guests-'.bin2hex(random_bytes(4));

        $answers = $this->runTogether($gate, [
            ConcurrentRegistration::command($first->public_id, $event->public_id, self::CURRENCY, $this->waiver->public_id, $this->folders->root, $gate, 1),
            ConcurrentRegistration::command($second->public_id, $event->public_id, self::CURRENCY, $this->waiver->public_id, $this->folders->root, $gate, 1),
        ]);

        $sorted = $answers;
        sort($sorted);
        $this->assertSame(['eventFull', 'registered'], $sorted);
        $this->assertSame([$event->id => 2], $this->app->make(SeatsTaken::class)->of([$event->id]));
    }

    public function test_a_canceled_events_hook_run_twice_at_once_gives_one_refund_ordered_by_nobody(): void
    {
        $event = $this->membersClass(seats: 4, price: 2500);
        $member = $this->member();
        $this->registrations->registered($event, $member);
        $this->work();
        $this->assertInstanceOf(Event::class, $this->app->make(EventBook::class)->cancel($event, 'The instructor is ill.'));
        $gate = 'test.gate:eventCancel-'.bin2hex(random_bytes(4));
        $hookId = $this->unknownId()->value;

        $answers = $this->runTogether($gate, [
            ConcurrentEventCancel::command($hookId, $event->public_id, self::CURRENCY, $this->waiver->public_id, $this->folders->root, $gate, $this->queue),
            ConcurrentEventCancel::command($hookId, $event->public_id, self::CURRENCY, $this->waiver->public_id, $this->folders->root, $gate, $this->queue),
        ]);

        $this->assertSame(['done', 'done'], $answers);
        $order = $this->stored(RefundOrder::class)->where('person_id', $member->id)->sole();
        $this->assertSame([2500, null, null], [$order->amount, $order->ordered_by_person_id, $order->confirmed_by_person_id]);
        $this->work();
        $this->assertSame(1, $this->stored(Refund::class)->where('payment_id', $order->payment_id)->count(), 'One refund on the ledger.');
        $this->assertNotNull($this->stored(Registration::class)->where('event_id', $event->id)->where('person_id', $member->id)->sole()->canceled_at);
    }

    public function test_a_canceled_events_hook_run_twice_at_once_on_a_disputed_registration_cancels_it_once_orders_nothing_and_tells_once(): void
    {
        $event = $this->membersClass(seats: 4, price: 2500);
        $member = $this->member();
        $registration = $this->registrations->registered($event, $member)->registrations[0];
        $this->work();
        $reference = (string) $this->stored(Charge::class)->where('person_id', $member->id)->sole()->company_reference;
        DB::transaction(function () use ($reference): void {
            $this->app->make(PaymentReports::class)->record($this->plugin, new PaymentReport(PaymentReportType::Dispute, str_replace('fake-ch-', 'fake-dp-', $reference), new \DateTimeImmutable('-1 hour'), chargeCompanyReference: $reference, amount: $this->money(2500), disputeStatus: PaymentDisputeState::Opened));
        });
        $this->assertInstanceOf(Event::class, $this->app->make(EventBook::class)->cancel($event, 'The instructor is ill.'));
        $gate = 'test.gate:disputedEventCancel-'.bin2hex(random_bytes(4));
        $hookId = $this->unknownId()->value;
        $audited = DB::table('audit_entries')->where('record_public_id', $registration->public_id)->count();

        $answers = $this->runTogether($gate, [
            ConcurrentEventCancel::command($hookId, $event->public_id, self::CURRENCY, $this->waiver->public_id, $this->folders->root, $gate, $this->queue),
            ConcurrentEventCancel::command($hookId, $event->public_id, self::CURRENCY, $this->waiver->public_id, $this->folders->root, $gate, $this->queue),
        ]);

        $this->assertSame(['done', 'done'], $answers);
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
        $answers = [];
        foreach ($started as [$process, $pipes]) {
            $answer = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A process failed: {$answer} {$errors}");
            $this->assertSame('', $errors);
            $answers[] = $answer;
        }

        return $answers;
    }
}
