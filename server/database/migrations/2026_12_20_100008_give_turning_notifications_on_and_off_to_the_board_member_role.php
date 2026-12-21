<?php

/*
 * The Board member starting role of a system already installed is given turning a notification on and
 * off, messages.notification.enable and messages.notification.disable, as a fresh install gives it
 * (docs/design.md NTF-1, PRM-3). The role is found by the key it was made with (roles.starting_key),
 * whatever an admin has since called it. A permission it carries already is left as it is. The rows are
 * written as the system's doing, so the trail says so. A fresh install has no role yet when this runs,
 * and changes nothing.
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
    private const string STARTING_KEY = 'boardMember';

    private const string CAUSE = 'migration:giveTurningNotificationsOnAndOffToTheBoardMemberRole';

    /**
     * Give the Board member role, where the system has one, the two permissions it does not carry yet.
     */
    public function up(): void
    {
        $roleId = DB::table('roles')->where('starting_key', self::STARTING_KEY)->value('id');
        if ($roleId === null) {
            return;
        }
        $held = DB::table('role_permissions')->where('role_id', $roleId)->pluck('permission')->all();
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, static function () use ($roleId, $held): void {
            foreach ([Permission::MessagesNotificationEnable, Permission::MessagesNotificationDisable] as $permission) {
                if (! in_array($permission->value, $held, true)) {
                    (new RolePermission(['role_id' => (int) $roleId, 'permission' => $permission->value]))->save();
                }
            }
        });
    }
};
