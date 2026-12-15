<?php

declare(strict_types=1);

namespace App\Support\Memberships;

use App\Enums\Memberships\PlanTerm;
use App\Support\Hours\WeeklyHours;

/**
 * The facts of a plan to be made (docs/design.md MEM-3, MEM-24).
 */
final readonly class NewPlan
{
    /**
     * @param  string  $name  Its name, as the organization calls it.
     * @param  Money  $price  The price for one term.
     * @param  PlanTerm  $term  The term.
     * @param  int  $peopleCovered  How many people one membership on it covers, 1 or more.
     * @param  int  $gracePeriodSeconds  How long past the last paid day a membership is in grace.
     * @param  bool  $needsApproval  Whether an admin approves a membership before it starts (MEM-5).
     * @param  bool  $publicCanBuy  Whether the public can buy it; otherwise only admins assign it.
     * @param  ?string  $description  What it is and who it is for, as plain text; null for none.
     * @param  list<string>  $areaIds  The public ids of the areas it grants; none for every area (ACC-16).
     * @param  ?WeeklyHours  $hours  Its hours, checked; null, or none, for every hour.
     * @param  ?string  $firstTermProgramId  The public id of the program its first term starts after, as sent; null for none (MEM-24).
     */
    public function __construct(
        public string $name,
        public Money $price,
        public PlanTerm $term,
        public int $peopleCovered,
        public int $gracePeriodSeconds,
        public bool $needsApproval,
        public bool $publicCanBuy,
        public ?string $description = null,
        public array $areaIds = [],
        public ?WeeklyHours $hours = null,
        public ?string $firstTermProgramId = null,
    ) {}
}
