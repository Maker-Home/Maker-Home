<?php

declare(strict_types=1);

namespace Tests\Unit\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Imports\ImportOutcome;
use App\Enums\Imports\ImportRunState;
use App\Enums\Integrations\ImportType;
use App\Enums\Memberships\MembershipStatus;
use App\Support\Imports\ImportedMembership;
use App\Support\Imports\ImportedPerson;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportTally;
use PHPUnit\Framework\TestCase;

/**
 * How the import reads a source's people and memberships by its own field names, and what a run keeps of what
 * it did (MIG-2, MIG-3).
 */
final class ImportedRecordsTest extends TestCase
{
    public function test_a_person_is_read_with_what_the_source_gives_and_numbers_taken_as_their_digits(): void
    {
        $born = self::day(-12000);
        $person = ImportedPerson::from(new ImportedRecord(ImportType::People, '17', [
            ImportFields::NAME => '  Slate Sample ',
            ImportFields::EMAIL => 'sam@example.org',
            ImportFields::PHONE => '',
            ImportFields::DATE_OF_BIRTH => $born,
            ImportFields::HOUSEHOLD_REFERENCE => 8,
            ImportFields::HOUSEHOLD_PAYER => true,
        ]));

        $this->assertInstanceOf(ImportedPerson::class, $person);
        $this->assertSame(['17', 'Slate Sample', 'sam@example.org', null, $born, '8', true], [$person->externalId, $person->name, $person->email, $person->phone, $person->dateOfBirth, $person->householdReference, $person->paysForHousehold]);
        $this->assertFalse(ImportedPerson::from(new ImportedRecord(ImportType::People, '18', [ImportFields::NAME => 'Teal', ImportFields::HOUSEHOLD_PAYER => 'yes']))->paysForHousehold ?? true, 'Only a yes pays.');
    }

    public function test_a_record_that_cannot_be_a_person_says_why(): void
    {
        $this->assertSame('They have no name at the source, so their record is not brought.', ImportedPerson::from(new ImportedRecord(ImportType::People, '1', [ImportFields::NAME => ' '])));
        $this->assertSame('Their day of birth at the source is not a day, so their record is not brought.', ImportedPerson::from(new ImportedRecord(ImportType::People, '1', [ImportFields::NAME => 'Ash', ImportFields::DATE_OF_BIRTH => 'the thirtieth'])));
        $this->assertSame('Their email address at the source is not an email address, so their record is not brought.', ImportedPerson::from(new ImportedRecord(ImportType::People, '1', [ImportFields::NAME => 'Ash', ImportFields::EMAIL => 'not an address'])));
    }

    public function test_a_membership_is_read_and_a_standing_it_does_not_know_is_none(): void
    {
        $starts = self::day(-30);
        $membership = ImportedMembership::from(new ImportedRecord(ImportType::Memberships, 'm', [
            ImportFields::PERSON_REFERENCE => 17,
            ImportFields::PLAN_REFERENCE => 'gold',
            ImportFields::STARTS_ON => $starts,
            ImportFields::PAID_THROUGH => null,
            ImportFields::STATUS => 'grace',
        ]));
        $unknown = ImportedMembership::from(new ImportedRecord(ImportType::Memberships, 'n', [ImportFields::PERSON_REFERENCE => '1', ImportFields::PLAN_REFERENCE => 'p', ImportFields::STATUS => 'Active']));

        $this->assertInstanceOf(ImportedMembership::class, $membership);
        $this->assertSame(['17', 'gold', $starts, null, MembershipStatus::Grace], [$membership->personReference, $membership->planReference, $membership->startsOn, $membership->paidThrough, $membership->status]);
        $this->assertInstanceOf(ImportedMembership::class, $unknown);
        $this->assertNull($unknown->status);
    }

