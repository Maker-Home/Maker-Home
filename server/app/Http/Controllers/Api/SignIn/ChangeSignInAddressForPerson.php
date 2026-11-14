<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SignIn;

use App\Contracts\People\SignInAddressConfirmations;
use App\Contracts\People\SignInAddresses;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\SignIn\ChangeSignInAddressForPersonRequest;
use App\Models\People\Person;
use App\Services\People\CallingPerson;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Change another person's sign-in address (docs/design.md MEM-20, MEM-21, SEC-16, D119): an admin who
 * has checked a photo ID against the person in front of them records that it was seen, of what kind and
 * by whom, and enters the new address. A message asks the new address to confirm, and nothing changes
 * until it is confirmed from there; then the change is recorded with the address it replaced, a notice
 * goes to that address and the person's other sign-in sessions end. This is also how a person with no
 * sign-in is given one. The answer is the same whether or not another record already signs in with the
 * address.
 *
 * For a person who holds a role the change belongs to a system admin: a caller who does not also hold
 * `system.globalAdmin` is refused with `roleHolder`, as the sign-in address rule answers, and it is
 * answered again at confirmation. Nobody changes their own address this way: a caller whose own record
 * the path names is refused with `ownRecord`, and changes it on the sign-in pages' security page, which
 * tells the old address and offers the undo.
 */
final readonly class ChangeSignInAddressForPerson
{
    /**
     * @param  SignInAddresses  $signIns  Records the ID check.
     * @param  SignInAddressConfirmations  $confirmations  Asks the new address to confirm.
     * @param  CallingPerson  $callers  The admin.
     * @param  PermissionAnswer  $permissions  Whether the caller holds the global admin permission.
     */
    public function __construct(
        private SignInAddresses $signIns,
        private SignInAddressConfirmations $confirmations,
        private CallingPerson $callers,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * Record the ID check and ask the new address to confirm.
     *
     * @param  ChangeSignInAddressForPersonRequest  $request  The new address and the kind of ID seen.
     * @param  Person  $personId  The person the path named.
     * @return ?Refusal A refusal with code `roleHolder` for a person who holds a role and a caller who is
     *                  not a system admin, `ownRecord` for the caller's own record, or `unavailable` when
     *                  the new address cannot be asked now.
     */
    public function __invoke(ChangeSignInAddressForPersonRequest $request, Person $personId): ?Refusal
    {
        $bySystemAdmin = $this->permissions->holdsForEveryRecord(Caller::of($request), Permission::SystemGlobalAdmin) === true;
        $refusal = $this->signIns->refusalForAnother($personId, $bySystemAdmin);
        if ($refusal !== null) {
            return $refusal;
        }
        $check = $this->signIns->recordIdSeen($personId, $request->idKindSeen(), $this->callers->of($request), $request->newAddress(), $bySystemAdmin);
        if ($check instanceof Refusal) {
            return $check;
        }
        $asked = $this->confirmations->ask($personId, $request->newAddress(), $check);

        return $asked instanceof Refusal ? $asked : null;
    }
}
