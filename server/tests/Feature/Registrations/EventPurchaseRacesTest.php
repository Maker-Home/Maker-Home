<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\People\Guardianships;
use App\Models\Ledger\Invoice;
use App\Models\Payments\Charge;
use App\Models\Purchases\Purchase;
use App\Models\Registrations\EventPurchase;
use App\Models\Registrations\Registration;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Registrations\ConcurrentCheckoutCompletion;
use Tests\Support\Registrations\ConcurrentEventPurchase;
use Tests\Support\Registrations\ConcurrentFreeCompletion;
use Tests\Support\Registrations\ConcurrentRegistration;

/**
 * Seats bought together (docs/design.md EVT-6, SEC-13): each purchase is opened in a process of its own,
 * released together from a gate, so they truly meet. Of two nonmembers wanting the last seat, the lock on
 * the event's row lets one hold it and the other is refused that the event is full before anything of
 * theirs is made.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class EventPurchaseRacesTest extends EventPurchasesTestCase
{
    public function test_two_nonmembers_wanting_the_last_seat_at_once_one_holds_it_and_the_other_is_refused(): void
    {
        $event = $this->openClass(seats: 1);
        $gate = 'test.gate:eventPurchase-'.bin2hex(random_bytes(4));
        $tail = bin2hex(random_bytes(4));

        $answers = $this->runTogether($gate, [
            ConcurrentEventPurchase::command($event->public_id, "first-{$tail}@example.org", '192.0.2.10', self::CURRENCY, $gate),
            ConcurrentEventPurchase::command($event->public_id, "second-{$tail}@example.org", '192.0.2.11', self::CURRENCY, $gate),
        ]);

        $sorted = $answers;
        sort($sorted);
        $this->assertSame(['eventFull', 'held'], $sorted);
        $held = $this->stored(EventPurchase::class)->where('event_id', $event->id)->sole();
        $this->assertSame(1, $this->stored(Purchase::class)->whereKey($held->purchase_id)->sole()->quantity, 'One purchase holds the one seat.');
    }

    public function test_a_member_completing_their_own_purchase_while_registering_another_way_ends_with_one_registration(): void
    {
        $event = $this->openClass(seats: 1, nonmember: 0, member: 0);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $started = $this->buy($event, [], $as)->assertStatus(201);
        $id = (string) $started->json('purchase.id');
        $gate = 'test.gate:registerAndComplete-'.bin2hex(random_bytes(4));

        $answers = $this->runTogether($gate, [
            ConcurrentRegistration::command($member->public_id, $event->public_id, self::CURRENCY, $this->waiver->key, $this->folders->root, $gate),
            ConcurrentFreeCompletion::command($id, self::CURRENCY, $gate),
        ]);

        $this->assertContains($answers, [['registered', 'purchaseExpired'], ['alreadyRegistered', 'completed']]);
        $this->assertSame(1, $this->stored(Registration::class)->where('event_id', $event->id)->where('person_id', $member->id)->count(), 'One registration.');
        $this->assertSame(0, $this->stored(Invoice::class)->where('payer_person_id', $member->id)->count(), 'Nothing is owed or left as a credit.');
    }

    public function test_two_purchases_for_one_child_completing_their_checkouts_at_once_order_one_charge(): void
    {
        $event = $this->openClass(seats: 4);
        ['guardian' => $first, 'minor' => $child] = $this->people->guardianAndMinor();
        $second = $this->people->withSignIn(40);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Guardianships::class)->add($second, $child));
        $checkouts = [];
        foreach ([$first, $second] as $guardian) {
            [, $as] = $this->signedIn(person: $guardian);
            $started = $this->buy($event, ['attends' => false, 'childIds' => [$child->public_id]], $as)->assertStatus(201);
            $begun = $this->callOperation('POST', '/api/v1/purchases/'.$started->json('purchase.id').'/checkouts', ['secret' => (string) $started->json('secret'), 'pluginId' => $this->plugin->id->value], [...$as, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value])->assertStatus(201);
            $checkouts[] = (string) $begun->json('checkout.id');
        }
        $gate = 'test.gate:twoCheckouts-'.bin2hex(random_bytes(4));

        $answers = $this->runTogether($gate, array_map(fn (string $checkout): string => ConcurrentCheckoutCompletion::command($checkout, self::CURRENCY, $this->folders->root, $gate), $checkouts));

        $sorted = $answers;
        sort($sorted);
        $this->assertSame(['ordered', 'paymentUnderWay'], $sorted);
        $this->assertSame(1, $this->stored(Charge::class)->whereIn('person_id', [$first->id, $second->id])->count(), 'One charge is ordered.');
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
            $process = proc_open([PHP_BINARY, '-r', $command], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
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
