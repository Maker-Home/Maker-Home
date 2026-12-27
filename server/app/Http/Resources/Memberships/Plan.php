<?php

declare(strict_types=1);

namespace App\Http\Resources\Memberships;

use App\Enums\Memberships\PlanTerm;
use App\Http\Resources\Hours\HoursPeriod;
use App\Http\Resources\Reference;
use App\Models\Areas\Area;
use App\Models\Memberships\Plan as PlanRecord;
use App\Models\Programs\Program;
use App\Services\Memberships\PlanAccessLimits;
use App\Services\Memberships\PlanResources;
use App\Support\Contract\AtMost;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\Hours\WeeklyHours;
use App\Support\PublicId;

/**
 * A plan, as the API gives it (MEM-3, ACC-16, MEM-24), the areas it grants, its hours and the
 * program its first term starts after among it.
 * What a plan grants in another part is added with that part. Built by {@see PlanResources}.
 */
#[Example(['id' => 'Bs5kD8tL', 'name' => 'Individual', 'term' => 'monthly', 'peopleCovered' => 1, 'gracePeriodSeconds' => 604800, 'needsApproval' => false, 'publicCanBuy' => true, 'description' => 'Round-the-clock access to every shop for one member.', 'createdAt' => '2030-01-15T14:05:00Z', 'updatedAt' => '2030-03-02T19:40:00Z'])]
final readonly class Plan
{
    /**
     * @param  PublicId  $id  The plan's id.
     * @param  string  $name  Its name.
     * @param  Money  $price  The price for one term.
     * @param  PlanTerm  $term  The term.
     * @param  int  $peopleCovered  How many people the plan covers.
     * @param  int  $gracePeriodSeconds  How long past the paid-through date a membership on this plan is in grace.
     * @param  bool  $needsApproval  Whether an admin approves a membership on this plan before it starts (MEM-5).
     * @param  bool  $publicCanBuy  Whether the public can buy it. Where false, only admins assign it.
     * @param  ?string  $description  What it is and who it is for, as plain text with its line breaks; null for none.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  \DateTimeInterface  $updatedAt  When it last changed.
     * @param  list<Reference>  $areas  The areas a membership on the plan lets its people into, by name; empty for every area. An area granted covers every area inside it and every tool in them, and lets the person through the areas above it on the way in. An area granted and retired later stays named here, so a plan whose areas are all retired grants no area. These limits bind a membership: a session's registration and a session pass keep to their session's window, and never to an area's hours.
     * @param  ?Reference  $firstTermStartsAfterProgram  The program a new member's first term starts after: their first term, and the day they are paid through, count from the day they complete it, or from the day the limit on the first term's start runs out, whichever is first (MEM-24). Null for none.
     * @param  list<HoursPeriod>  $hours  The weekly hours a membership on the plan lets its people in, Monday first, then by the time each period opens; empty for every hour. Times are wall-clock in the organization's time zone, `24:00` is the end of the day, and a period past midnight is two. An area's own hours hold beside these.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public Money $price,
        public PlanTerm $term,
        public int $peopleCovered,
        public int $gracePeriodSeconds,
        public bool $needsApproval,
        public bool $publicCanBuy,
        public ?string $description,
        public \DateTimeInterface $createdAt,
        public \DateTimeInterface $updatedAt,
        #[References('area')] #[AtMost(PlanAccessLimits::MOST_AREAS)] public array $areas,
        #[AtMost(WeeklyHours::MOST)] public array $hours,
        #[References('program')] public ?Reference $firstTermStartsAfterProgram,
    ) {}

    /**
     * The answer for a plan, what it grants read already.
     *
     * @param  PlanRecord  $plan  The plan, saved.
     * @param  list<Area>  $areas  The areas it grants, by name; none for every area.
     * @param  ?WeeklyHours  $hours  Its hours; null or none for every hour.
     * @param  ?Program  $firstTermProgram  The program its first term starts after; null for none.
     */
    public static function of(PlanRecord $plan, array $areas, ?WeeklyHours $hours, ?Program $firstTermProgram): self
    {
        return new self(
            $plan->publicId(),
            $plan->name,
            Money::of($plan->price()),
            $plan->term,
            $plan->people_covered,
            $plan->grace_period_seconds,
            $plan->needs_approval,
            $plan->public_can_buy,
            $plan->description,
            $plan->created_at,
            $plan->updated_at,
            array_map(static fn (Area $area): Reference => Reference::of($area), $areas),
            HoursPeriod::list($hours),
            $firstTermProgram === null ? null : Reference::of($firstTermProgram),
        );
    }
}
