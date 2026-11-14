<?php

declare(strict_types=1);

namespace Tests\Unit\Seams;

use App\Contracts\Billing\BilledThing;
use App\Contracts\Billing\RenewalHold;
use App\Enums\Ledger\InvoiceLineKind;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\SignIn\SinglePurposeLinkKind;
use App\Models\Memberships\Membership;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Memberships\Money;
use App\Support\Seams\DueItemSources;
use App\Support\Seams\RenewalHolds;
use App\Support\Seams\SinglePurposeLinkKinds;
use Tests\Support\Seams\SampleDueItemSource;
use Tests\TestCase;

/**
 * The registries parts add to at boot (docs/design.md PAY-33, SEC-32): the sources of things to bill, the
 * reasons a renewal is held, and who answers for each kind of single-purpose link. Each starts empty, takes
 * one entry of a kind, and answers from what was registered.
 */
final class SeamRegistriesTest extends TestCase
{
    public function test_a_source_of_things_to_bill_a_test_registers_is_asked_and_answers_for_its_biller_alone(): void
    {
        $sources = $this->app->make(DueItemSources::class);
        $source = new SampleDueItemSource;
        $today = now()->toDateString();
        $item = new DueItem(InvoiceLineKind::MembershipTerm, 'sampleMembership', 'A month of membership', new Money(4500, 'USD'), new LineTerm($today, now()->addMonth()->subDay()->toDateString()));
        $source->fallsDue('samplePayer', $today, $item);
        $source->bills('samplePayer', new BilledThing(InvoiceLineKind::MembershipTerm, 'sampleMembership', 'Membership', $item->term, 'In good standing', null, $today));

        $sources->add($source);

        $this->assertSame([$source], $this->app->make(DueItemSources::class)->all());
        $this->assertSame(['samplePayer'], $source->payersDue($today, MembershipBiller::Here));
        $this->assertSame([], $source->payersDue($today, MembershipBiller::ImportSource));
        $this->assertSame([$item], $source->itemsDue('samplePayer', $today, MembershipBiller::Here));
        $this->assertSame($today, $source->billedThings('samplePayer', $today)[0]->nextDueOn);
    }

    public function test_a_source_is_registered_once(): void
    {
        $sources = new DueItemSources;
        $sources->add(new SampleDueItemSource);

        $this->expectException(\LogicException::class);
        $sources->add(new SampleDueItemSource);
    }

    public function test_a_membership_is_held_while_any_registered_reason_holds(): void
    {
        $holds = new RenewalHolds;
        $membership = new Membership;
        $this->assertSame([], $holds->reasonsFor($membership, now()->toDateString()));

        $holds->add(new class implements RenewalHold
        {
            /**
             * Held on every day.
             *
             * @param  Membership  $membership  The membership.
             * @param  string  $onDay  The day.
             */
            #[\Override]
            public function reason(Membership $membership, string $onDay): string
            {
                return 'A sample hold.';
            }
        });

        $this->assertSame(['A sample hold.'], $holds->reasonsFor($membership, now()->toDateString()));
    }

    public function test_a_link_works_only_for_a_record_its_kinds_owner_says_still_stands(): void
    {
        $kinds = $this->app->make(SinglePurposeLinkKinds::class);
        $this->assertFalse($kinds->isOwned(SinglePurposeLinkKind::StopDonation));
        $this->assertFalse($kinds->stands(SinglePurposeLinkKind::StopDonation, 'sampleDonation'), 'A kind nobody owns works for no record.');

        $kinds->own(SinglePurposeLinkKind::StopDonation, static fn (string $recordId): bool => $recordId === 'sampleDonation');

        $this->assertTrue($kinds->isOwned(SinglePurposeLinkKind::StopDonation));
        $this->assertTrue($kinds->stands(SinglePurposeLinkKind::StopDonation, 'sampleDonation'));
        $this->assertFalse($kinds->stands(SinglePurposeLinkKind::StopDonation, 'anotherDonation'));
        $this->assertFalse($kinds->stands(SinglePurposeLinkKind::PayOverdue, 'sampleDonation'));
        $this->expectException(\LogicException::class);
        $kinds->own(SinglePurposeLinkKind::StopDonation, static fn (string $recordId): bool => true);
    }
}
