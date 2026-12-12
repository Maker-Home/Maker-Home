<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\People\HouseholdRepository;
use App\Enums\Imports\ImportLinkType;
use App\Models\Imports\ImportLink;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\People\Household;
use App\Models\People\HouseholdMember;
use App\Models\People\Person;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportTally;
use App\Support\Imports\UnplacedEntry;
use App\Support\Integrations\InstalledPlugin;

/**
 * A group of people paid for together at the source is a household here, kept as the source keeps it
 * (docs/design.md MIG-2, D194, R87): a person who joins it joins the household, one who leaves it leaves
 * the household with their place closed on its last day, a change of who pays at the source changes the
 * payer here and whose record the household's membership is read from, and a group with nobody to pay
 * for it, or two, is listed as not placed with nothing changed.
 */
final class ImportBundlesTest extends ImportsTestCase
{
    private HouseholdRepository $households;

    private string $mail;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->households = $this->app->make(HouseholdRepository::class);
        $this->mail = $this->tail();
    }

    public function test_a_person_who_leaves_the_group_leaves_the_household_and_their_place_is_closed_not_deleted(): void
    {
        $source = $this->source();
        $this->hold($source, ['p1' => ['b1', true], 'p2' => ['b1', false], 'p3' => ['b1', false]]);
        $this->importFrom($source);
        $household = $this->households->findForPerson($this->person($source, 'p1'));
        $this->assertNotNull($household);
        $this->assertCount(3, $this->households->getPeople($household));

        $this->hold($source, ['p1' => ['b1', true], 'p2' => ['b1', false], 'p3' => [null, false]]);
        $run = $this->importFrom($source);

        $leaver = $this->person($source, 'p3');
        $this->assertNull($this->households->findForPerson($leaver), 'They are in no household now.');
        $place = $this->stored(HouseholdMember::class)->where('person_id', $leaver->id)->where('household_id', $household->id)->sole();
        $this->assertSame($this->day(0), $place->last_day, 'Their place is kept, closed with its last day.');
        $this->assertCount(2, $this->households->getPeople($household));
        $this->assertSame(1, $run->changedCount, 'The household is changed, and nobody else.');
        $this->assertSame([], $this->notPlacedOf($run));
        $this->assertSame([[ImportTally::HOUSEHOLD_TYPE, 'b1', 'It was changed here to follow the source.', null]], $this->differencesOf($run), 'A household the run changed is listed for an admin to look at.');
    }

    public function test_a_change_of_who_pays_at_the_source_changes_the_payer_and_whose_record_the_membership_is_read_from(): void
    {
        $source = $this->source();
        $family = $this->memberships->plan(4);
        $this->mapPlans($source, ['bundle' => $family]);
        $this->hold($source, ['p1' => ['b1', true], 'p2' => ['b1', false]], [
            self::membershipRecord('p1', 'p1', 'bundle', $this->day(-30), $this->day(10)),
            self::membershipRecord('p2', 'p2', 'bundle', $this->day(-30), $this->day(10)),
        ]);
        $this->importFrom($source);
        $shared = $this->membershipOf($source, 'p1');

        $this->hold($source, ['p1' => ['b1', false], 'p2' => ['b1', true]], [
            self::membershipRecord('p1', 'p1', 'bundle', $this->day(-30), $this->day(10)),
            self::membershipRecord('p2', 'p2', 'bundle', $this->day(-30), $this->day(40)),
        ]);
        $this->importFrom($source);

        $household = $this->households->findForPerson($this->person($source, 'p1'));
        $this->assertNotNull($household);
        $this->assertSame($this->person($source, 'p2')->id, $this->households->getPayer($household)->id);
        $this->assertSame($shared->id, $this->membershipOf($source, 'p2')->id, 'The household keeps its one membership.');
        $ends = $this->stored(MembershipPeriod::class)->where('membership_id', $shared->id)->orderBy('id')->pluck('paid_through')->all();
        $this->assertSame([$this->day(10), $this->day(40)], $ends, 'Its days now come from the new payer\'s record.');
    }

    public function test_a_payer_who_moves_to_another_group_moves_once_the_group_they_leave_has_its_new_payer(): void
    {
        $source = $this->source();
        $this->hold($source, ['p1' => ['b1', true], 'p2' => ['b1', false], 'p3' => ['b2', true]]);
        $this->importFrom($source);
        $first = $this->households->findForPerson($this->person($source, 'p1'));
        $second = $this->households->findForPerson($this->person($source, 'p3'));
        $this->assertNotNull($first);
        $this->assertNotNull($second);

        // The second group comes first in the source's order, so the move must wait for the first group's new payer.
        $this->hold($source, ['p3' => ['b2', true], 'p1' => ['b2', false], 'p2' => ['b1', true]]);
        $run = $this->importFrom($source);

        $this->assertSame($second->id, $this->households->findForPerson($this->person($source, 'p1'))?->id);
        $this->assertSame($first->id, $this->households->findForPerson($this->person($source, 'p2'))?->id);
        $this->assertSame($this->person($source, 'p2')->id, $this->households->getPayer($first->refresh())->id);
        $this->assertSame([], $this->notPlacedOf($run));
        $this->assertSame([0, 2], [$run->refusedCount, $run->changedCount], 'Both households are changed and nothing is refused.');
    }

    public function test_a_group_with_nobody_or_two_to_pay_for_it_is_listed_as_not_placed_and_nothing_about_it_changes(): void
    {
        $source = $this->source();
        $this->hold($source, ['p1' => ['b1', true], 'p2' => ['b1', false]]);
        $this->importFrom($source);
        $household = $this->households->findForPerson($this->person($source, 'p1'));
        $this->assertNotNull($household);

        $this->hold($source, ['p1' => ['b1', true], 'p2' => ['b1', true], 'p3' => ['b1', false]]);
        $two = $this->importFrom($source);
        $this->hold($source, ['p1' => ['b1', false], 'p2' => ['b1', false], 'p4' => ['b2', false]]);
        $none = $this->importFrom($source);

        $this->assertEquals([new UnplacedEntry(ImportTally::HOUSEHOLD_TYPE, 'b1', '2 of its people are named as its payer.')], $this->notPlacedOf($two));
        $this->assertEquals([
            new UnplacedEntry(ImportTally::HOUSEHOLD_TYPE, 'b1', 'Nobody in it is named as its payer.'),
            new UnplacedEntry(ImportTally::HOUSEHOLD_TYPE, 'b2', 'Nobody in it is named as its payer.'),
        ], $this->notPlacedOf($none));
        $this->assertSame($this->person($source, 'p1')->id, $this->households->getPayer($household)->id);
        $this->assertCount(2, $this->households->getPeople($household), 'Nobody joined it.');
        $this->assertNull($this->households->findForPerson($this->person($source, 'p4')), 'No household is made for a group with nobody to pay.');
    }

    public function test_a_group_the_source_no_longer_names_is_left_by_everyone_and_closed_so_its_payer_can_join_another(): void
    {
        $source = $this->source();
        $this->hold($source, ['p1' => ['b1', true], 'p2' => ['b1', false]]);
        $this->importFrom($source);
        $household = $this->households->findForPerson($this->person($source, 'p1'));
        $this->assertNotNull($household);

        $this->hold($source, ['p1' => [null, false], 'p2' => [null, false]]);
        $run = $this->importFrom($source);

        $this->assertNull($this->households->findForPerson($this->person($source, 'p2')));
        $this->assertNull($this->households->findForPerson($this->person($source, 'p1')), 'Its payer leaves it last, and it is closed.');
        $place = $this->stored(HouseholdMember::class)->where('person_id', $this->person($source, 'p1')->id)->where('household_id', $household->id)->sole();
        $this->assertSame($this->day(0), $place->last_day, 'The payer\'s place is kept, closed with its last day.');
        $this->assertSame([], $this->notPlacedOf($run));
        $this->assertSame(1, $run->changedCount);

        $this->hold($source, ['p1' => ['b2', false], 'p3' => ['b2', true]]);
        $next = $this->importFrom($source);

        $this->assertSame($this->households->findForPerson($this->person($source, 'p3'))?->id, $this->households->findForPerson($this->person($source, 'p1'))?->id, 'Its payer is free to join the next group.');
        $this->assertSame([], $this->notPlacedOf($next));
        $this->assertSame(0, $next->refusedCount);
    }

    public function test_a_step_still_waiting_in_the_last_round_is_refused_beside_what_the_first_round_kept(): void
    {
        $source = $this->source();
        $this->hold($source, ['a1' => ['ga', true], 'a2' => ['ga', false], 'b1' => ['gb', true], 'b2' => ['gb', false], 'c1' => ['gc', true], 'c2' => ['gc', false]]);
        $this->importFrom($source);
        $first = $this->households->findForPerson($this->person($source, 'a1'));
        $second = $this->households->findForPerson($this->person($source, 'b1'));
        $third = $this->households->findForPerson($this->person($source, 'c1'));
        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertNotNull($third);

        // b1, who pays for the second group, moves to the first, and c2, still in the third, is to pay for the second; n1 is new to the first.
        $this->hold($source, ['a1' => ['ga', true], 'a2' => ['ga', false], 'b1' => ['ga', false], 'n1' => ['ga', false], 'b2' => ['gb', false], 'c2' => ['gb', true], 'c1' => ['gc', true]]);
        $run = $this->importFrom($source);

        $this->assertSame([1, 3, 6, 1], [$run->madeCount, $run->changedCount, $run->unchangedCount, $run->refusedCount], 'The newcomer made; the three households changed; the first counted refused as well, for its step refused.');
        $this->assertSame([
            [ImportTally::HOUSEHOLD_TYPE, 'ga', 'That person is already paid for in another household.', null],
            [ImportTally::HOUSEHOLD_TYPE, 'ga', 'It was changed here to follow the source.', null],
            [ImportTally::HOUSEHOLD_TYPE, 'gb', 'It was changed here to follow the source.', null],
            [ImportTally::HOUSEHOLD_TYPE, 'gc', 'It was changed here to follow the source.', null],
        ], $this->differencesOf($run), 'The step refused is listed beside the change the first round kept.');
        $this->assertSame($first->id, $this->households->findForPerson($this->person($source, 'n1'))?->id, 'The newcomer the first round added is kept.');
        $this->assertNull($this->households->findForPerson($this->person($source, 'b1')), 'The payer moving left the second group once it had its new payer, and could not join the first in the same run.');
        $this->assertSame([$second->id, $this->person($source, 'c2')->id], [$this->households->findForPerson($this->person($source, 'c2'))?->id, $this->stored(Household::class)->whereKey($second->id)->sole()->payer_person_id]);
        $this->assertSame($third->id, $this->households->findForPerson($this->person($source, 'c1'))?->id);

        $next = $this->importFrom($source);

        $this->assertSame($first->id, $this->households->findForPerson($this->person($source, 'b1'))?->id, 'The next run makes the step that was refused.');
        $this->assertSame([1, 0], [$next->changedCount, $next->refusedCount], 'Only the first household changes, and nothing is refused.');
        $this->assertSame([[ImportTally::HOUSEHOLD_TYPE, 'ga', 'It was changed here to follow the source.', null]], $this->differencesOf($next));
    }

    /**
     * Hold the source's people, each in the group named or none, and some memberships, in place of what
     * it held before.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  array<string, array{0: ?string, 1: bool}>  $people  Each person's group and whether they pay for it, by the source's id.
     * @param  list<ImportedRecord>  $memberships  The memberships.
     */
    private function hold(InstalledPlugin $source, array $people, array $memberships = []): void
    {
        $this->held->clear($source->name());
        $records = [];
        foreach ($people as $id => [$group, $pays]) {
            $records[] = self::personRecord($id, "Sample {$id}", [
                ImportFields::EMAIL => "{$id}-{$this->mail}@example.org",
                ImportFields::HOUSEHOLD_REFERENCE => $group,
                ImportFields::HOUSEHOLD_PAYER => $pays,
            ]);
        }
        $this->held->hold($source->name(), ...$records, ...$memberships);
    }

    /**
     * The person a source's record is linked to.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $externalId  The source's id.
     */
    private function person(InstalledPlugin $source, string $externalId): Person
    {
        return $this->stored(Person::class)->whereKey($this->link($source, ImportLinkType::Person, $externalId)->localId())->sole();
    }

    /**
     * The membership a source's membership record is linked to.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $externalId  The source's id.
     */
    private function membershipOf(InstalledPlugin $source, string $externalId): Membership
    {
        return $this->stored(Membership::class)->whereKey($this->link($source, ImportLinkType::Membership, $externalId)->localId())->sole();
    }

    /**
     * A source's link of a type.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  ImportLinkType  $type  The type.
     * @param  string  $externalId  The source's id.
     */
    private function link(InstalledPlugin $source, ImportLinkType $type, string $externalId): ImportLink
    {
        return $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', $type->value)->where('source_reference', $externalId)->sole();
    }
}
