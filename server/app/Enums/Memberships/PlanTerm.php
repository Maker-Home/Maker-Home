<?php

declare(strict_types=1);

namespace App\Enums\Memberships;

/**
 * How long one paid term of a plan is (docs/design.md MEM-3).
 */
enum PlanTerm: string
{
    case Monthly = 'monthly';
    case Yearly = 'yearly';
}
