<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Models\Checkouts\Checkout;
use App\Models\Ledger\Credit;
use App\Models\Ledger\PaymentAllocation;
use App\Models\Purchases\Purchase;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Support\Memberships\Money;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Ledger\ConcurrentCreditSpend;
use Tests\Support\Registrations\ConcurrentPurchaseCheckout;
use Tests\Support\TestClock;

/**
 * A purchase's checkout and the same payer's billing run spending credit at once (docs/design.md PAY-32,
 * PAY-16): the checkout of a member's seat, for what is due once their credit comes off, runs in a process of
 * its own beside one that spends the member's credit on an invoice raised for them, as a billing run does,
 * released together from a gate, so they truly meet. Both take the member's ledger lock, so the credit is
 * spent once: either the checkout holds it and the run spends none, or the run spends it and the checkout is
 * refused `priceChanged`, writing nothing. Whoever wins, the hold is then put to a run of its own: where the
 * run won, a checkout begun afterwards holds what credit is left; either way a later run spends none of what
 * the purchase holds, so the hold is proven whatever the order the race came in. Two purchases of one member
 * whose credit is enough for one, their checkouts begun at once, hold it once: one holds it, and the other is
 * refused `priceChanged`, writing nothing.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class PurchaseCreditRacesTest extends SessionPurchasesTestCase
{
    public function test_a_purchases_checkout_and_the_same_payers_billing_run_spend_the_credit_once(): void
    {
        $session = $this->openClass(nonmember: 4000, member: 2500);
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $this->assertInstanceOf(Credit::class, DB::transaction(fn (): mixed => $this->app->make(Ledger::class)->giveCredit($member, new Money(1000, self::CURRENCY), 'A sample credit.')));
        $started = $this->buy($session, [], $as)->assertStatus(201)->assertJsonPath('purchase.creditApplied.amount', 1000)->assertJsonPath('purchase.amountDue.amount', 1500);
        $purchase = $this->stored(Purchase::class)->where('public_id', (string) $started->json('purchase.id'))->sole();
        $dues = $this->ledgerRows->invoice($member, [800]);
        $gate = 'test.gate:purchaseCreditAgainstRun-'.bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, [
            ConcurrentPurchaseCheckout::command($purchase->public_id, $this->plugin->id->value, 1500, self::CURRENCY, $this->folders->root, $gate),
            ConcurrentCreditSpend::command($dues->public_id, self::CURRENCY, $gate),
        ]);

        $this->assertContains($responses, [['begun', '0'], ['priceChanged', '800']]);
        $held = $this->stored(Purchase::class)->whereKey($purchase->id)->sole()->credit_applied;
        $spent = (int) $this->stored(PaymentAllocation::class)->whereNotNull('credit_id')->whereIn('invoice_line_id', DB::table('invoice_lines')->select('id')->where('invoice_id', $dues->id))->sum('amount');
        $this->assertSame($responses[0] === 'begun' ? [1000, 0] : [0, 800], [$held, $spent], 'The credit is held or spent, once.');
        $this->assertSame($responses[0] === 'begun' ? [1500] : [], $this->stored(Checkout::class)->where('purchase_id', $purchase->id)->pluck('amount')->all(), 'A refused checkout writes nothing.');
        $this->assertSame($responses[0] === 'begun' ? 0 : 200, $this->app->make(LedgerReader::class)->spendableTotal($member));

        // The hold, whoever won: where the run did, a checkout begun now holds what credit is left.
        if ($responses[0] === 'priceChanged') {
            $this->callOperation('POST', '/api/v1/purchases/'.$purchase->public_id.'/checkouts', ['secret' => (string) $started->json('secret'), 'pluginId' => $this->plugin->id->value, 'expectedTotal' => ['amount' => 2300, 'currency' => self::CURRENCY]], [...$as, 'Idempotency-Key' => 'pay-'.$this->unknownId()->value])
                ->assertStatus(201)->assertJsonPath('checkout.amount.amount', 2300);
        }
        $later = $this->ledgerRows->invoice($member, [5000]);
        $this->assertSame(0, DB::transaction(fn (): mixed => $this->app->make(Ledger::class)->spendCredit($later)), 'A later run spends none of what the purchase holds.');
        $this->assertSame($responses[0] === 'begun' ? 1000 : 200, $this->stored(Purchase::class)->whereKey($purchase->id)->sole()->credit_applied);
    }

    public function test_two_purchases_of_one_member_begun_at_once_hold_the_credit_once(): void
    {
        $member = $this->member();
        [, $as] = $this->signedIn(person: $member);
        $this->assertInstanceOf(Credit::class, DB::transaction(fn (): mixed => $this->app->make(Ledger::class)->giveCredit($member, new Money(1000, self::CURRENCY), 'A sample credit.')));
        $purchases = [];
        foreach ([1, 2] as $each) {
            $started = $this->buy($this->openClass(nonmember: 4000, member: 2500), [], $as)->assertStatus(201)->assertJsonPath('purchase.amountDue.amount', 1500);
            $purchases[] = $this->stored(Purchase::class)->where('public_id', (string) $started->json('purchase.id'))->sole();
        }
        $gate = 'test.gate:twoPurchasesCredit-'.bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, array_map(fn (Purchase $purchase): string => ConcurrentPurchaseCheckout::command($purchase->public_id, $this->plugin->id->value, 1500, self::CURRENCY, $this->folders->root, $gate), $purchases));

        $sorted = $responses;
        sort($sorted);
        $this->assertSame(['begun', 'priceChanged'], $sorted, 'One begins, the other is refused.');
        $held = array_map(fn (Purchase $purchase): int => $this->stored(Purchase::class)->whereKey($purchase->id)->sole()->credit_applied, $purchases);
        $this->assertSame(1000, array_sum($held), 'The credit is held once.');
        $this->assertSame(0, $this->app->make(LedgerReader::class)->spendableTotal($member));
        $refused = $purchases[$responses[0] === 'begun' ? 1 : 0];
        $this->assertSame(0, $this->stored(Checkout::class)->where('purchase_id', $refused->id)->count(), 'The refused one writes nothing.');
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
