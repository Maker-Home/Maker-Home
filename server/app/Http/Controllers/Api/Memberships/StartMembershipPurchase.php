<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Contracts\Authorizer;
use App\Contracts\RateLimits\FailureLimit;
use App\Enums\Catalogue\Permission;
use App\Enums\Purchases\PurchaseSubjectType;
use App\Enums\Purchases\PurchaseType;
use App\Http\Requests\Memberships\StartMembershipPurchaseRequest;
use App\Http\Resources\Purchases\PurchaseStarted;
use App\Models\Memberships\Plan;
use App\Models\Purchases\Purchase;
use App\Services\Joining\MembershipJoins;
use App\Services\Permissions\RecordPermissions;
use App\Services\Purchases\PurchaseCallers;
use App\Services\Purchases\Purchases;
use App\Support\Api\Caller;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\Purchases\PurchaseReplacement;
use App\Support\Refusal;

/**
 * Start to join online on a plan (docs/design.md MEM-4, D224): the join form calls it once the person has
 * chosen a plan and, where they are not on record, typed their details. It answers a purchase of the
 * plan's first term and its secret, given this once; the form then has each agreement the purchase asks
 * read and signed, with `signPurchaseAgreement`, and pays it with `startPurchaseCheckout`. The card entered
 * is saved for the renewals. Nothing of a person is made until the payment succeeds.
 *
 * A visitor with no record sends their legal name, email and date of birth, and may send a display name,
 * a phone, a postal address and an emergency contact. A person on record, signed in or on a screen handed over to them,
 * sends nothing and joins as themselves, but for their date of birth where their record holds none, which
 * is then asked of them and written to their record once paid; they sign the agreements on their own
 * record with `signAgreement`. This asks `members.joining.mine.create` of them for their own record. Only a plan
 * the public can buy, and that needs no approval, is joined online. The plan is judged first, as its read
 * judges it: a caller without `members.plan.view` is refused any other naming that permission, and one who
 * holds it is answered that the plan is not found, since it is not joined online.
 *
 * Opening a purchase cancels no other by itself, so a stranger who types an address stops no joining of
 * its owner (SEC-13). A visitor who goes back sends `replacementFor`, the id and the secret of the
 * purchase of the same plan they started before, and that one is canceled first; a buyer signed in has
 * their own open purchases of the plan canceled. Either stays open where the new one is refused, and one
 * whose charge is not settled refuses `paymentUnderWay`. A wrong secret is answered as a purchase that
 * does not exist, written as a refused credential against the caller's address, and counted once, as a
 * failure of the class by the rate limit step.
 *
 * An email on file is refused `accountExists` before anything is made: the form then offers to sign the
 * person in, with a password or a link, and they join as themselves. So the form tells whoever types an
 * address that it is on file, which D224 accepts for joining alone. Every call is counted against the
 * caller by a setting of its own, whatever it answers, the email typed is counted as a target under the
 * count every mail to a typed address shares, and each address on file is written as a refused credential
 * against the caller's address and counted once, as a failure of the class by the rate limit step: together
 * these hold how many addresses one caller can try. A person
 * under 18 is refused `guardianNeeded`, since a guardian signs for them, and joins at the space.
 *
 * Anyone who joins may send the referral code they were given. It is kept with the purchase, never answered
 * and never refused, so the answer says nothing of whether it belongs to anyone; once the join is paid, it is
 * recorded as a referral where every rule of a referral holds (REF-1).
 */
