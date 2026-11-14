<?php

declare(strict_types=1);

namespace Tests\Unit\Seams;

use App\Contracts\Billing\RenewalHold;
use App\Contracts\Memberships\TermPlans;
use App\Enums\Ledger\InvoiceLineKind;
use App\Enums\SignIn\SinglePurposeLinkKind;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Services\Seams\PlanOnRecordTermPlans;
use App\Support\Seams\DueItemSources;
use App\Support\Seams\NoGraceExtensions;
use App\Support\Seams\PausedCheckoutGuard;
use App\Support\Seams\RefusingDonationOffers;
use App\Support\Seams\RefusingPriceQuotes;
use App\Support\Seams\RefusingRecoveryCases;
use App\Support\Seams\RefusingSinglePurposeLinks;
use App\Support\Seams\RenewalHolds;
use App\Support\Seams\SinglePurposeLinkKinds;
use App\Support\Seams\WaitingSeams;
use Tests\Support\Seams\FakeCheckoutGuard;
use Tests\Support\Seams\FakeDonationOffers;
use Tests\Support\Seams\FakeGraceExtensions;
use Tests\Support\Seams\FakePriceQuotes;
use Tests\Support\Seams\FakeRecoveryCases;
use Tests\Support\Seams\FakeSinglePurposeLinks;
use Tests\Support\Seams\FakeTermPlans;
use Tests\Support\Seams\SampleDueItemSource;
use Tests\TestCase;

/**
 * What still waits for the part that fulfils it, since a seam is bound before it is fulfilled: each seam
 * still at its default and each registry with nothing in it is named, and `mh seams waiting` fails while
 * any is. Once the tree declares its phase whole, nothing may wait.
 */
final class WaitingSeamsTest extends TestCase
{
    public function test_every_seam_at_its_default_and_every_empty_registry_is_named(): void
    {
        $waiting = new WaitingSeams(new PausedCheckoutGuard, new RefusingSinglePurposeLinks, new RefusingPriceQuotes, new RefusingRecoveryCases, new NoGraceExtensions, new PlanOnRecordTermPlans, new RefusingDonationOffers, new DueItemSources, new RenewalHolds, new SinglePurposeLinkKinds)->waiting();

        $this->assertCount(7 + 2 + count(SinglePurposeLinkKind::cases()), $waiting);
        $this->assertSame('The seam App\Contracts\Payments\CheckoutGuard is still answered by its default, App\Support\Seams\PausedCheckoutGuard.', $waiting[0]);
        $this->assertContains('No source of things to bill is registered, so the schedule bills nothing.', $waiting);
        $this->assertContains('No part owns the kind of link stopDonation, so a link of it works for no record.', $waiting);
    }

    public function test_nothing_waits_once_every_seam_is_bound_and_every_registry_holds_an_entry(): void
    {
        $this->assertSame([], $this->whole()->waiting());
    }

    public function test_a_seam_left_at_its_default_is_named_alone(): void
    {
        $sources = new DueItemSources;
        $sources->add('sampleSource', [InvoiceLineKind::Fee], static fn (): SampleDueItemSource => new SampleDueItemSource);
        $waiting = new WaitingSeams(new FakeCheckoutGuard, new FakeSinglePurposeLinks, new RefusingPriceQuotes, new FakeRecoveryCases, new FakeGraceExtensions, $this->termPlans(), new FakeDonationOffers, $sources, $this->holds(), $this->linkKinds())->waiting();

        $this->assertSame(['The seam App\Contracts\Pricing\PriceQuotes is still answered by its default, App\Support\Seams\RefusingPriceQuotes.'], $waiting);
    }

    public function test_the_command_names_what_waits_and_fails_while_anything_does(): void
    {
        [$exit, $output] = $this->runCommand('mh:seams:waiting');
        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('still answered by its default', $output);

        $this->app->instance(WaitingSeams::class, $this->whole());
        [$exit, $output] = $this->runCommand('mh:seams:waiting');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Every seam is fulfilled and every registry holds an entry.', $output);
    }

    public function test_a_seam_a_part_of_this_tree_fulfils_waits_no_longer(): void
    {
        $waiting = $this->app->make(WaitingSeams::class)->waiting();

        $this->assertNotContains('The seam App\Contracts\Pricing\PriceQuotes is still answered by its default, App\Support\Seams\RefusingPriceQuotes.', $waiting, 'The pricing part fulfils the price quote.');
    }

    public function test_a_tree_that_declares_its_phase_whole_has_nothing_waiting(): void
    {
        $waiting = $this->app->make(WaitingSeams::class)->waiting();
        $whole = (new \ReflectionClassConstant(WaitingSeams::class, 'PHASE_WHOLE'))->getValue() === true;

        if ($whole) {
            $this->assertSame([], $waiting, implode("\n", $waiting));
        } else {
            $this->assertNotSame([], $waiting, 'While the phase is built some seam waits; when none does, the phase can be declared whole.');
        }
    }

    /**
     * A reader of seams every one of which is fulfilled.
     */
    private function whole(): WaitingSeams
    {
        $sources = new DueItemSources;
        $sources->add('sampleSource', [InvoiceLineKind::Fee], static fn (): SampleDueItemSource => new SampleDueItemSource);

        return new WaitingSeams(new FakeCheckoutGuard, new FakeSinglePurposeLinks, new FakePriceQuotes, new FakeRecoveryCases, new FakeGraceExtensions, $this->termPlans(), new FakeDonationOffers, $sources, $this->holds(), $this->linkKinds());
    }

    /**
     * Term plans that are no default.
     */
    private function termPlans(): TermPlans
    {
        return new FakeTermPlans(new readonly class implements TermPlans
        {
            /**
             * Never asked here.
             *
             * @param  Membership  $membership  The membership.
             * @param  string  $termStartsOn  The day.
             */
            #[\Override]
            public function planFor(Membership $membership, string $termStartsOn): Plan
            {
                return new Plan;
            }
        });
    }

    /**
     * Renewal holds with one entry.
     */
    private function holds(): RenewalHolds
    {
        $holds = new RenewalHolds;
        $holds->add('sampleHold', static fn (): RenewalHold => throw new \LogicException('Never made here.'));

        return $holds;
    }

    /**
     * Link kinds each of which has an owner.
     */
    private function linkKinds(): SinglePurposeLinkKinds
    {
        $kinds = new SinglePurposeLinkKinds;
        foreach (SinglePurposeLinkKind::cases() as $kind) {
            $kinds->own($kind, static fn (string $recordId): bool => false);
        }

        return $kinds;
    }
}
