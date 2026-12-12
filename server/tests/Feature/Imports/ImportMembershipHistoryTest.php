<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\Memberships\MembershipStatuses;
use App\Enums\Imports\ImportLinkEnd;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\ImportType;
use App\Enums\Memberships\MembershipStatus;
use App\Models\Imports\ImportedMembershipRecord;
use App\Models\Imports\ImportLink;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Support\Imports\ImportFields;
use App\Support\Integrations\InstalledPlugin;
use App\Support\System\SystemSettings;
use Illuminate\Support\Facades\DB;

/**
 * A membership's history (docs/design.md MIG-2, MIG-23, R208, and the rulings on a membership's history
 * and automatic renewal): a source that gives the last paid day and no first day of the present term is
 * brought as what the import itself saw, from the day of the run that first brings it, never from the
 * first day the person ever joined, so no paid day before the first run is claimed and no lapse is filled
 * in. A record that gives no first day still ends the membership its person moved away from, on the day
 * before the run. What the source says of each record, the first day joined and automatic renewal
 * included, is kept, placed or not, and acted on by nothing. The records are shaped as the account gives
 * a contact's membership (the check of the account's answers, WA-7): a last paid day and the first day
 * ever joined, which is years before it.
 */
final class ImportMembershipHistoryTest extends ImportsTestCase
{
    public function test_a_last_paid_day_with_no_first_day_is_brought_from_the_day_of_the_first_run_and_never_from_the_day_first_joined(): void
    {
        $source = $this->source();
        $this->mapPlans($source, ['level' => $this->memberships->plan()]);
        $this->held->hold($source->name(), self::personRecord('a1', 'Aspen Sample'), $this->accountRecord('a1:level', 'a1', 'level', $this->day(20)));

        $this->importFrom($source);

        $membership = $this->linkedMembership($source, 'a1:level');
        $this->assertSame([[$this->day(0), $this->day(20)]], $this->spansOf($membership), 'One span, from the day of the run to the last paid day.');
        $this->assertSame(MembershipStatus::Good, $this->getStatusOn($membership, 0));
        $this->assertSame(MembershipStatus::Pending, $this->getStatusOn($membership, -1), 'No paid day before the first run is claimed.');
    }

    public function test_a_last_paid_day_already_passed_is_brought_as_that_one_day_so_its_standing_is_derived(): void
    {
        $source = $this->source();
        $this->mapPlans($source, ['level' => $this->memberships->plan()]);
        $this->held->hold($source->name(), self::personRecord('b1', 'Basil Sample'), $this->accountRecord('b1:level', 'b1', 'level', $this->day(-3)));

        $this->importFrom($source);

        $membership = $this->linkedMembership($source, 'b1:level');
        $this->assertSame([[$this->day(-3), $this->day(-3)]], $this->spansOf($membership));
        $this->assertSame(MembershipStatus::Grace, $this->getStatusOn($membership, 0), 'A record in force whose last paid day has passed is brought as a member, and reads grace.');
    }

    public function test_a_last_paid_day_moved_later_begins_a_span_after_the_last_and_one_moved_earlier_corrects_it(): void
    {
        $source = $this->source();
        $this->mapPlans($source, ['level' => $this->memberships->plan()]);
        $first = $this->day(20);
        $this->held->hold($source->name(), self::personRecord('c1', 'Cress Sample'), $this->accountRecord('c1:level', 'c1', 'level', $first));
        $this->importFrom($source);
        $membership = $this->linkedMembership($source, 'c1:level');
        $firstRun = $this->day(0);

        $this->travel(5)->days();
        $renewed = $this->day(45);
        $this->hold($source, 'c1', 'Cress Sample', $this->accountRecord('c1:level', 'c1', 'level', $renewed));
        $this->importFrom($source);

        $this->assertSame([[$firstRun, $first], [$this->addDays($first, 1), $renewed]], $this->spansOf($membership), 'A renewal begins on the day after the span before it ended.');

        $this->hold($source, 'c1', 'Cress Sample', $this->accountRecord('c1:level', 'c1', 'level', $this->day(10)));
        $this->importFrom($source);

        $memberships = $this->app->make(MembershipRepository::class);
        $reads = array_map(static fn (MembershipPeriod $span): ?string => $memberships->getPaidThrough($span), $this->stored(MembershipPeriod::class)->where('membership_id', $membership->id)->orderBy('id')->get()->all());
        $this->assertSame([$this->day(10), $this->addDays($first, 1)], $reads, 'Moved earlier, every span that reads later is corrected, never below its own first day.');
        $this->assertSame(2, count($this->spansOf($membership)), 'No span is changed or added.');
    }