final readonly class StartMembershipPurchase
{
    /**
     * @param  MembershipJoins  $joins  Starts it.
     * @param  PurchaseCallers  $callers  The person calling, the caller's address, and the earlier purchase's secret.
     * @param  Purchases  $purchases  The earlier purchase named.
     * @param  FailureLimit  $failures  Records an earlier purchase named that does not exist.
     * @param  Authorizer  $permissions  Whether a person on record may join as themselves.
     */
    public function __construct(
        private MembershipJoins $joins,
        private PurchaseCallers $callers,
        private Purchases $purchases,
        private FailureLimit $failures,
        private Authorizer $permissions,
    ) {}

    /**
     * Start it.
     *
     * @param  StartMembershipPurchaseRequest  $request  What a visitor typed, or nothing.
     * @param  Plan  $planId  The plan the path named.
     * @return PurchaseStarted|Refusal|RefusalResponse A refusal with code `permissionMissing` naming
     *                                                 `members.plan.view` for a plan not joined online, to
     *                                                 a caller without it; `notFound` for such a plan to
     *                                                 one who holds it, or for an earlier purchase named with a
     *                                                 secret that is not its own; `invalidArgument` for a
     *                                                 visitor's field missing, any field but a date of
     *                                                 birth sent by a person on record, a date of birth
     *                                                 left out where their record holds none or sent
     *                                                 where it holds one, or an earlier purchase of
     *                                                 another plan; what the permission function
     *                                                 answers for a person on record whose credential
     *                                                 may not join them, such as a hand-over issued for
     *                                                 another; `paymentUnderWay` while an earlier
     *                                                 purchase's charge is not settled;
     *                                                 `accountExists`, `alreadyMember`,
     *                                                 `stillDependedOn`, `guardianNeeded`, `overLimit`,
     *                                                 `priceUnavailable` and `currencyRefused`.
     */
    public function __invoke(StartMembershipPurchaseRequest $request, Plan $planId): PurchaseStarted|Refusal|RefusalResponse
    {
        if (! MembershipJoins::joinsOnline($planId)) {
            return $this->permissions->checkOperation(Caller::of($request), Permission::MembersPlanView) === true ? StandardRefusals::notFound() : RecordPermissions::notPermitted($request, Permission::MembersPlanView);
        }
        $person = $this->callers->personOf($request);
        $address = $this->callers->addressOf($request);
        if ($person !== null) {
            $sent = $request->sentByVisitorAlone();
            if ($sent !== []) {
                return StandardRefusals::invalidArgument(array_fill_keys($sent, 'A person on record joins as themselves and sends nothing.'), 'A caller who names a person joins as that person, with an empty body.');
            }
            $allowed = $this->permissions->checkRecord(Caller::of($request), Permission::MembersJoiningMineCreate, $person);
            if ($allowed instanceof Refusal) {
                return $allowed;
            }
            $dateOfBirth = $request->dateOfBirth();
            if ($person->date_of_birth === null && $dateOfBirth === null) {
                return StandardRefusals::invalidArgument(['dateOfBirth' => 'Give your date of birth to join.'], 'The person\'s record holds no date of birth, so they send one.');
            }
            if ($person->date_of_birth !== null && $dateOfBirth !== null) {
                return StandardRefusals::invalidArgument(['dateOfBirth' => 'Your date of birth is on your record already, so it is not sent.'], 'The person\'s record holds a date of birth.');
            }
            $signedIn = Caller::of($request)->signedInPersonId()?->value === $person->public_id;
            $started = $this->joins->start($planId, $person, null, $address, buyerSignedIn: $signedIn, buyerDateOfBirth: $dateOfBirth, referralCode: $request->referralCode());
        } else {
            $visitor = $request->visitor();
            if ($visitor === null) {
                return StandardRefusals::invalidArgument($request->missingFields(), 'A visitor sends legalName, email and dateOfBirth.');
            }
            $replacing = $request->replacementFor();
            $earlier = $replacing === null ? null : $this->earlier($request, $replacing, $planId);
            if ($earlier instanceof Refusal) {
                return $earlier;
            }
            $started = $this->joins->start($planId, null, $visitor, $address, $earlier, referralCode: $request->referralCode());
        }

        return $started instanceof Refusal || $started instanceof RefusalResponse ? $started : PurchaseStarted::of($started);
    }

    /**
     * The earlier purchase the caller named, once its secret is proven and it is shown to be of this plan.
     *
     * @param  StartMembershipPurchaseRequest  $request  The call.
     * @param  PurchaseReplacement  $replacing  What was sent.
     * @param  Plan  $plan  The plan joined now.
     * @return Purchase|Refusal A refusal with code `notFound` for a purchase that does not exist or a
     *                          secret not its own, each recorded; `invalidArgument` for a purchase of anything
     *                          but this plan.
     */
    private function earlier(StartMembershipPurchaseRequest $request, PurchaseReplacement $replacing, Plan $plan): Purchase|Refusal
    {
        $purchase = $this->purchases->find($replacing->purchaseId);
        if ($purchase === null) {
            $this->failures->recordRefusedCredential($this->callers->addressOf($request));

            return StandardRefusals::notFound();
        }
        $proven = $this->callers->proven($request, $purchase, $replacing->secret);
        if ($proven instanceof Refusal) {
            return $proven;
        }
        if ($purchase->type !== PurchaseType::Membership || $purchase->subject_type !== PurchaseSubjectType::Plan || $purchase->subject_reference !== $plan->public_id) {
            return StandardRefusals::invalidArgument(['replacementFor.purchaseId' => 'That purchase is not of this plan, so it is not replaced.'], 'The purchase replaced is not a membership purchase of the plan the path names.');
        }

        return $purchase;
    }
}
