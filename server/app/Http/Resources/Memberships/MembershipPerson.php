<?php

declare(strict_types=1);

namespace App\Http\Resources\Memberships;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Memberships\MembershipPersonState;
use App\Http\Resources\Reference;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\Memberships\PlanPersonView;
use App\Support\PublicId;

/**
 * A person on a plan beside its payer, as the API gives it (MEM-2): who they are,
 * the age group the payer added them in, and where they stand with their own sign-in. A child on the plan
 * who has not signed in yet comes in with the payer and is given no access card. It is part of the record of
 * the person the membership belongs to: the account class, which the payer and an admin who may see it read.
 */
#[Example(['ageBand' => 18, 'state' => 'signedIn'])]
final readonly class MembershipPerson implements PersonRecordResource
{
    /**
     * @param  Reference  $person  The person.
     * @param  ?int  $ageBand  The age the age group the payer added them in starts at (AGE-2); null for a person who came onto the plan otherwise, as by the import. It is never their age, which comes from a date of birth alone (AGE-1).
     * @param  MembershipPersonState  $state  Where they stand with their own sign-in.
     * @param  PublicId  $belongsTo  The person the membership belongs to now; not a field of the answer.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] #[References('person')] public Reference $person,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public ?int $ageBand,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] #[Derived] public MembershipPersonState $state,
        private PublicId $belongsTo,
    ) {}

    /**
     * The answer for a person on a plan.
     *
     * @param  PlanPersonView  $view  The person with their place.
     */
    public static function of(PlanPersonView $view): self
    {
        return new self(Reference::of($view->person), $view->ageBand, $view->state, $view->belongsTo);
    }

    /**
     * The person the membership belongs to now.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->belongsTo;
    }
}