    public function test_a_last_paid_day_moved_later_after_a_lapse_begins_on_the_day_of_the_run_and_fills_no_lapse_in(): void
    {
        $source = $this->source();
        $this->mapPlans($source, ['level' => $this->memberships->plan()]);
        $this->held->hold($source->name(), self::personRecord('d1', 'Dill Sample'), $this->accountRecord('d1:level', 'd1', 'level', $this->day(-30)));
        $this->importFrom($source);
        $membership = $this->linkedMembership($source, 'd1:level');

        $this->hold($source, 'd1', 'Dill Sample', $this->accountRecord('d1:level', 'd1', 'level', $this->day(30)));
        $this->importFrom($source);

        $this->assertSame([[$this->day(-30), $this->day(-30)], [$this->day(0), $this->day(30)]], $this->spansOf($membership));
        $this->assertSame(MembershipStatus::Lapsed, $this->getStatusOn($membership, -1), 'The days between are not claimed as paid.');
    }

    public function test_a_record_in_force_with_no_last_paid_day_opens_a_membership_with_no_span_that_reads_pending(): void
    {
        $source = $this->source();
        $this->mapPlans($source, ['level' => $this->memberships->plan()]);
        $this->held->hold($source->name(), self::personRecord('e1', 'Endive Sample'), $this->accountRecord('e1:level', 'e1', 'level', null));

        $this->importFrom($source);

        $membership = $this->linkedMembership($source, 'e1:level');
        $this->assertSame([], $this->spansOf($membership));
        $this->assertSame(MembershipStatus::Pending, $this->getStatusOn($membership, 0));
    }

    public function test_a_record_with_no_first_day_ends_the_membership_its_person_moved_away_from_on_the_day_before_the_run(): void
    {
        $source = $this->source();
        $this->mapPlans($source, ['one' => $this->memberships->plan(), 'two' => $this->memberships->plan()]);
        $this->held->hold($source->name(), self::personRecord('f1', 'Fennel Sample'), $this->accountRecord('f1:one', 'f1', 'one', $this->day(20)));
        $this->importFrom($source);
        $old = $this->linkedMembership($source, 'f1:one');

        $this->travel(4)->days();
        $this->hold($source, 'f1', 'Fennel Sample', $this->accountRecord('f1:two', 'f1', 'two', $this->day(30)));
        $run = $this->importFrom($source);

        $memberships = $this->app->make(MembershipRepository::class);
        $span = $this->stored(MembershipPeriod::class)->where('membership_id', $old->id)->sole();
        $this->assertSame($this->day(-1), $memberships->getPaidThrough($span), 'The old membership ends on the day before the run.');
        $this->assertSame(ImportLinkEnd::MovedPlan, $this->linkOf($source, 'f1:one')->end_type);
        $this->assertContains(['memberships', 'f1:one', 'Its holder moved to another plan at the source, so it was ended.'], array_map(static fn (array $line): array => [$line[0], $line[1], $line[2]], $this->differencesOf($run)));
        $this->assertSame([[$this->day(0), $this->day(30)]], $this->spansOf($this->linkedMembership($source, 'f1:two')));
    }

    public function test_what_the_source_says_of_each_record_is_kept_placed_or_not_audited_and_brought_up_to_date(): void
    {
        $source = $this->source();
        $plan = $this->memberships->plan();
        $this->mapPlans($source, ['level' => $plan]);
        $joined = $this->day(-1500);
        $this->held->hold(
            $source->name(),
            self::personRecord('g1', 'Garlic Sample'),
            $this->accountRecord('g1:level', 'g1', 'level', $this->day(20), true, $joined, true),
            self::personRecord('g2', 'Ginger Sample'),
            $this->accountRecord('g2:level', 'g2', 'level', $this->day(-200), false, $this->day(-2000), false),
            $this->accountRecord('g3:other', 'g3', 'other', $this->day(5), true, null, null),
        );
        $audit = (int) DB::table('audit_entries')->max('id');

        $this->importFrom($source);

        $kept = $this->keptOf($source);
        $this->assertSame(['g1:level', 'g2:level', 'g3:other'], array_keys($kept), 'One for each record, placed or not.');
        $this->assertSame(['g1', 'level', $this->day(20), true, $joined, true], $this->getDetails($kept['g1:level']));
        $this->assertSame(['g2', 'level', $this->day(-200), false, $this->day(-2000), false], $this->getDetails($kept['g2:level']), 'A record switched off keeps the first day joined too.');
        $this->assertSame(['g3', 'other', $this->day(5), true, null, null], $this->getDetails($kept['g3:other']), 'A record that is not placed is kept as the source gives it.');
        $this->assertSame(3, DB::table('audit_entries')->where('id', '>', $audit)->where('record_table', 'imported_membership_records')->count(), 'Each is audited.');
        $membership = $this->linkedMembership($source, 'g1:level');
        $this->assertSame([[$this->day(0), $this->day(20)]], $this->spansOf($membership), 'The first day joined is never the first day of a span.');

        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('g1', 'Garlic Sample'), $this->accountRecord('g1:level', 'g1', 'level', $this->day(20), true, $joined, false));
        $audit = (int) DB::table('audit_entries')->max('id');
        $this->importFrom($source);

