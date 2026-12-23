<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\ApiPool;
use App\ApiClient\HardwareType;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\HardwareReads;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\ReleaseVersions;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/hardware/{hardwareId}/release`: the form Install update of one piece, one choice of the releases
 * of its type with the highest version chosen, each lower than the version the piece states marked as going
 * back from it (HW-15).
 *
 * It says the version the piece states as this read gave it, and carries it to the order, which the server
 * refuses where the piece states another by then. The piece's page opens it in a modal, and a refused read of
 * the releases is drawn in it.
 */
final readonly class ShowUpdateHardware
{
    /**
     * @param  RefusalsForPeople  $refusals  A refused read of the releases, as the form says it.
     * @param  AdminResponses  $responses  The page when the read of the piece is refused.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private HardwareReads $reads,
        private RefusalsForPeople $refusals,
        private AdminResponses $responses,
        private Factory $views,
    ) {}

    /**
     * The form.
     *
     * @param  string  $hardwareId  The piece's id, from the path.
     */
    public function __invoke(string $hardwareId): Response
    {
        $this->access->token();
        $piece = $this->pool->readHardware($hardwareId)->answer();
        if ($piece instanceof Refusal) {
            return $this->responses->refusedPage($piece, 'readHardware', 'Update hardware');
        }
        $releases = $piece->type instanceof HardwareType ? $this->reads->releases($piece->type) : [];

        return new Response($this->views->make('admin.hardware.update', [
            'piece' => $piece,
            'stated' => $piece->software?->version,
            'releases' => $releases instanceof Refusal ? $this->refusals->forPerson($releases, 'listHardwareReleases') : ReleaseVersions::newestFirst($releases),
        ])->render());
    }
}