    public function test_a_membership_with_a_last_paid_day_and_no_first_day_is_read_with_what_the_source_says_of_it(): void
    {
        $through = self::day(20);
        $since = self::day(-2000);
        $membership = ImportedMembership::from(new ImportedRecord(ImportType::Memberships, 'm', [
            ImportFields::PERSON_REFERENCE => '1',
            ImportFields::PLAN_REFERENCE => 'p',
            ImportFields::PAID_THROUGH => $through,
            ImportFields::IN_FORCE => false,
            ImportFields::MEMBER_SINCE => $since,
            ImportFields::RENEWS_AUTOMATICALLY => true,
        ]));
        $plain = ImportedMembership::from(new ImportedRecord(ImportType::Memberships, 'n', [ImportFields::PERSON_REFERENCE => '1', ImportFields::PLAN_REFERENCE => 'p', ImportFields::IN_FORCE => null, ImportFields::RENEWS_AUTOMATICALLY => 'Automatic']));

        $this->assertInstanceOf(ImportedMembership::class, $membership);
        $this->assertSame([null, $through, false, $since, true], [$membership->startsOn, $membership->paidThrough, $membership->inForce, $membership->memberSince, $membership->renewsAutomatically]);
        $this->assertInstanceOf(ImportedMembership::class, $plain);
        $this->assertSame([true, null, null], [$plain->inForce, $plain->memberSince, $plain->renewsAutomatically], 'A record that says nothing of being in force is in force, and a renewal that is no yes or no says nothing.');
    }

    public function test_a_tally_counts_the_records_switched_off_apart(): void
    {
        $tally = new ImportTally;
        $tally->switchedOff('a');
        $tally->switchedOff('a');
        $tally->membership('a', 3, 9, null, 'p', false);
        $tally->membership('b', 3, null, MembershipStatus::Good, 'q');

        $this->assertSame(['a'], $tally->switchedOffReferences());
        $this->assertSame([false, true], array_map(static fn (array $one): bool => $one['inForce'], $tally->memberships()));
    }

    public function test_a_record_that_cannot_be_a_membership_says_why(): void
    {
        $cases = [
            [[ImportFields::PLAN_REFERENCE => 'p'], 'This membership does not name its person and its plan, so it is not brought.'],
            [[ImportFields::PERSON_REFERENCE => '1', ImportFields::PLAN_REFERENCE => 'p', ImportFields::STARTS_ON => 'soon'], 'One of this membership\'s days is not a day, so it is not brought.'],
            [[ImportFields::PERSON_REFERENCE => '1', ImportFields::PLAN_REFERENCE => 'p', ImportFields::MEMBER_SINCE => 'long ago'], 'One of this membership\'s days is not a day, so it is not brought.'],
            [[ImportFields::PERSON_REFERENCE => '1', ImportFields::PLAN_REFERENCE => 'p', ImportFields::IN_FORCE => 'Active'], 'This membership does not say yes or no to whether it is in force, so it is not brought.'],
            [[ImportFields::PERSON_REFERENCE => '1', ImportFields::PLAN_REFERENCE => 'p', ImportFields::IN_FORCE => 1], 'This membership does not say yes or no to whether it is in force, so it is not brought.'],
            [[ImportFields::PERSON_REFERENCE => '1', ImportFields::PLAN_REFERENCE => 'p', ImportFields::STARTS_ON => self::day(1), ImportFields::PAID_THROUGH => self::day(0)], 'This membership\'s last paid day is before its first, so it is not brought.'],
        ];

        foreach ($cases as [$fields, $why]) {
            $this->assertSame($why, ImportedMembership::from(new ImportedRecord(ImportType::Memberships, 'm', $fields)));
        }
    }

    public function test_a_tally_counts_each_outcome_lists_what_was_not_placed_and_keeps_households_in_order(): void
    {
        $tally = new ImportTally;
        $tally->count(ImportOutcome::Made);
        $tally->count(ImportOutcome::Made);
        $tally->count(ImportOutcome::Refused);
        $tally->unplaced('people', 'x', 'Why.');
        $tally->household('h', 'a', 1, true);
        $tally->household('h', 'b', 2, false);
        $tally->read(ImportType::People, 'a');

        $this->assertSame([2, 0, 0, 1, 1], array_map($tally->counted(...), [ImportOutcome::Made, ImportOutcome::Changed, ImportOutcome::Unchanged, ImportOutcome::Unplaced, ImportOutcome::Refused]));
        $this->assertSame([['type' => 'people', 'reference' => 'x', 'reason' => 'Why.', 'personId' => null, 'notPlaced' => true, 'linkable' => false, 'name' => null, 'at' => null, 'recordType' => null, 'recordId' => null, 'step' => null, 'stepAt' => null, 'differences' => []]], $tally->unplacedRecords());
        $this->assertSame(['h' => [['externalId' => 'a', 'personId' => 1, 'payer' => true], ['externalId' => 'b', 'personId' => 2, 'payer' => false]]], $tally->households());
        $this->assertSame(['a'], $tally->readOf(ImportType::People));
        $this->assertSame([], $tally->readOf(ImportType::Memberships));
    }

