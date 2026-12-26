<?php

/*
 * Retiring a mailing list, ending a discount code and moving a published session are acts of their own (MSG-3,
 * PAY-17, EVT-12), each with its permission: `messages.mailingList.delete`, `money.discountCode.delete` and
 * `events.session.move`. Each was done by the record's change before, so each role that holds the change's
 * permission is given the act's, and whoever could do it still can. A permission a role carries already is left
 * as it is. The rows are written as the system's doing, so the trail says so. A fresh install has no role yet
 * when this runs, and changes nothing.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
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
     * Give each role that holds a change's permission the act's, where it does not carry it yet.
     */
    public function up(): void
    {
        $held = [];
        foreach (DB::table('role_permissions')->get(['role_id', 'permission']) as $row) {
            $held[(int) $row->role_id][] = (string) $row->permission;
        }
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, static function () use ($held): void {
            foreach ($held as $roleId => $permissions) {
                foreach (self::acts() as $change => $act) {
                    if (in_array($change, $permissions, true) && ! in_array($act->value, $permissions, true)) {
                        (new RolePermission(['role_id' => $roleId, 'permission' => $act->value]))->save();
                    }
                }
            }
        });
    }
};
