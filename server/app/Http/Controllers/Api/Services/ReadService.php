<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Services;

use App\Http\Resources\Services\Service;
use App\Models\Services\Service as ServiceRecord;
use App\Services\Services\ServiceAnswers;

/**
 * Read an extra service (docs/design.md SVC-1, SVC-2, SVC-3): its terms and their prices, who may take
 * it, its grace, and for a service that hands out numbered units how many it has and how many are free.
 * Anyone may read it.
 */
final readonly class ReadService
{
    /**
     * @param  ServiceAnswers  $answers  The answer.
     */
    public function __construct(private ServiceAnswers $answers) {}

    /**
     * The service.
     *
     * @param  ServiceRecord  $serviceId  The service the path names.
     */
    public function __invoke(ServiceRecord $serviceId): Service
    {
        return $this->answers->service($serviceId);
    }
}
