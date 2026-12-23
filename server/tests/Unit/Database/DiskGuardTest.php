<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use App\Services\Database\DiskGuard;
use App\Support\Database\DeferredStep;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeDatabaseHostDisk;
use Tests\Support\StaticSettings;

/**
 * The disk guard runs a step only where the free space above the margin covers its largest figure.
 */
final class DiskGuardTest extends TestCase
{
    private const int GB = 1073741824;

    public function test_steps_run_when_the_free_space_above_the_margin_covers_the_largest_figure(): void
    {
        $check = $this->guard(9 * self::GB, 5 * self::GB)->check([
            DeferredStep::sql('Small', 'SELECT 1', '1GB'),
            DeferredStep::sql('Large', 'SELECT 2', '4GB'),
            DeferredStep::sql('Rows only', 'SELECT 3'),
        ], 'the migration');

        $this->assertTrue($check->allowed, $check->reason);
        $this->assertSame(4 * self::GB, $check->neededBytes);
        $this->assertSame(4 * self::GB, $check->freeAboveMargin);
    }

    public function test_steps_are_refused_when_the_largest_figure_does_not_fit(): void
    {
        $check = $this->guard(9 * self::GB, 5 * self::GB)->check([
            DeferredStep::sql('Small', 'SELECT 1', '1GB'),
            DeferredStep::sql('Too large', 'SELECT 2', 4 * self::GB + 1),
        ], 'the migration');

        $this->assertFalse($check->allowed);
        $this->assertStringContainsString('Refused the migration', $check->reason);
        $this->assertStringContainsString('4 GB free above the margin', $check->reason);
    }

    public function test_steps_that_declare_nothing_still_need_the_margin(): void
    {
        $guard = $this->guard(5 * self::GB - 1, 5 * self::GB);

        $this->assertFalse($guard->check([DeferredStep::sql('Rows only', 'SELECT 1')], 'the migration')->allowed);
        $this->assertTrue($this->guard(5 * self::GB, 5 * self::GB)->check([DeferredStep::sql('Rows only', 'SELECT 1')], 'the migration')->allowed);
    }

    public function test_a_disk_that_cannot_be_measured_refuses(): void
    {
        $check = $this->guard(null, 0)->check([DeferredStep::sql('Rows only', 'SELECT 1')], 'the migration');

        $this->assertFalse($check->allowed);
        $this->assertNull($check->freeAboveMargin);
        $this->assertStringContainsString('unknown', $check->reason);
    }

    public function test_a_figure_that_cannot_be_read_refuses_and_names_its_step(): void
    {
        $check = $this->guard(100 * self::GB, 0)->check([
            DeferredStep::sql('Fine', 'SELECT 1', '1GB'),
            DeferredStep::sql('Typo', 'SELECT 2', '3 gigs'),
        ], 'the migration');

        $this->assertFalse($check->allowed);
        $this->assertNull($check->neededBytes);
        $this->assertStringContainsString('step 2 (Typo)', $check->reason);
    }

    public function test_a_negative_margin_counts_as_none(): void
    {
        $guard = $this->guard(self::GB, -5);

        $this->assertSame(0, $guard->marginBytes());
        $this->assertStringContainsString('1 GB above the margin of 0 B', $guard->describe());
    }

    public function test_the_description_says_when_the_disk_is_unknown(): void
    {
        $this->assertStringContainsString('unknown: the fake disk was set to unknown', $this->guard(null, 0)->describe());
    }

    /**
     * A guard over a fake disk and a margin.
     *
     * @param  ?int  $freeBytes  What the disk reports.
     * @param  int  $marginBytes  The margin setting.
     */
    private function guard(?int $freeBytes, int $marginBytes): DiskGuard
    {
        return new DiskGuard(new FakeDatabaseHostDisk($freeBytes), new StaticSettings([DiskGuard::MARGIN_SETTING => $marginBytes]));
    }
}