        $this->assertSame(['g1', 'level', $this->day(20), true, $joined, false], $this->getDetails($this->keptOf($source)['g1:level']), 'A run brings it up to date.');
        $this->assertSame(1, DB::table('audit_entries')->where('id', '>', $audit)->where('record_table', 'imported_membership_records')->count(), 'Only the record that changed is written.');
        $this->assertSame([[$this->day(0), $this->day(20)]], $this->spansOf($membership), 'Automatic renewal moves no date.');
        $this->assertSame([$this->day(-200), false], [$this->keptOf($source)['g2:level']->paid_through, $this->keptOf($source)['g2:level']->in_force], 'A record the source no longer gives is kept as it was.');
    }

    /**
     * A membership as the account gives one: its level, its last paid day and no first day of its span,
     * whether it is switched on, the first day the person ever joined, and whether it renews automatically.
     *
     * @param  string  $externalId  The source's id for the record.
     * @param  string  $personRef  The source's id for its person.
     * @param  string  $planRef  The source's id for its level.
     * @param  ?string  $paidThrough  Its last paid day.
     * @param  bool  $inForce  Whether the source has it switched on.
     * @param  ?string  $memberSince  The first day the person ever joined; null for none, and an empty text for a day years before.
     * @param  ?bool  $renews  Whether it renews automatically.
     */
    private function accountRecord(string $externalId, string $personRef, string $planRef, ?string $paidThrough, bool $inForce = true, ?string $memberSince = '', ?bool $renews = true): ImportedRecord
    {
        return new ImportedRecord(ImportType::Memberships, $externalId, [
            ImportFields::PERSON_REFERENCE => $personRef,
            ImportFields::PLAN_REFERENCE => $planRef,
            ImportFields::PAID_THROUGH => $paidThrough,
            ImportFields::IN_FORCE => $inForce,
            ImportFields::MEMBER_SINCE => $memberSince === '' ? $this->day(-900) : $memberSince,
            ImportFields::RENEWS_AUTOMATICALLY => $renews,
        ]);
    }

    /**
     * Hold a person and one record of their membership for the source, in place of what it held.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $personRef  The source's id for the person.
     * @param  string  $name  Their name.
     * @param  ImportedRecord  $membership  The record of their membership.
     */
    private function hold(InstalledPlugin $source, string $personRef, string $name, ImportedRecord $membership): void
    {
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord($personRef, $name), $membership);
    }

    /**
     * What is kept of each of a source's records of memberships, by the source's id.
     *
     * @param  InstalledPlugin  $source  The source.
     * @return array<string, ImportedMembershipRecord>
     */
    private function keptOf(InstalledPlugin $source): array
    {
        $kept = [];
        foreach ($this->stored(ImportedMembershipRecord::class)->where('plugin_id', $source->recordId)->orderBy('source_reference')->get() as $row) {
            $kept[$row->source_reference] = $row;
        }

        return $kept;
    }

    /**
     * What a kept record holds: its person, its plan, its last paid day, whether it is in force, the first
     * day joined and whether it renews automatically.
     *
     * @param  ImportedMembershipRecord  $row  The kept record.
     * @return list<string|bool|null>
     */
    private function getDetails(ImportedMembershipRecord $row): array
    {
        return [$row->person_reference, $row->plan_reference, $row->paid_through, $row->in_force, $row->member_since, $row->renews_automatically];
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
     * A day some days after another, `Y-m-d`.
     *
     * @param  string  $day  The day.
     * @param  int  $days  How many days on.
     */
    private function addDays(string $day, int $days): string
    {
        return (new \DateTimeImmutable($day))->modify("{$days} days")->format('Y-m-d');
    }

    /**
     * The link of a source's membership record, live or ended.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $externalId  The source's id.
     */
    private function linkOf(InstalledPlugin $source, string $externalId): ImportLink
    {
        return $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Membership->value)->where('source_reference', $externalId)->sole();
    }

    /**
     * The membership a source's membership record is linked to.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $externalId  The source's id.
     */
    private function linkedMembership(InstalledPlugin $source, string $externalId): Membership
    {
        return $this->stored(Membership::class)->whereKey($this->linkOf($source, $externalId)->localId())->sole();
    }

    /**
     * A membership's spans, each as its first day and its last paid day as recorded.
     *
     * @param  Membership  $membership  The membership.
     * @return list<array{0: string, 1: ?string}>
     */
    private function spansOf(Membership $membership): array
    {
        return array_values($this->stored(MembershipPeriod::class)->where('membership_id', $membership->id)->orderBy('id')->get()
            ->map(static fn (MembershipPeriod $span): array => [$span->starts_on, $span->paid_through])->all());
    }
}
