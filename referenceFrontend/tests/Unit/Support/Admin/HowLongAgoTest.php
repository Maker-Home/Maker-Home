<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Admin;

use App\Support\Admin\HowLongAgo;
use App\Support\Admin\ReaderDemonstrations;
use PHPUnit\Framework\TestCase;

/**
 * How long ago a moment was, in plain words, at each edge of its units; and the titles of the reference
 * reader's demonstrations, with a name it does not know shown as it is.
 */
final class HowLongAgoTest extends TestCase
{
    public function test_each_unit_is_counted_at_its_edges_and_a_moment_ahead_is_just_now(): void
    {
        $now = new \DateTimeImmutable('@'.(time() - time() % 60));
        $cases = [
            '+30 seconds' => 'Just now',
            '-59 seconds' => 'Just now',
            '-60 seconds' => '1 minute ago',
            '-119 seconds' => '1 minute ago',
            '-59 minutes' => '59 minutes ago',
            '-60 minutes' => '1 hour ago',
            '-23 hours' => '23 hours ago',
            '-24 hours' => '1 day ago',
            '-50 hours' => '2 days ago',
        ];
        foreach ($cases as $change => $words) {
            $this->assertSame($words, HowLongAgo::of($now->modify($change), $now), $change);
        }
    }

    public function test_a_demonstration_is_named_by_its_title_and_an_unknown_one_by_its_name(): void
    {
        $this->assertSame('Front door', ReaderDemonstrations::titleOf('frontDoor'));
        $this->assertSame('benchTest', ReaderDemonstrations::titleOf('benchTest'));
        $this->assertSame(['frontDoor', 'laserFree', 'laserNeedsClass', 'printer', 'classInSession', 'laserOutOfService'], array_keys(ReaderDemonstrations::SUGGESTED));
    }
}
