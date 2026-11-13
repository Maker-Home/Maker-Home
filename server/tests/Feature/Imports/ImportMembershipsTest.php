<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Enums\Imports\ImportLinkKind;
use App\Models\Imports\ImportLink;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Support\Imports\ImportFields;

/**
 * Memberships from a source (docs/design.md MIG-2, MIG-3, R87): on a plan here that covers a household,
 * the records of every member of the household are one membership, opened from and brought up to date
 * from the record of the person who pays; and the comparison by plan shows a plan changed at the source.
 */
final class ImportMembershipsTest extends ImportsTestCase
{
    public function test_two_members_of_one_household_on_a_family_plan_share_one_membership(): void
    {
        $source = $this->source();
        $family = $this->memberships->plan(4);
        $this->mapPlans($source, ['bundle' => $family]);
        $tail = $this->tail();
        $this->held->hold(
            $source->name(),
            self::personRecord('h2', 'Hazel Member', [ImportFields::EMAIL => "hazel-{$tail}@example.org", ImportFields::HOUSEHOLD_REFERENCE => 'b1']),
            self::personRecord('h1', 'Holly Payer', [ImportFields::EMAIL => "holly-{$tail}@example.org", ImportFields::HOUSEHOLD_REFERENCE => 'b1', ImportFields::HOUSEHOLD_PAYER => true]),
            self::membershipRecord('h2', 'h2', 'bundle', $this->day(-40), $this->day(-1), 'grace'),
            self::membershipRecord('h1', 'h1', 'bundle', $this->day(-10), $this->day(20), 'good'),
        );

        $run = $this->importFrom($source);

        $shared = $this->linkedMembership($source->recordId, 'h1');
        $this->assertSame($shared->id, $this->linkedMembership($source->recordId, 'h2')->id, 'The member\'s record is linked to the household\'s one membership.');
        $payer = $this->stored(ImportLink::class)->where('provider_id', $source->recordId)->where('kind', ImportLinkKind::Person->value)->where('source_reference', 'h1')->sole();
        $this->assertSame($payer->localId(), $shared->person_id, 'It is opened from the payer\'s record.');
        $this->assertNotNull($shared->household_id);
        $this->assertSame(1, $this->stored(Membership::class)->where('household_id', $shared->household_id)->count(), 'No second membership is opened.');
        $spans = $this->stored(MembershipPeriod::class)->where('membership_id', $shared->id)->get();
        $this->assertSame([[$this->day(-10), $this->day(20)]], $spans->map(static fn (MembershipPeriod $span): array => [$span->starts_on, $span->paid_through])->all(), 'Its days come from the payer\'s record alone.');
        $this->assertSame(0, $run->unplacedCount);
        $this->assertContains(['memberships', 2, 2], $this->comparison($run));

        $again = $this->importFrom($source);

        $this->assertSame([0, 0, 0], [$again->madeCount, $again->changedCount, $again->unplacedCount], 'A second run writes nothing, from either record.');
        $this->assertSame(1, $this->stored(MembershipPeriod::class)->where('membership_id', $shared->id)->count());
    }

    public function test_a_members_record_whose_payer_is_not_placed_is_listed_with_why(): void
    {
        $source = $this->source();
        $family = $this->memberships->plan(4);
        $this->mapPlans($source, ['bundle' => $family]);
        $this->held->hold(
            $source->name(),
            self::personRecord('k1', 'Kale Payer', [ImportFields::HOUSEHOLD_REFERENCE => 'b2', ImportFields::HOUSEHOLD_PAYER => true]),
            self::personRecord('k2', 'Kelp Member', [ImportFields::HOUSEHOLD_REFERENCE => 'b2']),
            self::membershipRecord('k2', 'k2', 'bundle', $this->day(-10), $this->day(20)),
        );

        $run = $this->importFrom($source);

        $this->assertSame('Its household has no membership on this plan from the record of the person who pays for it.', $this->unplacedOf($run)[0]->reason);
        $this->assertNull($this->stored(ImportLink::class)->where('provider_id', $source->recordId)->where('kind', ImportLinkKind::Membership->value)->first());
    }

    public function test_a_plan_changed_at_the_source_shows_as_a_difference_on_both_plans(): void
    {
        $source = $this->source();
        $old = $this->memberships->plan();
        $new = $this->memberships->plan();
        $this->mapPlans($source, ['level-1' => $old, 'level-2' => $new]);
        $this->held->hold($source->name(), self::personRecord('c1', 'Clover Sample'), self::membershipRecord('c1', 'c1', 'level-1', $this->day(-5), $this->day(25)));
        $this->importFrom($source);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('c1', 'Clover Sample'), self::membershipRecord('c1', 'c1', 'level-2', $this->day(-5), $this->day(25)));

        $run = $this->importFrom($source);

        $lines = $this->comparison($run);
        $this->assertContains(["memberships on {$new->name}", 1, 0], $lines);
        $this->assertContains(["memberships on {$old->name}", 0, 1], $lines);
    }

    /**
     * The membership a source's membership record is linked to.
     *
     * @param  ?int  $providerId  The source's provider record.
     * @param  string  $outsideId  The source's id.
     */
    private function linkedMembership(?int $providerId, string $outsideId): Membership
    {
        $link = $this->stored(ImportLink::class)->where('provider_id', $providerId)->where('kind', ImportLinkKind::Membership->value)->where('source_reference', $outsideId)->sole();

        return $this->stored(Membership::class)->whereKey($link->localId())->sole();
    }
}
