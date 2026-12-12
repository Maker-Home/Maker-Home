<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Hardware;

use App\Http\Requests\Hardware\ListHardwareReleasesRequest;
use App\Http\Resources\Hardware\HardwareReleaseList;
use App\Services\HardwareReleases\HardwareReleaseResources;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List the releases hardware takes from the server (docs/design.md HW-15): newest first, each with its type,
 * version, size and SHA-256, who uploaded it and when, and whether some piece states it runs it now. The
 * Hardware page reads it to show its Releases and to offer a release in Update and Update all.
 *
 * A release belongs to no area, so a caller who may see any hardware, an area's steward among them, is given
 * every release.
 */
final readonly class ListHardwareReleases
{
    /**
     * @param  HardwareReleaseResources  $resources  The page and the answer for each release.
     */
    public function __construct(private HardwareReleaseResources $resources) {}

    /**
     * One page of the releases.
     *
     * @param  ListHardwareReleasesRequest  $request  The filter and the page.
     * @return HardwareReleaseList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListHardwareReleasesRequest $request): HardwareReleaseList|Refusal
    {
        return $this->resources->page($request->page(), $request->type(), Caller::of($request));
    }
}
