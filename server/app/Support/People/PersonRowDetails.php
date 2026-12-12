<?php

declare(strict_types=1);

namespace App\Support\People;

use App\Http\Resources\Reference;
use App\Models\People\ContactPoint;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Models\People\Suspension;
use App\Services\People\PersonViews;

/**
 * What an answer says of one person beyond their standing, read for a whole page of people at once
 * ({@see PersonViews}): each fact read once for the page, so a page costs the same however many people it
 * holds. It is never kept beyond the read that made it, and nothing in it is stored.
 */
final readonly class PersonRowDetails
{
    /**
     * @param  ?ContactPoint  $messageEmail  The address they set for their messages, confirmed or not; null for none.
     * @param  ?ContactPoint  $sentTo  The address messages go to; null for none.
     * @param  ?ContactPoint  $phone  Their number for messages; null for none.
     * @param  list<ReachablePoint>  $chatAccounts  Their chat accounts, each as a way to reach them.
     * @param  list<UnlinkedChatAccountView>  $unlinkedChatAccounts  The accounts an admin untied from them.
     * @param  list<GuardianView>  $guardians  Their guardians whose mention the caller is given, each with the ways to reach them.
     * @param  list<Person>  $children  The children they are a guardian of whose mention the caller is given.
     * @param  bool  $inChargeElsewhere  Whether an import source is in charge of their details.
     * @param  ?\DateTimeImmutable  $lastBroughtAt  When that source last brought them; null where none has or none is in charge.
     * @param  ?ContactPoint  $signIn  Their sign-in address; null for none.
     * @param  bool  $secondFactorSetUp  Whether they have a second factor set up.
     * @param  ?Household  $household  The household they are in; null for none.
     * @param  ?Suspension  $suspension  The suspension that holds now; null for none.
     * @param  ?Person  $suspendedBy  The person who made it; null where none did.
     * @param  ?Reference  $suspendedByKey  The integration key that made it; null where none did.
     */
    public function __construct(
        public ?ContactPoint $messageEmail,
        public ?ContactPoint $sentTo,
        public ?ContactPoint $phone,
        public array $chatAccounts,
        public array $unlinkedChatAccounts,
        public array $guardians,
        public array $children,
        public bool $inChargeElsewhere,
        public ?\DateTimeImmutable $lastBroughtAt,
        public ?ContactPoint $signIn,
        public bool $secondFactorSetUp,
        public ?Household $household,
        public ?Suspension $suspension,
        public ?Person $suspendedBy,
        public ?Reference $suspendedByKey,
    ) {}
}
