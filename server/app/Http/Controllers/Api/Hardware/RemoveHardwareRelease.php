<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hardware;

use App\Models\HardwareReleases\HardwareRelease;
use App\Services\HardwareReleases\HardwareReleases;
use App\Support\Refusal;

/**
 * Delete a release (docs/design.md HW-15): its program and its record. An admin who manages all hardware
 * presses Delete on a release under Releases on the Hardware page. Every order that names it ends with it,
 * and is written to the audit trail as each piece's change. A statement already served is not withdrawn: a
 * piece that fetched it may still install it. A release a piece that is not retired states it runs is
 * kept, so its version never stands for another program under that piece. A release gone already is
 * answered as not found.
 */
final readonly class RemoveHardwareRelease
{
    /**
     * @param  HardwareReleases  $releases  Removes the release.
     */
    public function __construct(private HardwareReleases $releases) {}

    /**
     * Remove it.
     *
     * @param  HardwareRelease  $hardwareReleaseId  The release the path named.
     * @return ?Refusal A refusal with code `stillInUse` where a piece states it runs the release.
     */
    public function __invoke(HardwareRelease $hardwareReleaseId): ?Refusal
    {
        return $this->releases->remove($hardwareReleaseId);
    }
}
