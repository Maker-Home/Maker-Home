<?php

declare(strict_types=1);

namespace Tests\Unit\EventGround;

use App\Enums\EventGround\AgeLine;
use App\Support\EventGround\AgeLines;
use App\Support\Memberships\Money;
use PHPUnit\Framework\TestCase;
use Tests\Support\EventGround\FakeCourseBook;
use Tests\Support\EventGround\FakeEventCategoryBook;
use Tests\Support\EventGround\FakeRoomBook;

final class FakeBooksTest extends TestCase
{
    public function test_the_rooms_fake_answers_a_room_by_id_and_by_key_retired_ones_included(): void
    {
        $book = new FakeRoomBook;
        $one = $book->add();
        $two = $book->add('Room two', retired: true);

        $this->assertSame([1, 'Room one', false], [$one->key, $one->name, $one->retired]);
        $this->assertNotSame($one->id, $two->id);
        $this->assertSame(22, strlen($one->id));
        $this->assertSame($two, $book->find($two->id));
        $this->assertTrue($book->find($two->id)->retired);
        $this->assertNull($book->find('nothingHasThisId'));
        $this->assertSame([$one->key => $one, $two->key => $two], $book->byKeys([$two->key, $one->key, 99]));
        $this->assertSame([], $book->byKeys([]));
    }

    public function test_the_categories_fake_answers_a_category_by_id_and_by_key_retired_ones_included(): void
    {
        $book = new FakeEventCategoryBook;
        $one = $book->add();
        $two = $book->add('Another category', true);

        $this->assertSame([1, 'Sample category', false], [$one->key, $one->name, $one->retired]);
        $this->assertSame($two, $book->find($two->id));
        $this->assertTrue($book->find($two->id)->retired);
        $this->assertNull($book->find('nothingHasThisId'));
        $this->assertSame([$two->key => $two], $book->byKeys([$two->key, 99]));
    }

    public function test_the_courses_fake_answers_a_course_with_its_defaults_by_id_and_by_key_retired_ones_included(): void
    {
        $book = new FakeCourseBook;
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

        $this->assertSame(['Safety class one', null, null, null, null, null, false], [$plain->name, $plain->memberPrice, $plain->nonmemberPrice, $plain->materialsFee, $plain->lengthSeconds, $plain->seats, $plain->retired]);
        $this->assertSame([], $plain->whoCanCome->ageLines->all());
        $this->assertSame([2, 'Bring closed shoes.', 2000, 4000, 500, 7200, 6, true], [$priced->key, $priced->description, $priced->memberPrice?->amount, $priced->nonmemberPrice?->amount, $priced->materialsFee?->amount, $priced->lengthSeconds, $priced->seats, $priced->retired]);
        $this->assertSame(AgeLine::NotAtAll, $priced->whoCanCome->ageLines->lineFor(0));
        $this->assertSame($priced, $book->find($priced->id));
        $this->assertNull($book->find('nothingHasThisId'));
        $this->assertSame([$plain->key => $plain, $priced->key => $priced], $book->byKeys([$plain->key, $priced->key]));
    }
}
