<?php

declare(strict_types=1);

namespace App\Http\Resources\Services;

use App\Models\Services\Service as ServiceRecord;
use App\Support\PublicId;

/**
 * Enough of an extra service to name it (docs/design.md SVC-1): its id and its name.
 */
final readonly class ServiceSummary
{
    /**
     * @param  PublicId  $id  The service's id.
     * @param  string  $name  What it is called.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
    ) {}

    /**
     * The answer for a service.
     *
     * @param  ServiceRecord  $service  The service.
     */
    public static function of(ServiceRecord $service): self
    {
        return new self($service->publicId(), $service->name);
    }
}
