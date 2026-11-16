<?php

declare(strict_types=1);

namespace App\Support\Memberships;

use App\Enums\Memberships\PlanTerm;

/**
 * A change to a plan (docs/design.md MEM-3): each fact given is changed, and each left null is kept. The
 * description, which may be none, is changed where `changesDescription` says so.
 */
final readonly class PlanChange
{
    /**
     * @param  ?string  $name  A new name.
     * @param  ?Money  $price  A new price for one term.
     * @param  ?PlanTerm  $term  A new term.
     * @param  ?int  $peopleCovered  How many people it now covers.
     * @param  ?int  $gracePeriodSeconds  A new grace period.
     * @param  ?bool  $needsApproval  Whether it now needs an admin's approval.
     * @param  ?bool  $publicCanBuy  Whether the public can now buy it.
     * @param  bool  $changesDescription  Whether the description changes, to a text or to none.
     * @param  ?string  $description  The new description, or null for none; read only where it changes.
     */
    public function __construct(
        public ?string $name = null,
        public ?Money $price = null,
        public ?PlanTerm $term = null,
        public ?int $peopleCovered = null,
        public ?int $gracePeriodSeconds = null,
        public ?bool $needsApproval = null,
        public ?bool $publicCanBuy = null,
        public bool $changesDescription = false,
        public ?string $description = null,
    ) {}
}
