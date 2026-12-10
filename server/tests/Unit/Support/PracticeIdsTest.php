<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\Events\PracticeIds;
use App\Support\PublicId;
use PHPUnit\Framework\TestCase;

/**
 * The practice class's ids (docs/design.md EVT-48): each is an id's shape and begins with the prefix, the prefix
 * is read in one place, and no id the system makes begins with it.
 */
final class PracticeIdsTest extends TestCase
{
    public function test_the_ids_are_ids_and_begin_with_the_prefix(): void
    {
        $ids = [PracticeIds::EVENT, PracticeIds::MEETING, PracticeIds::COURSE, PracticeIds::CERTIFICATION, PracticeIds::DOCUMENT, PracticeIds::PRICING_LEVEL, PracticeIds::AREA, PracticeIds::numbered('Registration', 7), PracticeIds::numbered('WalkInCode', 12)];

        foreach ($ids as $id) {
            $this->assertInstanceOf(PublicId::class, PublicId::fromText($id), $id);
            $this->assertTrue(PracticeIds::is($id), $id);
        }
        $this->assertSame(count($ids), count(array_unique($ids)));
    }

    public function test_only_a_practice_id_is_one(): void
    {
        $this->assertFalse(PracticeIds::is('practice'));
        $this->assertFalse(PracticeIds::is('3j6WGLl6YBaNGtYkfUjZ1f'));
        $this->assertFalse(PracticeIds::is('Practice00000000000000'));
        $this->assertSame(7, PracticeIds::numberOf('Registration', PracticeIds::numbered('Registration', 7)));
        $this->assertNull(PracticeIds::numberOf('CheckIn', PracticeIds::numbered('Registration', 7)));
    }

    public function test_no_id_the_system_makes_begins_with_the_prefix(): void
    {
        // An id is 128 bits written as base62 digits, the most significant first, so its first digit is at most
        // that of the largest value of 128 bits, and the prefix's first letter is above it.
        $largest = PublicId::fromBits(str_repeat("\xff", 16))->value;

        $this->assertLessThan(strpos(PublicId::ALPHABET, PracticeIds::PREFIX[0]), strpos(PublicId::ALPHABET, $largest[0]));
    }
}
