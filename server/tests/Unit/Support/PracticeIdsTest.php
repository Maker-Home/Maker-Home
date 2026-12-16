<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\PublicId;
use App\Support\Sessions\PracticeIds;
use PHPUnit\Framework\TestCase;

/**
 * The practice session's ids (docs/design.md EVT-48): each is an id's shape and begins with the prefix, the prefix
 * is read in one place, and no id the system makes begins with it.
 */
final class PracticeIdsTest extends TestCase
{
    public function test_the_ids_are_ids_and_begin_with_the_prefix(): void
    {
        $ids = [PracticeIds::EVENT, PracticeIds::PROGRAM, PracticeIds::CERTIFICATION, PracticeIds::DOCUMENT, PracticeIds::PRICING_LEVEL, PracticeIds::AREA, PracticeIds::numbered(PracticeIds::REGISTRATION, 7), PracticeIds::numbered(PracticeIds::WALK_IN_CODE, 12)];

        foreach ($ids as $id) {
            $this->assertInstanceOf(PublicId::class, PublicId::fromText($id), $id);
            $this->assertTrue(PracticeIds::is($id), $id);
        }
        $this->assertSame(count($ids), count(array_unique($ids)));
    }

    public function test_only_a_practice_id_is_one(): void
    {
        $this->assertFalse(PracticeIds::is(PracticeIds::PREFIX));
        $this->assertFalse(PracticeIds::is('3j6WGLl6'));
        $this->assertFalse(PracticeIds::is('P0Cls000'));
        $this->assertSame(7, PracticeIds::numberOf(PracticeIds::REGISTRATION, PracticeIds::numbered(PracticeIds::REGISTRATION, 7)));
        $this->assertNull(PracticeIds::numberOf(PracticeIds::CHECK_IN, PracticeIds::numbered(PracticeIds::REGISTRATION, 7)));
    }

    public function test_no_id_the_system_makes_begins_with_the_prefix(): void
    {
        // The generator draws again any id that begins with the reserved prefix (PublicIdTest), and the practice
        // session's prefix is that one.
        $this->assertSame(PublicId::RESERVED_PREFIX, PracticeIds::PREFIX);
    }
}
