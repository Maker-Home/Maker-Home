<?php

/*
 * The six starting roles but the system admin read one person's referrals (docs/design.md PRM-3): each that
 * still has its starting key is given `members.personReferral.view`, beside `members.referral.view` that it
 * holds, where it does not hold it already, written through the record's audit path as the system's doing.
 * A role an admin made is not touched.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Models\Permissions\RolePermission;
use App\Support\Audit\Actor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:giveTheStartingRolesReadingOnePersonsReferrals';

    /** The permission given. */
    private const string PERMISSION = 'members.personReferral.view';

    /**
     * The starting keys of the roles given it.
     *
     * @var list<string>
     */
    private const array STARTING_KEYS = ['boardMember', 'membership', 'treasurer', 'events', 'communications', 'frontDesk'];

    /**
     * Give each starting role of the list the permission where it does not hold it, and pass by a role whose
     * starting key is gone.
     */
    public function up(): void
    {
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, function (): void {
            foreach (self::STARTING_KEYS as $startingKey) {
                $roleId = DB::table('roles')->where('starting_key', $startingKey)->value('id');
                if ($roleId === null) {
                    continue;
                }
                $held = DB::table('role_permissions')->where('role_id', $roleId)->where('permission', self::PERMISSION)->exists();
                if (! $held) {
                    (new RolePermission(['role_id' => (int) $roleId, 'permission' => self::PERMISSION]))->save();
                }
            }
        });
    }
};
