<?php

declare(strict_types=1);

namespace Tests\Unit\Certifications;

use App\Services\Certifications\Certifications;
use Tests\TestCase;

/**
 * The area of the certification of a class's teachers, from the areas of the certifications the class
 * grants (docs/design.md CERT-11): the one area those with an area share; none where they are in several,
 * where none has one, or where the class grants nothing.
 */
final class InstructorCertificationAreaTest extends TestCase
{
    public function test_the_one_area_those_with_an_area_share_is_its_area(): void
    {
        $this->assertSame(4, Certifications::sharedArea([4, null, 4]));
    }

    public function test_grants_in_several_areas_give_none(): void
    {
        $this->assertNull(Certifications::sharedArea([4, 7]));
    }

    public function test_grants_with_no_area_give_none(): void
    {
        $this->assertNull(Certifications::sharedArea([null, null]));
    }

    public function test_a_class_that_grants_nothing_gives_none(): void
    {
        $this->assertNull(Certifications::sharedArea([]));
    }
}
