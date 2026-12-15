<?php

declare(strict_types=1);

namespace Tests\Unit\Samples;

use Database\Fixtures\Samples\RecoverySamples;
use Database\Fixtures\Samples\SamplePerson;
use Database\Fixtures\Samples\SampleRoster;
use Database\Fixtures\Samples\SampleSetWords;
use Database\Fixtures\Samples\SampleSize;
use PHPUnit\Framework\TestCase;

/**
 * The people of the sample set ({@see SampleRoster}): 150, each with a made-up first name no two alike,
 * the family name Sample, an address under example.org and a number in the range kept for fiction; 94
 * memberships covering 114 people, in the standings and on the plans the set says; the households, the
 * young people and their guardians; the six who sign in; each member with a case of a failed payment on
 * file before it opens; and a small set of fifteen with one or more of every type.
 */
final class SampleRosterTest extends TestCase
{
    public function test_there_are_150_people_each_named_and_reached_as_the_set_says(): void
    {
        $people = SampleRoster::people();

        $this->assertCount(150, $people);
        $this->assertCount(150, array_unique(array_map(static fn (SamplePerson $person): string => $person->firstName, $people)));
        foreach ($people as $person) {
            $this->assertNotSame('', $person->firstName);
            $this->assertStringEndsWith(' Sample', $person->name());
            $this->assertMatchesRegularExpression('/^[a-z]+\.sample@example\.org$/', $person->email());
            if ($person->phone() !== null) {
                $this->assertMatchesRegularExpression('/^\+1\d{3}55501\d\d$/', $person->phone(), 'A number in the range kept for fiction, in the one form a number is kept in.');
            }
        }
    }

    public function test_the_memberships_are_in_the_standings_and_on_the_plans_the_set_says(): void
    {
        $people = SampleRoster::people();
        $holders = array_values(array_filter($people, static fn (SamplePerson $person): bool => $person->standing !== null));
        $count = static fn (\Closure $which): int => count(array_filter($people, $which));

        $this->assertCount(94, $holders);
        $this->assertSame(114, $count(static fn (SamplePerson $person): bool => $person->isCovered()));
        $standings = array_count_values(array_map(static fn (SamplePerson $person): string => (string) $person->standing, $holders));
        $this->assertEquals(['good' => 66, 'grace' => 8, 'lapsed' => 10, 'assigned' => 6, 'pending' => 4], $standings);
        $this->assertSame(49, $count(static fn (SamplePerson $person): bool => $person->planKey === 'regularMonthly' && $person->assignment === null && $person->standing !== SamplePerson::PENDING));
        $this->assertSame(1, $count(static fn (SamplePerson $person): bool => $person->planKey === 'weekdayDaytime' && $person->standing === SamplePerson::GOOD));
        $this->assertSame(16, $count(static fn (SamplePerson $person): bool => $person->planKey === 'regularYearly'));
        $this->assertSame(6, $count(static fn (SamplePerson $person): bool => $person->planKey === 'supporting'));
        $this->assertSame(8, $count(static fn (SamplePerson $person): bool => $person->planKey === 'familyMonthly'));
        $this->assertSame(4, $count(static fn (SamplePerson $person): bool => $person->planKey === 'familyYearly'));
        $this->assertSame(32, $count(static fn (SamplePerson $person): bool => $person->household !== null));
        $this->assertSame(30, $count(static fn (SamplePerson $person): bool => $person->takesSession && ! $person->isCovered()));
        $this->assertSame(6, $count(static fn (SamplePerson $person): bool => ! $person->takesSession && ! $person->isCovered()));
        $this->assertSame(['sponsored' => 4, 'toBePaid' => 2], array_count_values(array_filter(array_map(static fn (SamplePerson $person): ?string => $person->assignment, $people))));
        $this->assertSame(0, $count(static fn (SamplePerson $person): bool => $person->standing === SamplePerson::LAPSED && in_array($person->planKey, ['regularYearly', 'familyYearly'], true)), 'Every lapsed member pays by the month, so has two terms overdue.');
    }

    public function test_young_people_have_their_guardians_but_one(): void
    {
        $people = SampleRoster::people();
        $young = array_values(array_filter($people, static fn (SamplePerson $person): bool => $person->age < 18));

        $this->assertCount(13, $young);
        $this->assertCount(1, array_filter($young, static fn (SamplePerson $person): bool => $person->guardian === null));
        $inHouseholds = array_filter($young, static fn (SamplePerson $person): bool => $person->household !== null);
        $this->assertCount(10, $inHouseholds);
        foreach ($inHouseholds as $person) {
            $guardian = $people[(int) $person->guardian];
            $this->assertTrue($guardian->payer && $guardian->household === $person->household, 'The payer is the guardian.');
        }
        foreach (array_filter($young, static fn (SamplePerson $person): bool => $person->takesSession) as $person) {
            $this->assertTrue($people[(int) $person->guardian]->takesSession && ! $people[(int) $person->guardian]->isCovered(), 'A guardian among the thirty.');
        }
    }

