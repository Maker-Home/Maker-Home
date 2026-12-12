<?php

declare(strict_types=1);

namespace Tests\Feature\Checkouts;

use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use App\Support\System\SystemSettings;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Checkouts\ConcurrentCompletion;
use Tests\Support\Pricing\ReleasesProcessesTogether;

/**
 * Two presses that complete at one moment (docs/design.md PAY-2, PAY-24, API-4), each in a process of its
 * own, released together from a gate, so they truly meet: two completions of one checkout, as a double
 * press sends them, order one charge, the checkout's lock holding the second until the first is done;
 * and completions of two checkouts of one invoice, as a pay link pressed twice begins them, order one
 * charge, the payer's lock holding the second, which is then refused as being paid already.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class RepeatedPressRacesTest extends CheckoutsTestCase
{
    use ReleasesProcessesTogether;

    /**
     * The processes the completions are made in read the machine's clock, so the test stands at the
     * machine's time and not in the window of the checkout guard's of its own the base gives it.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(new \DateTimeImmutable);
    }

    public function test_two_completions_of_one_checkout_at_once_order_one_charge(): void
    {
        $plugin = $this->fakePlugin();
        [$payer, $as] = $this->signedIn();
        $invoice = $this->ledgerRows->invoice($payer, [1700]);
        $id = (string) $this->start($invoice, $plugin, $as)->assertStatus(201)->json('checkout.id');

        $responses = $this->completeTogether([$id, $id]);

        $this->assertSame(['pending', 'pending'], $responses, 'The second answers the checkout as it stands.');
        $this->assertSame(1, $this->chargesOf($payer));
        $this->workNow();
        $this->assertSame(1, $this->provider->taken[$this->checkoutOf($id)->charge_reference] ?? 0);
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($invoice)->owed());
    }

    public function test_completions_of_two_checkouts_of_one_invoice_at_once_order_one_charge(): void
    {
        $plugin = $this->fakePlugin();
        [$payer, $as] = $this->signedIn();
        $invoice = $this->ledgerRows->invoice($payer, [2200]);
        $first = (string) $this->start($invoice, $plugin, $as)->assertStatus(201)->json('checkout.id');
        $second = (string) $this->start($invoice, $plugin, $as)->assertStatus(201)->json('checkout.id');

        $responses = $this->completeTogether([$first, $second]);

        sort($responses);
        $this->assertSame(['nothingOwed', 'pending'], $responses);
        $this->assertSame(1, $this->chargesOf($payer));
        $this->workNow();
        $taken = ($this->provider->taken[$this->checkoutOf($first)->charge_reference] ?? 0) + ($this->provider->taken[$this->checkoutOf($second)->charge_reference] ?? 0);
        $this->assertSame(1, $taken, 'The company took money once.');
        $this->assertSame(0, $this->app->make(LedgerReader::class)->view($invoice)->owed());
    }

    /**
     * Complete checkouts in processes of their own, released together, and give what each answered.
     *
     * @param  list<string>  $checkoutIds  The checkout each process completes.
     * @return list<string>
     */
    private function completeTogether(array $checkoutIds): array
    {
        $gate = 'test.gate:checkoutCompletion-'.bin2hex(random_bytes(4));

        return $this->runTogether($gate, array_map(fn (string $id): string => ConcurrentCompletion::command($id, $this->entryOf($id), $this->folders->root, $this->queue, $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY), $gate), $checkoutIds));
    }

    /**
     * How many charges a payer has.
     *
     * @param  Person  $payer  The payer.
     */
    private function chargesOf(Person $payer): int
    {
        return $this->stored(Charge::class)->where('person_id', $payer->id)->count();
    }

    /**
     * Work the jobs the processes queued, at the machine's time they queued them at.
     */
    private function workNow(): void
    {
        $this->travelTo(new \DateTimeImmutable);
        $this->work();
    }
}
