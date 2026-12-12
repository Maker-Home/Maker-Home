<?php

declare(strict_types=1);

namespace Tests\Unit\Stubs;

use App\Contracts\Billing\BilledThing;
use App\Contracts\Billing\RenewalHold;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\RenewalHoldReason;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\Memberships\Membership;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Memberships\Money;
use App\Support\Stubs\DueItemSources;
use App\Support\Stubs\RenewalHolds;
use App\Support\Stubs\SinglePurposeLinkTypes;
use Tests\Support\Stubs\SampleDueItemSource;
use Tests\TestCase;

/**
 * The registries parts add to at boot (docs/design.md PAY-33, SEC-32): the sources of things to bill, the
 * reasons a renewal is held, and who answers for each type of single-purpose link. Each starts empty, takes
 * one entry of a type, makes a registered entry only when first asked, and answers from what was
 * registered. Each is made here, so a part that registers in the application's edits nothing of this.
 */
final class StubRegistriesTest extends TestCase
{
    public function test_a_source_of_things_to_bill_a_test_registers_is_asked_and_answers_for_its_biller_alone(): void
    {
        $sources = new DueItemSources;
        $source = new SampleDueItemSource;
        $today = now()->toDateString();
        $item = new DueItem(InvoiceLineType::MembershipTerm, 'sampleMembership', 'A month of membership', new Money(4500, 'USD'), new LineTerm($today, now()->addMonth()->subDay()->toDateString()));
        $source->fallsDue('samplePayer', $today, $item);
        $source->bills('samplePayer', new BilledThing(InvoiceLineType::MembershipTerm, 'sampleMembership', 'Membership', $item->term, 'In good standing', null, $today, $today));

        $made = 0;
        $sources->add('sampleSource', [InvoiceLineType::MembershipTerm], static function () use ($source, &$made): SampleDueItemSource {
            $made++;

            return $source;
        });
        $this->assertSame(0, $made, 'Nothing is made at registration.');

        $this->assertSame([$source], $sources->all());
        $sources->all();
        $this->assertSame(1, $made, 'A source is made once, when first asked.');
        $this->assertSame([InvoiceLineType::MembershipTerm], $sources->types());
        $this->assertSame(['samplePayer'], $source->listPayersDue($today, MembershipBiller::Here));
        $this->assertSame([], $source->listPayersDue($today, MembershipBiller::ImportSource));
        $this->assertSame(['samplePayer' => [$today => [$item]]], $source->listItemsDueByPayer(['samplePayer' => [$today]], MembershipBiller::Here));
        $this->assertSame($today, $source->listBilledThingsByPayer(['samplePayer'], $today)['samplePayer'][0]->nextDueDate);
    }

    public function test_a_source_is_registered_once(): void
    {
        $sources = new DueItemSources;
        $sources->add('sampleSource', [InvoiceLineType::Fee], static fn (): SampleDueItemSource => new SampleDueItemSource);

        $this->expectException(\LogicException::class);
        $sources->add('sampleSource', [InvoiceLineType::Donation], static fn (): SampleDueItemSource => new SampleDueItemSource);
    }

    public function test_one_sample_source_registers_for_two_billers_under_two_names(): void
    {
        $sources = new DueItemSources;
        $sources->add('sampleHere', [InvoiceLineType::Fee], static fn (): SampleDueItemSource => new SampleDueItemSource(MembershipBiller::Here));
        $sources->add('sampleImport', [InvoiceLineType::Donation], static fn (): SampleDueItemSource => new SampleDueItemSource(MembershipBiller::ImportSource));

        $this->assertCount(2, $sources->all());
    }

    public function test_a_second_source_for_a_type_of_line_is_refused_at_registration(): void
    {
        $sources = new DueItemSources;
        $sources->add('sampleSource', [InvoiceLineType::MembershipTerm], static fn (): SampleDueItemSource => new SampleDueItemSource);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('answered by sampleSource already');
        $sources->add('anotherSource', [InvoiceLineType::Fee, InvoiceLineType::MembershipTerm], static fn (): SampleDueItemSource => new SampleDueItemSource);
    }

    public function test_a_source_that_answers_no_type_of_line_is_refused(): void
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
             * @param  list<array{membership: Membership, onDay: string}>  $asked  Each membership and its day.
             * @return array<int, string>
             */
            #[\Override]
            public function getReasons(array $asked): array
            {
                return array_map(static fn (array $one): string => 'A sample hold.', $asked);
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
                 * @param  list<array{membership: Membership, onDay: string}>  $asked  Each membership and its day.
                 * @return array<int, string>
                 */
                #[\Override]
                public function getReasons(array $asked): array
                {
                    return [];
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

    public function test_a_link_works_only_for_a_record_its_types_owner_says_still_stands(): void
    {
        $types = new SinglePurposeLinkTypes;
        $this->assertFalse($types->isOwned(SinglePurposeLinkType::WaitlistEntry));
        $this->assertFalse($types->stands(SinglePurposeLinkType::WaitlistEntry, 'sampleEntry'), 'A type nobody owns works for no record.');

        $types->own(SinglePurposeLinkType::WaitlistEntry, static fn (string $recordId): bool => $recordId === 'sampleEntry');

        $this->assertTrue($types->isOwned(SinglePurposeLinkType::WaitlistEntry));
        $this->assertTrue($types->stands(SinglePurposeLinkType::WaitlistEntry, 'sampleEntry'));
        $this->assertFalse($types->stands(SinglePurposeLinkType::WaitlistEntry, 'anotherEntry'));
        $this->assertFalse($types->stands(SinglePurposeLinkType::PayOverdue, 'sampleEntry'));
        $this->expectException(\LogicException::class);
        $types->own(SinglePurposeLinkType::WaitlistEntry, static fn (string $recordId): bool => true);
    }
}