    public function test_a_tally_lists_a_difference_without_counting_it_and_keeps_a_person_in_no_household(): void
    {
        $tally = new ImportTally;
        $tally->difference('people', 'y', 'What differs.', 4);
        $tally->refused('memberships', 'z', 'Refused so.');
        $since = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('-40 days')->format('Y-m-d');
        $tally->household(null, 'c', 3, false, false, $since);
        $tally->chatAccount(true);
        $tally->chatAccount(false);

        $this->assertSame([0, 1], [$tally->counted(ImportOutcome::Unplaced), $tally->counted(ImportOutcome::Refused)], 'A refusal listed is counted once, as refused.');
        $this->assertSame([
            ['type' => 'people', 'reference' => 'y', 'reason' => 'What differs.', 'personId' => 4, 'notPlaced' => false, 'linkable' => false, 'name' => null, 'at' => null, 'recordType' => null, 'recordId' => null, 'step' => null, 'stepAt' => null, 'differences' => []],
            ['type' => 'memberships', 'reference' => 'z', 'reason' => 'Refused so.', 'personId' => null, 'notPlaced' => false, 'linkable' => false, 'name' => null, 'at' => null, 'recordType' => null, 'recordId' => null, 'step' => null, 'stepAt' => null, 'differences' => []],
        ], $tally->unplacedRecords());
        $this->assertSame([], $tally->households(), 'A person in no household names none.');
        $this->assertSame([['externalId' => 'c', 'personId' => 3, 'householdRef' => null, 'payer' => false, 'given' => false, 'since' => $since]], $tally->placedPeople());
        $this->assertNull($tally->householdOf(3));
        $this->assertSame(['read' => 2, 'tied' => 1], $tally->chatAccounts());
    }

    public function test_a_person_noted_from_two_records_follows_the_one_that_names_a_household_and_two_that_disagree_move_nobody(): void
    {
        $tally = new ImportTally;

        $this->assertTrue($tally->household(null, 'a', 5, false));
        $this->assertTrue($tally->household('h', 'b', 5, true));
        $this->assertTrue($tally->household(null, 'a', 5, false), 'A record that names none changes nothing of the other\'s.');
        $this->assertSame([['externalId' => 'b', 'personId' => 5, 'householdRef' => 'h', 'payer' => true, 'given' => true, 'since' => null]], $tally->placedPeople());
        $this->assertFalse($tally->household('k', 'c', 5, false));
        $this->assertSame([['externalId' => 'b', 'personId' => 5, 'householdRef' => 'h', 'payer' => true, 'given' => false, 'since' => null]], $tally->placedPeople(), 'Two that disagree say nothing of a household.');
        $tally->unplaced('people', 'x', 'Matched nobody.', true);
        $tally->difference('memberships', 'y', 'Differs.', 5);
        $this->assertSame([[true, true], [false, false]], array_map(static fn (array $line): array => [$line['linkable'], $line['notPlaced']], $tally->unplacedRecords()));
    }

    public function test_a_persons_chat_account_is_read_as_text(): void
    {
        $person = ImportedPerson::from(new ImportedRecord(ImportType::People, '19', [ImportFields::NAME => 'Wren', ImportFields::CHAT_ACCOUNT => ' U0ABC123 ']));
        $none = ImportedPerson::from(new ImportedRecord(ImportType::People, '20', [ImportFields::NAME => 'Yew', ImportFields::CHAT_ACCOUNT => '']));

        $this->assertInstanceOf(ImportedPerson::class, $person);
        $this->assertSame('U0ABC123', $person->chatAccount);
        $this->assertInstanceOf(ImportedPerson::class, $none);
        $this->assertNull($none->chatAccount);
    }

    public function test_a_run_in_progress_holds_up_another_and_each_link_type_has_its_column(): void
    {
        $this->assertSame([true, true, false, false], array_map(static fn (ImportRunState $state): bool => $state->isInProgress(), ImportRunState::cases()));
        $this->assertSame(['person_id', 'household_id', 'membership_id', 'session_id', 'registration_id', 'certification_id', 'plan_id', 'program_id'], array_map(static fn (ImportLinkType $type): string => $type->column(), ImportLinkType::cases()));
    }

    /**
     * A day some days from today, `Y-m-d`.
     *
     * @param  int  $days  How many days on; negative goes back.
     */
    private static function day(int $days): string
    {
        return (new \DateTimeImmutable('today', new \DateTimeZone('UTC')))->modify(sprintf('%+d days', $days))->format('Y-m-d');
    }
}
