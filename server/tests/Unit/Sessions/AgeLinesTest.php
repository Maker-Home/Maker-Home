<?php

declare(strict_types=1);

namespace Tests\Unit\Sessions;

use App\Enums\Sessions\AgeLine;
use App\Support\Sessions\AgeLines;
use PHPUnit\Framework\TestCase;

/**
 * A session's age lines as recorded, youngest first, a band with no line reading alone (AGE-4).
 */
final class AgeLinesTest extends TestCase
{
    public function test_a_band_with_no_line_reads_alone(): void
    {
        $lines = new AgeLines([0 => AgeLine::NotAtAll]);

        $this->assertSame(AgeLine::NotAtAll, $lines->lineFor(0));
        $this->assertSame(AgeLine::Alone, $lines->lineFor(16));
        $this->assertSame(AgeLine::Alone, (new AgeLines([]))->lineFor(0));
    }

    public function test_the_lines_are_answered_as_recorded_youngest_first(): void
    {
        $lines = new AgeLines([18 => AgeLine::Alone, 0 => AgeLine::NotAtAll, 16 => AgeLine::WithGuardian]);

        $this->assertSame([0 => AgeLine::NotAtAll, 16 => AgeLine::WithGuardian, 18 => AgeLine::Alone], $lines->all());
        $this->assertSame([], (new AgeLines([]))->all());
    }

    public function test_a_line_for_an_age_below_zero_is_not_made(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new AgeLines([-1 => AgeLine::Alone]);
    }
}
