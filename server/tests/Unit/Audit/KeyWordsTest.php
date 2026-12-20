<?php

declare(strict_types=1);

namespace Tests\Unit\Audit;

use App\Support\Audit\KeyWords;
use PHPUnit\Framework\TestCase;

/**
 * A dotted key reads as the words of its last part.
 */
final class KeyWordsTest extends TestCase
{
    public function test_a_key_reads_as_its_last_part_split_at_its_capitals(): void
    {
        $this->assertSame('Sign reminder', KeyWords::of('events.signReminder'));
        $this->assertSame('Welcome', KeyWords::of('welcome'));
    }
}
