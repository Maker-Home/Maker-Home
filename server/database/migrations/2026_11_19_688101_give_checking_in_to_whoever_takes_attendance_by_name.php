<?php

/*
 * Checking a person in, finding one by a typed name and making a waiver request at check-in are a
 * permission of their own, events.checkIn.make (docs/design.md EVT-9, HW-11), where events.attendance.take
 * gave them before. So nobody loses a check-in, every integration key given events.attendance.take, and
 * every role that carries it by name, is given events.checkIn.make beside it. A role that holds the old
 * one by its level in events holds the new one by that level as well, and is not written. The other
 * permissions of a key, and their order, are kept, and the new one goes after them. Each change is a write
 * of the record through the audit path, as the system's doing. Run again, it finds each given already and
 * writes nothing. It names both permissions as plain strings.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Permissions\RolePermissionApart;
use App\Support\Audit\Actor;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:checkInPermission';

    /** The permission that gave checking in. */
    private const string TAKING = 'events.attendance.take';

    /** The permission that gives it now. */
    private const string CHECKING_IN = 'events.checkIn.make';

    /**
     * Give the new permission to each key and each role that carries the old one by name.
     */
    public function up(): void
    {
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, static function (): void {
            foreach ((new IntegrationKey)->newQuery()->whereJsonContains('permissions', self::TAKING)->whereJsonDoesntContain('permissions', self::CHECKING_IN)->orderBy('id')->lockForUpdate()->get() as $key) {
                $key->permissions = [...$key->permissions, self::CHECKING_IN];
                $key->save();
            }
            $given = (new RolePermissionApart)->newQuery()->where('permission', self::CHECKING_IN)->pluck('role_id')->all();
            foreach ((new RolePermissionApart)->newQuery()->where('permission', self::TAKING)->whereNotIn('role_id', $given)->orderBy('id')->lockForUpdate()->get() as $row) {
                (new RolePermissionApart)->newQuery()->create(['role_id' => $row->role_id, 'permission' => self::CHECKING_IN]);
            }
        });
    }
};
