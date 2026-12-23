<?php

declare(strict_types=1);

namespace Tests\Unit\Sessions;

use App\Enums\Sessions\AgeLine;
use App\Support\Memberships\Money;
use App\Support\Sessions\AgeLines;
use PHPUnit\Framework\TestCase;
use Tests\Support\Sessions\FakeCategoryRepository;
use Tests\Support\Sessions\FakeProgramRepository;

/**
 * The categories' and the programs' fakes answer a record by id and by key, retired ones included.
 */
final class FakeBooksTest extends TestCase
{
    public function test_the_categories_fake_answers_a_category_by_id_and_by_key_retired_ones_included(): void
    {
        $book = new FakeCategoryRepository;
        $one = $book->add();
        $two = $book->add('Another category', true);

        $this->assertSame([1, 'Sample category', false], [$one->key, $one->name, $one->retired]);
        $this->assertSame($two, $book->find($two->id));
        $this->assertTrue($book->find($two->id)->retired);
        $this->assertNull($book->find('nothingHasThisId'));
        $this->assertSame([$two->key => $two], $book->getByKeys([$two->key, 99]));
    }

    public function test_the_programs_fake_answers_a_program_with_its_defaults_by_id_and_by_key_retired_ones_included(): void
    {
        $book = new FakeProgramRepository;
        $plain = $book->add();
        $priced = $book->add(
            'Safety class two',
            'Bring closed shoes.',
            new Money(2000, 'USD'),
            new Money(4000, 'USD'),
            new Money(500, 'USD'),
            7200,
            6,
            new AgeLines([0 => AgeLine::NotAtAll]),
            true,
        );

        $this->assertSame(['Safety class one', null, null, null, null, null, false], [$plain->name, $plain->pricingLevels[0]->memberPrice, $plain->pricingLevels[0]->nonmemberPrice, $plain->pricingLevels[0]->materialsFee, $plain->lengthSeconds, $plain->seats, $plain->retired]);
        $this->assertSame([], $plain->whoCanCome->ageLines->all());
        $this->assertSame([2, 'Bring closed shoes.', 2000, 4000, 500, 7200, 6, true], [$priced->key, $priced->description, $priced->pricingLevels[0]->memberPrice?->amount, $priced->pricingLevels[0]->nonmemberPrice?->amount, $priced->pricingLevels[0]->materialsFee?->amount, $priced->lengthSeconds, $priced->seats, $priced->retired]);
        $this->assertSame(AgeLine::NotAtAll, $priced->whoCanCome->ageLines->lineFor(0));
        $this->assertSame($priced, $book->find($priced->id));
        $this->assertNull($book->find('nothingHasThisId'));
        $this->assertSame([$plain->key => $plain, $priced->key => $priced], $book->getByKeys([$plain->key, $priced->key]));
    }
}
