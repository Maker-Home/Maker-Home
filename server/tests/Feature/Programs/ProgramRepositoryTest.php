<?php

declare(strict_types=1);

namespace Tests\Feature\Programs;

use App\Contracts\Sessions\ProgramRepository;
use App\Enums\Sessions\AgeLine;
use App\Services\Programs\Programs;
use App\Support\Memberships\Money;
use App\Support\Sessions\ProgramDetails;

/**
 * The programs as another part reads them (docs/design.md EVT-1): by id and by row key, with each default
 * as the program holds it, null where it gives none, and a retired program still answered, since a class
 * made from it names it, though it is left out of the names in use. The fixture makes the two shapes of class run today.
 */
final class ProgramRepositoryTest extends ProgramsTestCase
{
    public function test_the_book_is_the_programs_part_bound_once(): void
    {
        $book = $this->app->make(ProgramRepository::class);

        $this->assertInstanceOf(Programs::class, $book);
        $this->assertSame($book, $this->app->make(ProgramRepository::class));
    }

    public function test_a_program_for_members_and_a_program_with_two_prices_are_read_with_their_facts(): void
    {
        $book = $this->app->make(ProgramRepository::class);
        $members = $this->programs->forMembers(seats: 4);
        $twoPrices = $this->programs->withTwoPrices(memberPrice: 2000, nonmemberPrice: 3500, materialsFee: 1500);

        $forMembers = $book->find($members->public_id);
        $this->assertInstanceOf(ProgramDetails::class, $forMembers);
        $this->assertSame([$members->id, $members->public_id, $members->name, false], [$forMembers->key, $forMembers->id, $forMembers->name, $forMembers->retired]);
        $this->assertEquals(new Money(0, self::CURRENCY), $forMembers->pricingLevels[0]->memberPrice);
        $this->assertSame([null, null, 4, 7200], [$forMembers->pricingLevels[0]->nonmemberPrice, $forMembers->pricingLevels[0]->materialsFee, $forMembers->seats, $forMembers->lengthSeconds]);
        $this->assertSame(AgeLine::NotAtAll, $forMembers->whoCanCome->ageLines->lineFor(0));
        $this->assertSame(AgeLine::Alone, $forMembers->whoCanCome->ageLines->lineFor(16));

        $byKeys = $book->getByKeys([$twoPrices->id, $members->id, $twoPrices->id]);
        $this->assertSame([$members->id, $twoPrices->id], array_keys($byKeys));
        $this->assertEquals([new Money(2000, self::CURRENCY), new Money(3500, self::CURRENCY), new Money(1500, self::CURRENCY)], [$byKeys[$twoPrices->id]->pricingLevels[0]->memberPrice, $byKeys[$twoPrices->id]->pricingLevels[0]->nonmemberPrice, $byKeys[$twoPrices->id]->pricingLevels[0]->materialsFee]);
        $this->assertSame([], $byKeys[$twoPrices->id]->whoCanCome->ageLines->all());
    }

    public function test_a_retired_program_is_still_answered_and_an_unknown_one_is_not(): void
    {
        $book = $this->app->make(ProgramRepository::class);
        $program = $this->programs->forMembers();
        $this->app->make(Programs::class)->retire($program);

        $this->assertTrue($book->find($program->public_id)?->retired);
        $this->assertTrue($book->getByKeys([$program->id])[$program->id]->retired);
        $this->assertNull($book->find($this->unknownId()->value));
        $this->assertSame([], $book->getByKeys([]));
        $this->assertSame([], $book->getByKeys([-1]));
    }

    public function test_the_names_in_use_name_every_program_not_retired_by_its_id(): void
    {
        $book = $this->app->make(ProgramRepository::class);
        $kept = $this->programs->forMembers();
        $retired = $this->programs->withTwoPrices();
        $this->app->make(Programs::class)->retire($retired);

        $names = $book->listNamesInUse();

        $this->assertSame($kept->name, $names[$kept->public_id] ?? null);
        $this->assertArrayNotHasKey($retired->public_id, $names);
    }
}
