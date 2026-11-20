<?php

/*
 * Setting and removing an event's picture is a permission of its own, events.eventText.edit for a general
 * event and events.courseText.edit for a class, whose picture is its course's (docs/design.md EVT-11,
 * EVT-38), where events.event.manage gave both before. So nobody loses a picture, every integration key given
 * events.event.manage, and every role that carries it by name, is given both beside it. A role that holds the
 * old one by its level in events holds the new ones by that level as well, and is not written. A
 * certification is not written: the catalogue puts all three at a level, so a certification holds them by
 * its level and carries none of them by name. The other permissions of a key, and their order, are kept,
 * and the new ones go after them in the catalogue's order. Each change is a write of the record through the
 * audit path, as the system's doing. Run again, it finds each given already and writes nothing. It names the
 * permissions as plain strings.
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
    private const string CAUSE = 'migration:pictureTextPermissions';

    /** The permission that gave setting a picture. */
    private const string MANAGING = 'events.event.manage';

    /**
     * The permissions that give it now, in the catalogue's order.
     *
     * @var list<string>
     */
    private const array GIVEN = ['events.eventText.edit', 'events.courseText.edit'];

    /**
     * Give each new permission to each key and each role that carries the old one by name and not the new one.
     */
    public function up(): void
    {
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, static function (): void {
            foreach (self::GIVEN as $given) {
                foreach ((new IntegrationKey)->newQuery()->whereJsonContains('permissions', self::MANAGING)->whereJsonDoesntContain('permissions', $given)->orderBy('id')->lockForUpdate()->get() as $key) {
                    $key->permissions = [...$key->permissions, $given];
                    $key->save();
                }
                $holding = (new RolePermissionApart)->newQuery()->where('permission', $given)->pluck('role_id')->all();
                foreach ((new RolePermissionApart)->newQuery()->where('permission', self::MANAGING)->whereNotIn('role_id', $holding)->orderBy('id')->lockForUpdate()->get() as $row) {
                    (new RolePermissionApart)->newQuery()->create(['role_id' => $row->role_id, 'permission' => $given]);
                }
            }
        });
    }
};
