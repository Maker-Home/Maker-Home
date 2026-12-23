<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\Memberships\MembershipStatuses;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\CredentialType;
use App\Enums\Imports\ImportLinkEnd;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\ImportType;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\MembershipStatus;
use App\Models\Imports\ImportLink;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\People\Person;
use App\Support\Audit\Actor;
use App\Support\Imports\ImportFields;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * Who is a member (MIG-3, MIG-25, and the ruling on who is a member): only a record the
 * source has switched on is a membership in force. One switched off opens nothing and writes no span, and
 * is counted on a line of its own, never listed as not placed. One linked to a membership the source bills
 * ends it at once, so it reads ended and never in grace; switched on again it is placed afresh; a
 * household's membership ends only from its payer's record and only where no other record that leads to
 * it is in force; one this system bills is left and listed. The records here are shaped as the account
 * gives a contact's membership (the check of the account's answers, section 2 and WA-6): a level, a last
 * paid day and no first day of the span, and the switch as a yes or no.
 */
final class ImportSwitchedOffTest extends ImportsTestCase
{
    /** A grace far longer than a day, so a membership that read grace could not be mistaken for ended. */
    private const int GRACE_DAYS = 30;

    public function test_a_member_switched_off_between_two_runs_reads_ended_on_the_day_of_the_second_run_and_never_in_grace(): void
    {
        $source = $this->source();
        $this->mapPlans($source, ['level' => $this->memberships->plan(1, self::GRACE_DAYS)]);
        $paidThrough = $this->day(-2);
        $this->held->hold($source->name(), self::personRecord('a1', 'Alder Sample'), $this->switchRecord('a1:level', 'a1', 'level', $paidThrough, true));
        $this->importFrom($source);
        $membership = $this->linkedMembership($source, 'a1:level');
        $this->assertSame(MembershipStatus::Grace, $this->getStatusNow($membership), 'In force with its last paid day just passed, it reads grace.');

        $this->travel(3)->days();
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('a1', 'Alder Sample'), $this->switchRecord('a1:level', 'a1', 'level', $paidThrough, false));
        $run = $this->importFrom($source);

        $stored = $this->stored(Membership::class)->whereKey($membership->id)->sole();
        $this->assertSame(MembershipStatus::Ended, $this->getStatusNow($stored), 'Switched off, it reads ended on the day of the run, and not in grace.');
        $this->assertSame($paidThrough, $stored->ends_on, 'Its last day is its last paid day, which is earlier than the day before the run.');
        $this->assertSame(ImportLinkEnd::NotInForce, $this->linkOf($source, 'a1:level')->end_type, 'Its link ends as no longer in force.');
        $this->assertSame([], $this->notPlacedOf($run), 'A record switched off is never listed as not placed.');
        $this->assertContains([ImportType::Memberships->value, 'a1:level', 'The source has disabled it, so it was ended.', $this->personOf($source, 'a1')->id], $this->differencesOf($run));
        $this->assertSame(1, $run->changedCount);
        $lines = $this->comparison($run);
        $this->assertContains(['memberships', 0, 0], $lines, 'The memberships counted are the records in force.');
        $this->assertContains(['memberships the source has disabled, against those of them good or in grace here', 1, 0], $lines);

        $again = $this->importFrom($source);

