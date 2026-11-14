<?php

declare(strict_types=1);

namespace Tests\Unit\Seams;

use App\Contracts\Billing\BilledThing;
use App\Contracts\Billing\RenewalHold;
use App\Enums\Ledger\InvoiceLineKind;
use App\Enums\Ledger\RenewalHoldReason;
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
 * one entry of a kind, makes a registered entry only when first asked, and answers from what was
 * registered. Each is made here, so a part that registers in the application's edits nothing of this.
 */
final class SeamRegistriesTest extends TestCase
{
    public function test_a_source_of_things_to_bill_a_test_registers_is_asked_and_answers_for_its_biller_alone(): void
    {
        $sources = new DueItemSources;
        $source = new SampleDueItemSource;
        $today = now()->toDateString();
        $item = new DueItem(InvoiceLineKind::MembershipTerm, 'sampleMembership', 'A month of membership', new Money(4500, 'USD'), new LineTerm($today, now()->addMonth()->subDay()->toDateString()));
        $source->fallsDue('samplePayer', $today, $item);
        $source->bills('samplePayer', new BilledThing(InvoiceLineKind::MembershipTerm, 'sampleMembership', 'Membership', $item->term, 'In good standing', null, $today));

        $made = 0;
        $sources->add('sampleSource', [InvoiceLineKind::MembershipTerm], static function () use ($source, &$made): SampleDueItemSource {
            $made++;

            return $source;
        });
        $this->assertSame(0, $made, 'Nothing is made at registration.');

        $this->assertSame([$source], $sources->all());
        $sources->all();
        $this->assertSame(1, $made, 'A source is made once, when first asked.');
        $this->assertSame([InvoiceLineKind::MembershipTerm], $sources->kinds());
        $this->assertSame(['samplePayer'], $source->payersDue($today, MembershipBiller::Here));
        $this->assertSame([], $source->payersDue($today, MembershipBiller::ImportSource));
        $this->assertSame([$item], $source->itemsDue('samplePayer', $today, MembershipBiller::Here));
        $this->assertSame($today, $source->billedThings('samplePayer', $today)[0]->nextDueOn);
    }

    public function test_a_source_is_registered_once(): void
    {
        $sources = new DueItemSources;
        $sources->add('sampleSource', [InvoiceLineKind::Fee], static fn (): SampleDueItemSource => new SampleDueItemSource);

        $this->expectException(\LogicException::class);
        $sources->add('sampleSource', [InvoiceLineKind::Donation], static fn (): SampleDueItemSource => new SampleDueItemSource);
    }

    public function test_one_sample_source_registers_for_two_billers_under_two_names(): void
    {
        $sources = new DueItemSources;
        $sources->add('sampleHere', [InvoiceLineKind::Fee], static fn (): SampleDueItemSource => new SampleDueItemSource(MembershipBiller::Here));
        $sources->add('sampleImport', [InvoiceLineKind::Donation], static fn (): SampleDueItemSource => new SampleDueItemSource(MembershipBiller::ImportSource));

        $this->assertCount(2, $sources->all());
    }

    public function test_a_second_source_for_a_kind_of_line_is_refused_at_registration(): void
    {
        $sources = new DueItemSources;
        $sources->add('sampleSource', [InvoiceLineKind::MembershipTerm], static fn (): SampleDueItemSource => new SampleDueItemSource);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('answered by sampleSource already');
        $sources->add('anotherSource', [InvoiceLineKind::Fee, InvoiceLineKind::MembershipTerm], static fn (): SampleDueItemSource => new SampleDueItemSource);
    }

    public function test_a_source_that_answers_no_kind_of_line_is_refused(): void
    {
        $this->expectException(\LogicException::class);
        (new DueItemSources)->add('sampleSource', [], static fn (): SampleDueItemSource => new SampleDueItemSource);
    }

    public function test_a_membership_is_held_while_any_registered_reason_holds(): void
    {
        $holds = new RenewalHolds;
        $membership = new Membership;
        $this->assertSame([], $holds->reasonsFor($membership, now()->toDateString()));

        $holds->add(RenewalHoldReason::LegacySubscription, static fn (): RenewalHold => new class implements RenewalHold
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

        $this->assertSame([RenewalHoldReason::LegacySubscription], $holds->reasons());
        $this->assertSame(['A sample hold.'], $holds->reasonsFor($membership, now()->toDateString()));
    }

    public function test_a_hold_is_registered_once_and_made_once(): void
    {
        $holds = new RenewalHolds;
        $made = 0;
        $holds->add(RenewalHoldReason::LegacySubscription, static function () use (&$made): RenewalHold {
            $made++;

            return new class implements RenewalHold
            {
                /**
                 * Never held.
                 *
                 * @param  Membership  $membership  The membership.
                 * @param  string  $onDay  The day.
                 */
                #[\Override]
                public function reason(Membership $membership, string $onDay): null
                {
                    return null;
                }
            };
        });
        $this->assertSame(0, $made);
        $holds->reasonsFor(new Membership, now()->toDateString());
        $holds->reasonsFor(new Membership, now()->toDateString());
        $this->assertSame(1, $made);

        $this->expectException(\LogicException::class);
        $holds->add(RenewalHoldReason::LegacySubscription, static fn (): RenewalHold => throw new \LogicException('Never made.'));
    }

    public function test_a_link_works_only_for_a_record_its_kinds_owner_says_still_stands(): void
    {
        $kinds = new SinglePurposeLinkKinds;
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
