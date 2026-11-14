<?php

declare(strict_types=1);

namespace App\Http\Resources\Services;

use App\Models\Services\ServiceUnit as ServiceUnitRecord;
use App\Support\PublicId;

/**
 * A numbered unit of an extra service, as the API gives it (docs/design.md SVC-1, SVC-12): its number,
 * where it is, whether it is held and whether it is retired. A unit is free while it is neither. Who holds
 * it is read with the unit's holder, under the holdings' own operation.
 */
final readonly class ServiceUnit
{
    /**
     * @param  PublicId  $id  The unit's id.
     * @param  string  $serviceId  The id of its service.
     * @param  string  $number  Its number, its own within the service among the units not retired,
     *                          compared without regard to case.
     * @param  string  $location  Where it is.
     * @param  bool  $held  Whether it is held: taken by a holding and not yet found empty.
     * @param  ?\DateTimeInterface  $retiredAt  When it was retired; null while it is in use.
     * @param  \DateTimeInterface  $createdAt  When it was added.
     * @param  \DateTimeInterface  $updatedAt  When it last changed.
     */
    public function __construct(
        public PublicId $id,
        public string $serviceId,
        public string $number,
        public string $location,
        public bool $held,
        public ?\DateTimeInterface $retiredAt,
        public \DateTimeInterface $createdAt,
        public \DateTimeInterface $updatedAt,
    ) {}

    /**
     * The answer for a unit.
     *
     * @param  ServiceUnitRecord  $unit  The unit, saved.
     * @param  string  $serviceId  The public id of its service.
     * @param  bool  $held  Whether it is held.
     */
    public static function of(ServiceUnitRecord $unit, string $serviceId, bool $held): self
    {
        return new self($unit->publicId(), $serviceId, $unit->number, $unit->location, $held, $unit->retired_at, $unit->created_at, $unit->updated_at);
    }
}
