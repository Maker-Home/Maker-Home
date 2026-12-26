<?php

/*
 * Retiring a mailing list, ending a discount code and moving a published session are acts of their own (MSG-3,
 * PAY-17, EVT-12), each with its permission: `messages.mailingList.delete`, `money.discountCode.delete` and
 * `events.session.move`. Each was done by the record's change before, so whatever holds the change's permission
 * is given the act's, and whoever could do it still can: a role, a certification that carries permissions, and an
 * integration key. A permission held already is left as it is. The rows are written as the system's doing, so the
 * trail says so. A fresh install holds no permission yet when this runs, and changes nothing.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Models\Certifications\CertificationPermission;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Permissions\RolePermission;
use App\Support\Audit\Actor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const string CAUSE = 'migration:giveRetiringAListEndingACodeAndMovingASessionToTheRolesThatChangedThem';

    /**
     * Each act's permission, by the permission of the change that did it.
     *
     * @return array<string, Permission>
     */
    private static function acts(): array
    {
        return [
            Permission::MessagesMailingListEdit->value => Permission::MessagesMailingListDelete,
            Permission::MoneyDiscountCodeEdit->value => Permission::MoneyDiscountCodeDelete,
            Permission::EventsSessionEdit->value => Permission::EventsSessionMove,
        ];
    }

    /**
     * Give each role, certification and integration key that holds a change's permission the act's, where it does
     * not carry it yet.
     */
    public function up(): void
    {
        $roles = [];
        foreach (DB::table('role_permissions')->get(['role_id', 'permission']) as $row) {
            $roles[(int) $row->role_id][] = (string) $row->permission;
        }
        $certifications = [];
        foreach (DB::table('certification_permissions')->get(['certification_id', 'permission']) as $row) {
            $certifications[(int) $row->certification_id][] = (string) $row->permission;
        }
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, static function () use ($roles, $certifications): void {
            foreach ($roles as $roleId => $permissions) {
                foreach (self::missing($permissions) as $act) {
                    (new RolePermission(['role_id' => $roleId, 'permission' => $act]))->save();
                }
            }
            foreach ($certifications as $certificationId => $permissions) {
                foreach (self::missing($permissions) as $act) {
                    (new CertificationPermission(['certification_id' => $certificationId, 'permission' => $act]))->save();
                }
            }
            foreach ((new IntegrationKey)->newQuery()->orderBy('id')->get() as $key) {
                $acts = self::missing($key->permissions);
                if ($acts !== []) {
                    $key->permissions = [...$key->permissions, ...$acts];
                    $key->save();
                }
            }
        });
    }

    /**
     * The acts' permissions a holder of these lacks: each whose change's permission it holds.
     *
     * @param  list<string>  $permissions
     * @return list<string>
     */
    private static function missing(array $permissions): array
    {
        $missing = [];
        foreach (self::acts() as $change => $act) {
            if (in_array($change, $permissions, true) && ! in_array($act->value, $permissions, true)) {
                $missing[] = $act->value;
            }
        }

        return $missing;
    }
};
