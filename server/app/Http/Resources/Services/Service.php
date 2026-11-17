<?php

declare(strict_types=1);

namespace App\Http\Resources\Services;

use App\Enums\Services\ServiceTakenBy;
use App\Models\Services\Service as ServiceRecord;
use App\Models\Services\ServiceTerm as ServiceTermRecord;
use App\Support\Contract\MayBeLeftOut;
use App\Support\PublicId;

/**
 * An extra service, as the API gives it (docs/design.md SVC-1, SVC-3, PAY-67): its terms with their
 * prices, who may take it, its grace, the tax class its lines are set apart in, and for a service that
 * hands out numbered units how many it has, how many are free and how many people wait for one. A unit
 * is free while it is neither retired, held nor asked by the service's waitlist. A caller who may not manage services is given only an offered service, with only the
 * terms it is offered on and never its tax class. Its units themselves, and where each is, are listed
 * under a permission of their own.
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
     * @param  ?string  $taxClassKey  The key of the tax class its lines are set apart in. Left out where its
     *                                lines are in the class of the type of line `serviceTerm`, and always to
     *                                a caller who may not manage services.
     * @param  bool  $offered  Whether it may be taken now.
     * @param  list<ServiceTerm>  $terms  The terms it is or was offered on, monthly first; to a caller who may
     *                                    not manage services, only those it is offered on now.
     * @param  ?int  $units  How many units it has that are not retired; null for a service that hands out
     *                       no numbered units.
     * @param  ?int  $freeUnits  How many of those may be taken now: neither retired nor held, less one for
     *                           each person on its waitlist in good standing; null for a service that hands
     *                           out no numbered units.
     * @param  ?int  $waitlistLength  How many people are on its waitlist, offered a unit or waiting; null for a
     *                                service that hands out no numbered units.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  \DateTimeInterface  $updatedAt  When it last changed.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public bool $numbered,
        public ServiceTakenBy $takenBy,
        public int $gracePeriodSeconds,
        #[MayBeLeftOut] public ?string $taxClassKey,
        public bool $offered,
        public array $terms,
        public ?int $units,
        public ?int $freeUnits,
        public ?int $waitlistLength,
        public \DateTimeInterface $createdAt,
        public \DateTimeInterface $updatedAt,
    ) {}

    /**
     * The answer for a service.
     *
     * @param  ServiceRecord  $service  The service, saved.
     * @param  list<ServiceTermRecord>  $terms  The terms it is answered with, monthly first.
     * @param  ?array{units: int, free: int, waiting: int}  $counts  Its units not retired, those free and
     *                                                               the people on its waitlist; null for a
     *                                                               service that hands out no numbered units.
     * @param  bool  $whole  Whether the caller may manage services, and so is told its tax class.
     */
    public static function of(ServiceRecord $service, array $terms, ?array $counts, bool $whole): self
    {
        return new self(
            $service->publicId(),
            $service->name,
            $service->numbered,
            $service->taken_by,
            $service->grace_period_seconds,
            $whole ? $service->tax_class_key : null,
            $service->offered,
            array_map(static fn (ServiceTermRecord $term): ServiceTerm => ServiceTerm::of($term), $terms),
            $counts['units'] ?? null,
            $counts['free'] ?? null,
            $counts['waiting'] ?? null,
            $service->created_at,
            $service->updated_at,
        );
    }
}
