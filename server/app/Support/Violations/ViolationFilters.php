<?php

declare(strict_types=1);

namespace App\Support\Violations;

use App\Enums\Violations\ViolationStatus;

/**
 * Which violations the list of them keeps (docs/design.md VIO-10, ADM-1): each filter null or empty where it
 * keeps every one, the records named by their row keys once the list has found them.
 */
final readonly class ViolationFilters
{
    /**
     * @param  ?int  $personKey  Only this person's.
     * @param  ?int  $typeKey  Only of this type.
     * @param  list<ViolationStatus>  $statuses  Only those that stand in one of these ways now; empty for any.
     * @param  bool  $atThreshold  Only those of people whose points are at or over the suspension threshold now.
     * @param  ?\DateTimeImmutable  $occurredFrom  Only those that happened at or after this moment.
     * @param  ?\DateTimeImmutable  $occurredBefore  Only those that happened before this moment.
     * @param  ?int  $areaKey  Only those that name this area.
     * @param  ?int  $toolKey  Only those that name this tool.
     * @param  bool  $nothing  Whether a record a filter named is on no record, so the list holds nothing.
     */
    public function __construct(
        public ?int $personKey = null,
        public ?int $typeKey = null,
        public array $statuses = [],
        public bool $atThreshold = false,
        public ?\DateTimeImmutable $occurredFrom = null,
        public ?\DateTimeImmutable $occurredBefore = null,
        public ?int $areaKey = null,
        public ?int $toolKey = null,
        public bool $nothing = false,
    ) {}
}
