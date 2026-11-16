<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Memberships\StartMembershipPurchaseRequest;
use App\Http\Resources\Purchases\PurchaseStarted;
use App\Models\Memberships\Plan;
use App\Services\Joining\MembershipJoins;
use App\Services\Purchases\PurchaseCallers;
use App\Support\Api\Caller;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Start to join online on a plan (docs/design.md MEM-4, D224): the join form calls it once the person has
 * chosen a plan and, where they are not on record, typed their details. It answers a purchase of the
 * plan's first term and its secret, given this once; the form then has each agreement the purchase asks
 * read and signed, with `signPurchaseAgreement`, and pays it with `startPurchaseCheckout`. The card entered
 * is saved for the renewals. Nothing of a person is made until the payment succeeds.
 *
 * A visitor with no record sends their name, email and date of birth, and may send a phone, a postal
 * address and an emergency contact. A person on record, signed in or on a screen handed over to them,
 * sends nothing and joins as themselves, and signs the agreements on their own record with `signAgreement`;
 * this asks `members.joining.own` of them for their own record. Only a plan the public can buy, and that
 * needs no approval, is joined online: any other is answered as a plan that does not exist.
 *
 * An email on file is refused `accountExists` before anything is made: the form then offers to sign the
 * person in, with a password or a link, and they join as themselves. So the form tells whoever types an
 * address that it is on file, which D224 accepts for joining alone. Every call is counted against the
 * caller by a setting of its own, whatever it answers, the email typed is counted as a target under the
 * count every mail to a typed address shares, and each address on file is counted against the caller's
 * address as a refused credential: together these hold how many addresses one caller can try. A visitor
 * under 18 is refused `guardianNeeded`, since a guardian signs for them, and joins at the space.
 */
final readonly class StartMembershipPurchase
{
    /**
     * @param  MembershipJoins  $joins  Starts it.
     * @param  PurchaseCallers  $callers  The person calling and the caller's address.
     * @param  PermissionAnswer  $permissions  Whether a person on record may join as themselves.
     */
    public function __construct(
        private MembershipJoins $joins,
        private PurchaseCallers $callers,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * Start it.
     *
     * @param  StartMembershipPurchaseRequest  $request  What a visitor typed, or nothing.
     * @param  Plan  $planId  The plan the path named.
     * @return PurchaseStarted|Refusal|RefusalResponse A refusal with code `notFound` for a plan not joined
     *                                                 online; `malformed` for a visitor's field missing,
     *                                                 or any field sent by a person on record; what the
     *                                                 permission function answers for a person on record
     *                                                 whose credential may not join them, such as a
     *                                                 hand-over issued for another; `accountExists`,
     *                                                 `alreadyMember`, `stillDependedOn`, `guardianNeeded`,
     *                                                 `overLimit`, `priceUnavailable` and
     *                                                 `currencyRefused`.
     */
    public function __invoke(StartMembershipPurchaseRequest $request, Plan $planId): PurchaseStarted|Refusal|RefusalResponse
    {
        if (! MembershipJoins::joinsOnline($planId)) {
            return StandardRefusals::notFound();
        }
        $person = $this->callers->personOf($request);
        $address = $this->callers->addressOf($request);
        if ($person !== null) {
            if ($request->sentAny()) {
                return StandardRefusals::malformed(['name' => 'A person on record joins as themselves and sends nothing.'], 'A caller who names a person joins as that person, with an empty body.');
            }
            $allowed = $this->permissions->forRecord(Caller::of($request), Permission::MembersJoiningOwn, $person);
            if ($allowed instanceof Refusal) {
                return $allowed;
            }
            $started = $this->joins->start($planId, $person, null, $address);
        } else {
            $visitor = $request->visitor();
            if ($visitor === null) {
                return StandardRefusals::malformed($request->missingFields(), 'A visitor sends name, email and dateOfBirth.');
            }
            $started = $this->joins->start($planId, null, $visitor, $address);
        }

        return $started instanceof Refusal || $started instanceof RefusalResponse ? $started : PurchaseStarted::of($started);
    }
}
