<?php

declare(strict_types=1);

namespace Tests\Unit\HardwareReleases;

use App\Models\Hardware\Hardware;
use App\Models\HardwareReleases\HardwareRelease;
use App\Support\HardwareReleases\ReleaseOrder;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/**
 * The one rule of whether an order to run a release stands (docs/design.md HW-15, INT-14): for 24 hours
 * from when it was made, until the piece states the release's version by the hardware's ordering, for a
 * release of the piece's own type that its order names, and never for a retired piece. One that ended by its
 * time with the piece on another version was not taken. Models are made in memory and never saved.
 */
final class ReleaseOrderTest extends TestCase
{
    private CarbonImmutable $orderedAt;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->orderedAt = CarbonImmutable::now()->startOfSecond();
    }

    public function test_an_order_stands_for_24_hours_and_then_was_not_taken(): void
    {
        [$piece, $release] = $this->ordered('0.4.0');
        $last = $this->orderedAt->addSeconds(ReleaseOrder::STANDS_SECONDS - 1);
        $end = $this->orderedAt->addSeconds(ReleaseOrder::STANDS_SECONDS);

        $this->assertTrue(ReleaseOrder::stands($piece, $release, '0.3.0', $last));
        $this->assertFalse(ReleaseOrder::notTaken($piece, $release, '0.3.0', $last));
        $this->assertFalse(ReleaseOrder::stands($piece, $release, '0.3.0', $end));
        $this->assertTrue(ReleaseOrder::notTaken($piece, $release, '0.3.0', $end));
        $this->assertTrue(ReleaseOrder::notTaken($piece, $release, null, $end), 'A piece that stated nothing did not take it.');
    }

    public function test_stating_the_version_by_the_hardwares_ordering_ends_it_as_taken_and_text_alone_does_not(): void
    {
        [$piece, $release] = $this->ordered('0.4.0');
        $inside = $this->orderedAt->addHour();
        $after = $this->orderedAt->addDays(2);

        foreach (['0.4', '0.4.0', '00.04.0.0'] as $stated) {
            $this->assertFalse(ReleaseOrder::stands($piece, $release, $stated, $inside), $stated);
            $this->assertFalse(ReleaseOrder::notTaken($piece, $release, $stated, $after), $stated);
        }
        foreach (['0.4.1', '0.4.0-beta', 'v0.4.0', ''] as $stated) {
            $this->assertTrue(ReleaseOrder::stands($piece, $release, $stated, $inside), $stated);
        }
    }

    public function test_an_order_stands_for_no_retired_piece_another_types_release_or_a_release_it_does_not_name(): void
    {
        $inside = $this->orderedAt->addHour();
        $after = $this->orderedAt->addDays(2);
        [$retired, $release] = $this->ordered('0.4.0');
        $retired->retired_at = $this->orderedAt;
        [$display, $displayRelease] = $this->ordered('0.4.0', 'wallDisplay');
        $displayRelease->hardware_type = 'reader';
        [$piece] = $this->ordered('0.4.0');
        $other = $this->release('0.5.0', 2);
        [$never] = $this->ordered('0.4.0');
        $never->release_id = null;
        $never->release_ordered_at = null;

        foreach ([[$retired, $release], [$display, $displayRelease], [$piece, $other], [$never, $release], [$piece, null]] as $index => [$one, $its]) {
            $this->assertFalse(ReleaseOrder::stands($one, $its, null, $inside), (string) $index);
            $this->assertFalse(ReleaseOrder::notTaken($one, $its, null, $after), (string) $index);
        }
    }

    /**
     * A piece ordered to run a release, made in memory.
     *
     * @param  string  $version  The release's version.
     * @param  string  $type  The type of both.
     * @return array{0: Hardware, 1: HardwareRelease}
     */
    private function ordered(string $version, string $type = 'reader'): array
    {
        $release = $this->release($version, 1);
        $release->hardware_type = $type;
        $piece = new Hardware;
        $piece->type = $type;
        $piece->release_id = $release->id;
        $piece->release_ordered_at = $this->orderedAt;

        return [$piece, $release];
    }

    /**
     * A reader's release, made in memory.
     *
     * @param  string  $version  Its version.
     * @param  int  $id  Its row key.
     */
    private function release(string $version, int $id): HardwareRelease
    {
        $release = new HardwareRelease;
        $release->id = $id;
        $release->hardware_type = 'reader';
        $release->version = $version;

        return $release;
    }
}
