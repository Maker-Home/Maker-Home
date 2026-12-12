<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\NoShows;

use App\Http\Resources\NoShows\NoShowAppeal;
use App\Models\NoShows\NoShowAppeal as NoShowAppealRecord;
use App\Services\NoShows\NoShowAppealResources;

/**
 * Read one appeal of a no-show (docs/design.md EVT-22), for the admin who reads blocks from registering.
 * It is read by its own permission, whoever its person is (SEC-10).
 */
final readonly class ReadNoShowAppeal
{
    /**
     * @param  NoShowAppealResources  $resources  The answer.
     */
    public function __construct(private NoShowAppealResources $resources) {}

    /**
     * The appeal.
     *
     * @param  NoShowAppealRecord  $noShowAppealId  The appeal the path names.
     */
    public function __invoke(NoShowAppealRecord $noShowAppealId): NoShowAppeal
    {
        return $this->resources->of($noShowAppealId);
    }
}