    public function test_the_rest_of_each_person_is_as_the_set_says(): void
    {
        $people = SampleRoster::people();
        $count = static fn (\Closure $which): int => count(array_filter($people, $which));

        $this->assertSame(SampleSetWords::SIGN_IN_NAMES, array_values(array_map(static fn (SamplePerson $person): string => $person->firstName, array_filter($people, static fn (SamplePerson $person): bool => $person->signsIn))));
        $this->assertSame([SamplePerson::GOOD, SamplePerson::GRACE, SamplePerson::LAPSED, SamplePerson::GOOD], array_map(static fn (int $number): ?string => $people[$number]->standing, [0, 1, 2, 3]));
        $eli = $people[72];
        $this->assertSame('Eli', $eli->firstName);
        $this->assertTrue($eli->payer);
        $this->assertNull($people[114]->standing, 'Fay holds no membership.');
        $this->assertSame(3, $count(static fn (SamplePerson $person): bool => $person->suspended));
        $this->assertSame(SampleRoster::ROLES, array_values(array_filter(array_map(static fn (SamplePerson $person): ?string => $person->role, $people))));
        $this->assertSame(41, $count(static fn (SamplePerson $person): bool => $person->listed));
        $this->assertSame(11, $count(static fn (SamplePerson $person): bool => $person->photo && $person->listed));
        $this->assertSame(20, $count(static fn (SamplePerson $person): bool => $person->changesNotices));
        $this->assertSame(6, $count(static fn (SamplePerson $person): bool => $person->isCovered() && $person->standing !== null && ! $person->signsMemberAgreement));
        $this->assertSame(6, array_sum(array_map(static fn (SamplePerson $person): int => $person->noShows, $people)));
        $this->assertSame(3, $count(static fn (SamplePerson $person): bool => $person->inCredit));
        $this->assertSame(10, $count(static fn (SamplePerson $person): bool => $person->takesSession && $person->isCovered()));
        $phones = array_count_values(array_filter(array_map(static fn (SamplePerson $person): ?string => $person->phone(), $people)));
        $this->assertSame(2, count(array_filter($phones, static fn (int $times): bool => $times === 2)), 'Two pairs share a number: likely duplicates.');
        $early = $count(static fn (SamplePerson $person): bool => $person->standing !== null && $person->joins === 0.0);
        $this->assertEqualsWithDelta(0.6, $early / 94, 0.05, 'Three in five were members when the walk began.');
    }

    public function test_each_member_with_a_recovery_case_is_on_file_before_it_opens(): void
    {
        $people = SampleRoster::people();
        $walked = SampleSize::whole()->weeksWalked * 7;
        $monthBeforeBegins = ($walked - 62) / $walked;

        foreach (array_keys(RecoverySamples::CASES) as $number) {
            $this->assertSame(0.0, $people[$number]->joins, "Roster number {$number} is on file from the start of the walk.");
        }
        foreach (array_keys(RecoverySamples::PAST) as $number) {
            $this->assertNotNull($people[$number]->standing, "Roster number {$number} holds a membership.");
            $this->assertLessThan($monthBeforeBegins, $people[$number]->joins, "Roster number {$number} is on file before the month before this one begins, so a second load does not open its case.");
        }
    }

    public function test_the_small_set_holds_fifteen_of_every_type(): void
    {
        $small = SampleRoster::of(SampleSize::small());

        $this->assertCount(15, $small);
        $this->assertSame(SampleSetWords::SIGN_IN_NAMES, array_values(array_map(static fn (SamplePerson $person): string => $person->firstName, array_filter($small, static fn (SamplePerson $person): bool => $person->signsIn))));
        foreach ([SamplePerson::GOOD, SamplePerson::GRACE, SamplePerson::LAPSED, SamplePerson::ASSIGNED, SamplePerson::PENDING] as $standing) {
            $this->assertNotEmpty(array_filter($small, static fn (SamplePerson $person): bool => $person->standing === $standing), $standing);
        }
        $this->assertCount(3, array_filter($small, static fn (SamplePerson $person): bool => $person->household === 0), 'One household, whole.');
        $this->assertCount(150, SampleRoster::of(SampleSize::whole()));
    }
}
