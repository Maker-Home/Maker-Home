<?php

declare(strict_types=1);

namespace App\Http\Resources\Services;

use App\Enums\Services\ServiceTakenBy;
use App\Models\Services\Service as ServiceRecord;
use App\Models\Services\ServiceTerm as ServiceTermRecord;
use App\Support\PublicId;

/**
 * An extra service, as the API gives it (docs/design.md SVC-1, SVC-3, PAY-67): its terms with their
 * prices, who may take it, its grace, the tax class its lines are set apart in, and for a service that
 * hands out numbered units how many it has and how many are free. A unit is free while it is neither
 * retired nor held. Its units themselves, and where each is, are listed under a permission of their own.
 */
final readonly class Service
{
    /**
     * @param  PublicId  $id  The service's id.
     * @param  string  $name  What it is called.
     * @param  bool  $numbered  Whether it hands out numbered units, so that it is limited to them; never
     *                          changes.
     * @param  ServiceTakenBy  $takenBy  Who may take it.
     * @param  int  $gracePeriodSeconds  How long past the last paid day a holding of it is in grace.
     * @param  ?string  $taxClassKey  The key of the tax class its lines are set apart in; null for the class of
     *                                the kind of line `serviceTerm`.
     * @param  bool  $offered  Whether it may be taken now.
     * @param  list<ServiceTerm>  $terms  The terms it is or was offered on, monthly first.
     * @param  ?int  $units  How many units it has that are not retired; null for a service that hands out
     *                       no numbered units.
     * @param  ?int  $freeUnits  How many of those are neither retired nor held; null for a service that hands
     *                           out no numbered units.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  \DateTimeInterface  $updatedAt  When it last changed.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public bool $numbered,
        public ServiceTakenBy $takenBy,
        public int $gracePeriodSeconds,
        public ?string $taxClassKey,
        public bool $offered,
        public array $terms,
        public ?int $units,
        public ?int $freeUnits,
        public \DateTimeInterface $createdAt,
        public \DateTimeInterface $updatedAt,
    ) {}

    /**
     * The answer for a service.
     *
     * @param  ServiceRecord  $service  The service, saved.
     * @param  list<ServiceTermRecord>  $terms  Its terms, monthly first.
     * @param  ?array{units: int, free: int}  $counts  Its units not retired and those free; null for a
     *                                                 service that hands out no numbered units.
     */
    public static function of(ServiceRecord $service, array $terms, ?array $counts): self
    {
        return new self(
            $service->publicId(),
            $service->name,
            $service->numbered,
            $service->taken_by,
            $service->grace_period_seconds,
            $service->tax_class_key,
            $service->offered,
            array_map(static fn (ServiceTermRecord $term): ServiceTerm => ServiceTerm::of($term), $terms),
            $counts['units'] ?? null,
            $counts['free'] ?? null,
            $service->created_at,
            $service->updated_at,
        );
    }
}