        $this->assertSame([0, 0], [$again->madeCount, $again->changedCount], 'A second run of the same record writes nothing.');
    }

    public function test_a_member_switched_off_with_a_last_paid_day_still_to_come_ends_on_the_day_before_the_run_and_every_later_span_is_corrected(): void
    {
        $source = $this->source();
        $this->mapPlans($source, ['level' => $this->memberships->plan(1, self::GRACE_DAYS)]);
        $this->held->hold($source->name(), self::personRecord('b1', 'Birch Sample'), $this->switchRecord('b1:level', 'b1', 'level', $this->day(40), true));
        $this->importFrom($source);
        $membership = $this->linkedMembership($source, 'b1:level');
        $this->assertSame(MembershipStatus::Good, $this->getStatusNow($membership));

        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('b1', 'Birch Sample'), $this->switchRecord('b1:level', 'b1', 'level', $this->day(40), false));
        $this->importFrom($source);

        $stored = $this->stored(Membership::class)->whereKey($membership->id)->sole();
        $this->assertSame([MembershipStatus::Ended, $this->day(-1)], [$this->getStatusNow($stored), $stored->ends_on]);
        $memberships = $this->app->make(MembershipRepository::class);
        foreach ($this->stored(MembershipPeriod::class)->where('membership_id', $membership->id)->get() as $span) {
            $this->assertLessThanOrEqual(max($this->day(-1), $span->starts_on), $memberships->getPaidThrough($span), 'No span reads later than its last day, below its own first day.');
        }
    }

    public function test_a_record_switched_off_and_never_linked_opens_nothing_and_is_counted_on_its_own_line(): void
    {
        $source = $this->source();
        $plan = $this->memberships->plan(1, self::GRACE_DAYS);
        $this->mapPlans($source, ['level' => $plan]);
        $this->held->hold($source->name(), self::personRecord('c1', 'Cedar Sample'), $this->switchRecord('c1:level', 'c1', 'level', $this->day(5), false), self::personRecord('c2', 'Cobalt Sample'), $this->switchRecord('c2:level', 'c2', 'level', $this->day(5), true));
        $spans = $this->rows('membership_periods');
        $people = $this->rows('people');
        $memberships = $this->rows('memberships');

        $run = $this->importFrom($source);

        $this->assertNull($this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Membership->value)->where('source_reference', 'c1:level')->first(), 'No membership is opened for it.');
        $this->assertSame(0, $this->stored(Membership::class)->where('person_id', $this->personOf($source, 'c1')->id)->count());
        $this->assertSame($spans + 1, $this->rows('membership_periods'), 'Only the record in force writes a span.');
        $this->assertSame([], $this->notPlacedOf($run));
        $this->assertSame([2, 1, 1], [$this->rows('people') - $people, $this->rows('memberships') - $memberships, $run->unchangedCount], 'Two people and one membership are made, and the record switched off is counted as one that changed nothing.');
        $lines = $this->comparison($run);
        $this->assertContains(['memberships', 1, 1], $lines);
        $this->assertContains(["memberships on {$plan->name}", 1, 1], $lines, 'By plan, only the record in force is counted.');
        $this->assertContains(['memberships the source has disabled, against those of them good or in grace here', 1, 0], $lines);
        $this->assertSame([], $this->linesGone($lines), 'A record switched off is read, so nothing is gone.');
    }

    public function test_a_record_switched_on_again_is_placed_afresh_and_the_ended_membership_stays_ended(): void
    {
        $source = $this->source();
        $this->mapPlans($source, ['level' => $this->memberships->plan(1, self::GRACE_DAYS)]);
        $person = self::personRecord('d1', 'Dogwood Sample');
        $this->held->hold($source->name(), $person, $this->switchRecord('d1:level', 'd1', 'level', $this->day(20), true));
        $this->importFrom($source);
        $ended = $this->linkedMembership($source, 'd1:level');
        $this->held->clear($source->name());
        $this->held->hold($source->name(), $person, $this->switchRecord('d1:level', 'd1', 'level', $this->day(20), false));
        $this->importFrom($source);

        $this->held->clear($source->name());
        $this->held->hold($source->name(), $person, $this->switchRecord('d1:level', 'd1', 'level', $this->day(50), true));
        $run = $this->importFrom($source);

        $fresh = $this->linkedMembership($source, 'd1:level');
        $this->assertNotSame($ended->id, $fresh->id, 'It is a new membership.');
        $this->assertSame(1, $run->madeCount);
        $this->assertSame(MembershipStatus::Good, $this->getStatusNow($fresh));
        $this->assertSame([[$this->day(0), $this->day(50)]], $this->spansOf($fresh), 'Its span begins on the day of the run that brings it again.');
        $this->assertSame(MembershipStatus::Ended, $this->getStatusNow($this->stored(Membership::class)->whereKey($ended->id)->sole()), 'The one ended stays ended.');
    }

    public function test_a_households_membership_ends_from_its_payers_record_once_no_record_that_leads_to_it_is_in_force(): void
    {
        $source = $this->source();
        $this->mapPlans($source, ['family' => $this->memberships->plan(4, self::GRACE_DAYS)]);
        $payer = self::personRecord('e1', 'Elm Payer', [ImportFields::HOUSEHOLD_REFERENCE => 'g1', ImportFields::HOUSEHOLD_PAYER => true]);
        $member = self::personRecord('e2', 'Elder Member', [ImportFields::HOUSEHOLD_REFERENCE => 'g1', ImportFields::HOUSEHOLD_PAYER => false]);
        $this->held->hold($source->name(), $payer, $member, $this->switchRecord('e1:family', 'e1', 'family', $this->day(15), true), $this->switchRecord('e2:family', 'e2', 'family', $this->day(15), true));
        $this->importFrom($source);
        $shared = $this->linkedMembership($source, 'e1:family');
        $this->assertSame($shared->id, $this->linkedMembership($source, 'e2:family')->id);

        $this->held->clear($source->name());
        $this->held->hold($source->name(), $payer, $member, $this->switchRecord('e1:family', 'e1', 'family', $this->day(15), false), $this->switchRecord('e2:family', 'e2', 'family', $this->day(15), true));
        $kept = $this->importFrom($source);

        $this->assertSame(MembershipStatus::Good, $this->getStatusNow($this->stored(Membership::class)->whereKey($shared->id)->sole()), 'Another record that leads to it is in force, so nothing is ended.');
        $this->assertNull($this->stored(Membership::class)->whereKey($shared->id)->sole()->ends_on);
        $this->assertContains([ImportType::Memberships->value, 'e1:family', 'The source has disabled it, but another of its records that leads to the same membership is in force, so the import ends nothing.', $this->personOf($source, 'e1')->id], $this->differencesOf($kept));
        $this->assertContains([ImportType::Memberships->value, 'e1:family', 'The source has disabled it, and its status here does not say so.', $this->personOf($source, 'e1')->id], $this->differencesOf($kept), 'The comparison lists it by its person.');
        $this->assertContains(['memberships the source has disabled, against those of them good or in grace here', 1, 1], $this->comparison($kept));

        $this->held->clear($source->name());
        $this->held->hold($source->name(), $payer, $member, $this->switchRecord('e1:family', 'e1', 'family', $this->day(15), true), $this->switchRecord('e2:family', 'e2', 'family', $this->day(15), false));
        $this->importFrom($source);
        $this->assertNull($this->stored(Membership::class)->whereKey($shared->id)->sole()->ends_on, 'A member\'s record never ends the household\'s membership.');

        $this->held->clear($source->name());
        $this->held->hold($source->name(), $payer, $member, $this->switchRecord('e1:family', 'e1', 'family', $this->day(15), false), $this->switchRecord('e2:family', 'e2', 'family', $this->day(15), false));
        $this->importFrom($source);

        $this->assertSame(MembershipStatus::Ended, $this->getStatusNow($this->stored(Membership::class)->whereKey($shared->id)->sole()), 'From its payer\'s record, with no record in force, it ends.');
        $this->assertSame([ImportLinkEnd::NotInForce, ImportLinkEnd::NotInForce], [$this->linkOf($source, 'e1:family')->end_type, $this->linkOf($source, 'e2:family')->end_type], 'Every link that led to it ends.');
    }

    public function test_a_membership_this_system_bills_is_left_and_listed_when_the_source_switches_its_record_off(): void
    {
        $source = $this->source();
        $this->mapPlans($source, ['level' => $this->memberships->plan(1, self::GRACE_DAYS)]);
        $this->held->hold($source->name(), self::personRecord('f1', 'Fir Sample'), $this->switchRecord('f1:level', 'f1', 'level', $this->day(15), true));
        $this->importFrom($source);
        $membership = $this->linkedMembership($source, 'f1:level');
        $this->actors->actingAs(FakeActorContext::person(), fn (): true => DB::transaction(fn (): true => $this->app->make(MembershipRepository::class)->changeBiller($membership, MembershipBiller::Here)));

        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('f1', 'Fir Sample'), $this->switchRecord('f1:level', 'f1', 'level', $this->day(15), false));
        $run = $this->importFrom($source);

        $stored = $this->stored(Membership::class)->whereKey($membership->id)->sole();
        $this->assertSame([null, MembershipStatus::Good], [$stored->ends_on, $this->getStatusNow($stored)]);
        $this->assertTrue($this->linkOf($source, 'f1:level')->isLive());
        $person = $this->personOf($source, 'f1')->id;
        $this->assertContains([ImportType::Memberships->value, 'f1:level', 'The source has disabled it, but this system bills it, so the import leaves it.', $person], $this->differencesOf($run));
        $this->assertContains([ImportType::Memberships->value, 'f1:level', 'The source has disabled it, and its status here does not say so.', $person], $this->differencesOf($run));
        $this->assertContains(['memberships the source has disabled, against those of them good or in grace here', 1, 1], $this->comparison($run));
    }

    public function test_the_import_ends_a_membership_through_the_writer_alone_and_only_one_the_source_bills(): void
    {
        $source = $this->source();
        $this->mapPlans($source, ['level' => $this->memberships->plan(1, self::GRACE_DAYS)]);
        $this->held->hold($source->name(), self::personRecord('h1', 'Hazel Sample'), $this->switchRecord('h1:level', 'h1', 'level', $this->day(15), true));
        $this->importFrom($source);
        $imported = $this->linkedMembership($source, 'h1:level');
        $here = $this->actors->actingAs(FakeActorContext::person(), fn (): Membership => $this->memberships->inGoodStanding());
        $memberships = $this->app->make(MembershipRepository::class);
        $import = new Actor(origin: ActorOrigin::Import, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'import');

        $today = $this->actors->actingAs($import, fn (): mixed => DB::transaction(fn (): mixed => $memberships->endFromImport($imported, $this->day(0))));
        $billedHere = $this->actors->actingAs($import, fn (): mixed => DB::transaction(fn (): mixed => $memberships->endFromImport($here, $this->day(-1))));
        $outbox = $this->rows('hook_outbox');
        $ended = $this->actors->actingAs($import, fn (): mixed => DB::transaction(fn (): mixed => $memberships->endFromImport($imported, $this->day(-1))));
        $later = $this->actors->actingAs($import, fn (): mixed => DB::transaction(fn (): mixed => $memberships->endFromImport($imported, $this->day(-1))));

        $this->assertInstanceOf(Refusal::class, $today);
        $this->assertSame(RefusalCode::InvalidArgument, $today->code, 'The import ends a membership on a day before today.');
        $this->assertInstanceOf(Refusal::class, $billedHere);
        $this->assertSame(RefusalCode::InChargeElsewhere, $billedHere->code);
        $this->assertInstanceOf(Membership::class, $ended);
        $this->assertSame($this->day(-1), $ended->ends_on);
        $this->assertInstanceOf(Membership::class, $later);
        $this->assertSame($outbox, $this->rows('hook_outbox'), 'Nothing is announced.');
        $this->expectException(\LogicException::class);
        $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(fn (): mixed => $memberships->endFromImport($imported, $this->day(-1))));
    }

    /**
     * A membership as the account gives one (the check of the account's answers, WA-6 and WA-7): its
     * level, its last paid day and no first day of its span, whether it is switched on, the first day the
     * person ever joined, and whether it renews automatically.
     *
     * @param  string  $externalId  The source's id for the record.
     * @param  string  $personRef  The source's id for its person.
     * @param  string  $planRef  The source's id for its level.
     * @param  ?string  $paidThrough  Its last paid day.
     * @param  bool  $inForce  Whether the source has it switched on.
     */
    private function switchRecord(string $externalId, string $personRef, string $planRef, ?string $paidThrough, bool $inForce): ImportedRecord
    {
        return new ImportedRecord(ImportType::Memberships, $externalId, [
            ImportFields::PERSON_REFERENCE => $personRef,
            ImportFields::PLAN_REFERENCE => $planRef,
            ImportFields::PAID_THROUGH => $paidThrough,
            ImportFields::IN_FORCE => $inForce,
            ImportFields::MEMBER_SINCE => $this->day(-900),
            ImportFields::RENEWS_AUTOMATICALLY => true,
        ]);
    }

    /**
     * Where a membership stands now.
     *
     * @param  Membership  $membership  The membership.
     */
    private function getStatusNow(Membership $membership): MembershipStatus
    {
        return $this->app->make(MembershipStatuses::class)->getMembershipStatusAt($membership, \DateTimeImmutable::createFromInterface(now()));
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
     * The person a source's record of people is linked to.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $externalId  The source's id.
     */
    private function personOf(InstalledPlugin $source, string $externalId): Person
    {
        $link = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Person->value)->where('source_reference', $externalId)->sole();

        return $this->stored(Person::class)->whereKey($link->localId())->sole();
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

    /**
     * The lines of a comparison about records here the source no longer gives that count any.
     *
     * @param  list<array{0: string, 1: int, 2: int}>  $lines  The lines.
     * @return list<array{0: string, 1: int, 2: int}>
     */
    private function linesGone(array $lines): array
    {
        return array_values(array_filter($lines, static fn (array $line): bool => str_contains($line[0], 'no longer gives') && $line[2] > 0));
    }
}
