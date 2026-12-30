<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Memberships\MembershipStatuses;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Imports\ImportStepPlace;
use App\Enums\Integrations\ImportType;
use App\Enums\Integrations\PluginReferenceType;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Memberships\PeriodSource;
use App\Models\Imports\ImportLink;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\Memberships\MembershipPeriodCorrection;
use App\Models\People\Person;
use App\Support\Imports\ImportFields;
use App\Support\Imports\UnplacedEntry;
use App\Support\System\SystemSettings;

/**
 * Memberships from a source: a household's records are one membership from the payer's record, and a last paid day
 * moved earlier corrects the span (MIG-2, MIG-3).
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
        $payer = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Person->value)->where('source_reference', 'h1')->sole();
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

        $this->assertSame('This membership\'s household has no membership on its plan from the record of the person who pays for the household.', $this->notPlacedOf($run)[0]->reason);
        $this->assertNull($this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Membership->value)->first());
    }

    public function test_family_plan_records_in_a_household_that_is_not_placed_open_nothing_and_are_listed_with_why(): void
    {
        $source = $this->source();
        $family = $this->memberships->plan(4);
        $this->mapPlans($source, ['bundle' => $family]);
        $this->held->hold(
            $source->name(),
            self::personRecord('n1', 'Nori Member', [ImportFields::HOUSEHOLD_REFERENCE => 'b9']),
            self::personRecord('n2', 'Neve Member', [ImportFields::HOUSEHOLD_REFERENCE => 'b9']),
            self::membershipRecord('n1', 'n1', 'bundle', $this->day(-10), $this->day(20)),
            self::membershipRecord('n2', 'n2', 'bundle', $this->day(-10), $this->day(20)),
        );

        $run = $this->importFrom($source);

        $reasons = [];
        foreach ($this->unplacedOf($run) as $entry) {
            $reasons[$entry->type.':'.$entry->sourceReference] = $entry->reason;
        }
        $this->assertSame('This membership\'s household at the source, b9, is not placed here, so no membership is opened for it until it is.', $reasons['memberships:n1'] ?? null);
        $this->assertSame('This membership\'s household at the source, b9, is not placed here, so no membership is opened for it until it is.', $reasons['memberships:n2'] ?? null);
        $this->assertNull($this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Membership->value)->first(), 'No membership is opened for either.');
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
        $membership = $this->linkedMembership($source->recordId, 'c1');
        $line = $this->entryOf($run, ImportType::Memberships->value, 'c1');
        $this->assertSame([$new->name, PluginReferenceType::Membership, $membership->public_id, $old->name, $this->stored(Person::class)->whereKey($membership->person_id)->sole()->public_id, ImportStepPlace::Here], [$line->name, $line->recordType, $line->record?->id->value, $line->record?->name, $line->person?->id->value, $line->stepAt], 'Its line names the plan at the source, the membership here by the plan it is on, and its holder.');
    }

    public function test_a_last_paid_day_the_source_moves_earlier_is_recorded_as_a_correction_and_a_later_one_as_a_span(): void
    {
        $source = $this->source();
        $plan = $this->memberships->plan();
        $this->mapPlans($source, ['level-1' => $plan]);
        $this->held->hold($source->name(), self::personRecord('r1', 'Rowan Sample'), self::membershipRecord('r1', 'r1', 'level-1', $this->day(-20), $this->day(30)));
        $this->importFrom($source);
        $membership = $this->linkedMembership($source->recordId, 'r1');
        $period = $this->stored(MembershipPeriod::class)->where('membership_id', $membership->id)->sole();
        $this->assertSame(MembershipStatus::Good, $this->getStatusOn($membership, 20));

        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('r1', 'Rowan Sample'), self::membershipRecord('r1', 'r1', 'level-1', $this->day(-20), $this->day(10)));
        $shortened = $this->importFrom($source);

        $this->assertSame(1, $shortened->changedCount);
        $this->assertSame($this->day(30), $this->stored(MembershipPeriod::class)->whereKey($period->id)->sole()->paid_through, 'The span is never changed.');
        $correction = $this->stored(MembershipPeriodCorrection::class)->where('membership_period_id', $period->id)->sole();
        $this->assertSame([$this->day(10), PeriodSource::Import], [$correction->paid_through, $correction->recorded_by]);
        $this->assertNotSame(MembershipStatus::Good, $this->getStatusOn($membership, 20), 'A day after the corrected end is no longer good.');
        $this->assertSame([0, 1], [$this->importFrom($source)->changedCount, $this->stored(MembershipPeriodCorrection::class)->where('membership_period_id', $period->id)->count()], 'The same day again writes nothing.');

        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('r1', 'Rowan Sample'), self::membershipRecord('r1', 'r1', 'level-1', $this->day(-20), $this->day(25)));
        $this->importFrom($source);

        $this->assertSame([$this->day(30), $this->day(25)], $this->stored(MembershipPeriod::class)->where('membership_id', $membership->id)->orderBy('id')->pluck('paid_through')->all(), 'A later day is a span of its own.');
        $this->assertSame(MembershipStatus::Good, $this->getStatusOn($membership, 20));
        $this->assertNotSame(MembershipStatus::Good, $this->getStatusOn($membership, 28));
    }

    /**
     * Where a membership stands at noon, in the organization's time zone, some days from today.
     *
     * @param  Membership  $membership  The membership.
     * @param  int  $days  How many days on.
     */
    private function getStatusOn(Membership $membership, int $days): MembershipStatus
    {
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $this->day($days), new \DateTimeZone($this->settings->text(SystemSettings::ORGANIZATION_TIME_ZONE)));
        $this->assertInstanceOf(\DateTimeImmutable::class, $day);

        return $this->app->make(MembershipStatuses::class)->getMembershipStatusAt($membership, $day->setTime(12, 0));
    }

    /**
     * The membership a source's membership record is linked to.
     *
     * @param  ?int  $pluginId  The source's plugin record.
     * @param  string  $externalId  The source's id.
     */
    private function linkedMembership(?int $pluginId, string $externalId): Membership
    {
        $link = $this->stored(ImportLink::class)->where('plugin_id', $pluginId)->where('type', ImportLinkType::Membership->value)->where('source_reference', $externalId)->sole();

        return $this->stored(Membership::class)->whereKey($link->localId())->sole();
    }

    public function test_a_record_that_does_not_carry_its_last_paid_day_writes_nothing_and_is_listed(): void
    {
        $source = $this->source();
        $plan = $this->memberships->plan();
        $this->mapPlans($source, ['one' => $plan]);
        $this->held->hold($source->name(), self::personRecord('n1', 'Unpaid Sample'), new ImportedRecord(ImportType::Memberships, 'n1:one', [
            ImportFields::PERSON_REFERENCE => 'n1',
            ImportFields::PLAN_REFERENCE => 'one',
            ImportFields::STARTS_ON => $this->day(-10),
        ]));
        $spans = $this->rows('membership_periods');

        $run = $this->importFrom($source);

        $this->assertSame($spans, $this->rows('membership_periods'), 'No span with no end is written for a field the record does not carry.');
        $this->assertEquals([new UnplacedEntry(ImportType::Memberships->value, 'n1:one', 'This membership record carries no last paid day, so nothing of it is written.')], $this->notPlacedOf($run));
        $this->assertSame(['Name the last paid day in the field map', null], $this->stepOf($run, ImportType::Memberships->value, 'n1:one'));
    }
}
