<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SignIn;

use App\Contracts\Authorizer;
use App\Contracts\People\SignInAddressConfirmations;
use App\Contracts\People\SignInAddressRepository;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\SignIn\ChangeSignInAddressForPersonRequest;
use App\Models\People\Person;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Change another person's sign-in address (MEM-20, MEM-21, SEC-16): an admin who
 * has checked a photo ID against the person in front of them records that it was seen, of what type and
 * by whom, and enters the new address. A message asks the new address to confirm, and nothing changes
 * until it is confirmed from there; then the change is recorded with the address it replaced, a notice
 * goes to that address and the person's other sign-in sessions end. This is also how a person with no
 * sign-in is given one. The answer is the same whether or not another record already signs in with the
 * address.
 *
 * For a person who holds a role the change belongs to a system admin: a caller who does not also hold
 * `system.globalAdmin` is refused with `roleHolder`, as the sign-in address rule answers, and it is
 * answered again at confirmation. Nobody changes their own address this way: a caller whose own record
 * the path names is refused with `ownRecord`, and changes it as their own, which tells the old address
 * and offers the undo.
 *
 * An integration key given the permission changes another person's address as an admin does, and the ID
 * check records the key as who saw it (API-22). A key acts within its maker's authority, so it is refused
 * its maker's own record as its maker is. Until the migration that keeps the key has run, a key is refused
 * as unavailable.
 */
final readonly class ChangeSignInAddressForPerson
{
    /**
     * @param  SignInAddressRepository  $signIns  Records the ID check.
     * @param  SignInAddressConfirmations  $confirmations  Asks the new address to confirm.
     * @param  ActedByCaller  $actors  The admin, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether an ID check keeps the key yet.
     * @param  Authorizer  $permissions  Whether the caller holds the global admin permission.
     */
    public function __construct(
        private SignInAddressRepository $signIns,
        private SignInAddressConfirmations $confirmations,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
        private Authorizer $permissions,
    ) {}

    /**
     * Record the ID check and ask the new address to confirm.
     *
     * @param  ChangeSignInAddressForPersonRequest  $request  The new address and the type of ID seen.
     * @param  Person  $personId  The person the path named.
     * @return ?Refusal A refusal with code `noCredential` for a caller who is neither a person nor a key,
     *                  `roleHolder` for a person who holds a role and a caller who is
     *                  not a system admin, `ownRecord` for the caller's own record or a key's maker's, or
     *                  `unavailable` when the new address cannot be asked now, or for a key while the update
     *                  that keeps it has not run.
     */
    public function __invoke(ChangeSignInAddressForPersonRequest $request, Person $personId): ?Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'change sign-in addresses', ['sign_in_address_checks.seen_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $bySystemAdmin = $this->permissions->checkAllRecords(Caller::of($request), Permission::SystemGlobalAdmin) === true;
        $refusal = $this->signIns->checkChangeForAnother($personId, $bySystemAdmin);
        if ($refusal !== null) {
            return $refusal;
        }
        $check = $this->signIns->recordIdCheck($personId, $request->idTypeSeen(), $by, $request->newAddress(), $bySystemAdmin);
        if ($check instanceof Refusal) {
            return $check;
        }
        $asked = $this->confirmations->requestConfirmation($personId, $request->newAddress(), $check);

        return $asked instanceof Refusal ? $asked : null;
    }
}
