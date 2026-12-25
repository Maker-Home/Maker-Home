<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SignIn;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Http\Resources\SignIn\TemporaryPassword;
use App\Models\People\Person;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\SignInPages\TemporaryPasswords;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Set a temporary password for another person (SEC-69, SEC-20, SEC-21, AUD-9, NTF-9): the
 * server makes it and answers it this once, with when it ends; nothing answers it again. It replaces the
 * person's password and any earlier temporary one, ends every sign-in session of theirs and uses up their
 * unused links, and the person is told on every channel they have. Signing in with it leads straight to
 * the page that sets a new password, after the person's second factor where they have one, and setting
 * that ends it. It lasts the setting `temporaryPasswordDays`, and is refused as a wrong password after.
 * The trail records that it was set and by whom, never its value. Their personal tokens keep working.
 *
 * Nobody sets their own: the caller's own record is refused `ownRecord`. A person with no sign-in address is
 * refused `noSignInAddress`, and a system admin `systemAdminRecord`, since their sign-in is restored from
 * the server's command line. For a person who holds a permission through a role or a certification, a
 * caller who does not also hold `system.globalAdmin` is refused `roleHolder`. Its answer is a credential,
 * so a personal token and a key alone are refused it.
 */
final readonly class SetTemporaryPassword
{
    /**
     * @param  TemporaryPasswords  $temporaryPasswords  Sets it.
     * @param  ActedByCaller  $actors  The admin who sets it.
     * @param  Authorizer  $permissions  Whether the caller holds the global admin permission.
     */
    public function __construct(
        private TemporaryPasswords $temporaryPasswords,
        private ActedByCaller $actors,
        private Authorizer $permissions,
    ) {}

    /**
     * Set it.
     *
     * @param  Request  $request  The call, which carries no input.
     * @param  Person  $personId  The person the path named.
     * @return TemporaryPassword|Refusal A refusal with code `noCredential` for a caller who is neither a person nor
     *                                   a key, or `ownRecord`, `noSignInAddress`, `systemAdminRecord` or `roleHolder`.
     */
    public function __invoke(Request $request, Person $personId): TemporaryPassword|Refusal
    {
        $caller = Caller::of($request);
        $by = $this->actors->of($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $bySystemAdmin = $this->permissions->checkAllRecords($caller, Permission::SystemGlobalAdmin) === true;
        $made = $this->temporaryPasswords->set($personId, $by, $bySystemAdmin);

        return $made instanceof Refusal ? $made : TemporaryPassword::of($made);
    }
}
