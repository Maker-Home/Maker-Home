<?php

declare(strict_types=1);

namespace Tests\Feature\Purchases;

use App\Enums\Purchases\PurchaseState;
use App\Models\Ledger\Payment;
use App\Models\Payments\Charge;
use App\Services\Purchases\Purchases;
use App\Support\System\SystemSettings;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Checkouts\ConcurrentCompletion;
use Tests\Support\Pricing\ReleasesProcessesTogether;

/**
 * Completions of two checkouts of one purchase at one moment, as a buyer whose first start never answered
 * begins a second and presses Pay on both (docs/design.md PAY-2, API-4): each completes in a process of
 * its own, released together from a gate, so they truly meet. The purchase's lock holds the second until
 * the first has ordered its charge, and the second is then refused as a payment under way: one charge,
 * one payment, placed once.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class PurchaseRepeatedPressRacesTest extends PurchasesTestCase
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

    public function test_completions_of_two_checkouts_of_one_purchase_at_once_order_one_charge(): void
    {
        $started = $this->purchases->made([1900]);
        $ids = [(string) $this->startCheckout($started)->assertStatus(201)->json('checkout.id'), (string) $this->startCheckout($started)->assertStatus(201)->json('checkout.id')];
        $gate = 'test.gate:purchaseCompletion-'.bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, array_map(fn (string $id): string => ConcurrentCompletion::command($id, $this->entryOf($id), $this->folders->root, $this->queue, $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY), $gate), $ids));

        sort($responses);
        $this->assertSame(['paymentUnderWay', 'pending'], $responses);
        $references = array_map(fn (string $id): string => $this->checkoutOf($id)->charge_reference, $ids);
        $this->assertSame(1, $this->stored(Charge::class)->whereIn('public_id', $references)->count());
        $this->workNow();
        $this->assertSame(1, array_sum(array_map(fn (string $reference): int => $this->provider->taken[$reference] ?? 0, $references)), 'The company took money once.');
        $this->assertSame(1, $this->stored(Payment::class)->whereIn('reference', $references)->count());
        $this->assertSame(PurchaseState::Completed, $this->app->make(Purchases::class)->stateOf($this->stand($started)));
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
