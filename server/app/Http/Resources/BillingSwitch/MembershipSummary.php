<?php

declare(strict_types=1);

namespace App\Http\Resources\BillingSwitch;

use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\PublicId;

/** Enough of a membership to name it (MIG-16): its id, the person who holds it and its plan. */
#[Example(['id' => 'Bs5kD8tL'])]
final readonly class MembershipSummary
{
    /**
     * @param  PublicId  $id  The membership's id.
     * @param  Reference  $person  Who holds it.
     * @param  Reference  $plan  Its plan.
     */
    public function __construct(
        public PublicId $id,
        #[References('person')] public Reference $person,
        #[References('plan')] public Reference $plan,
    ) {}
}
