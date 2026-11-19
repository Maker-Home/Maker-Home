<?php

/*
 * The rename of a service to an item (2026_11_18_090101_rename_services_to_items) rewrote the permission
 * keys a role holds apart and left those an integration key was given: a key given one still holds the
 * old name, which no code knows. This rewrites each old name in `integration_keys.permissions` to its new
 * one, by the same map. Each name is matched whole, with its quotes, so a longer name that begins the
 * same is kept, and a key that holds no old name is not written. The other permissions of a key, and
 * their order, are kept.
 *
 * The two columns that store a permission key are a role's held apart, which the rename rewrote, and an
 * integration key's, which this rewrites. The rename writes one audit entry, as the system's doing, that
 * names each old key with its new one. Run again, it finds nothing left to rename and writes no second
 * entry. It names the old names as plain strings.
 */

declare(strict_types=1);

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Services\Audit\AuditPath;
use App\Support\Audit\Actor;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** What the trail names as the cause. */
    private const string CAUSE = 'migration:itemsPermissionsOfKeys';

    /** The migration's name, which its entry is filed under. */
    private const string NAME = '2026_11_18_478101_rename_the_items_permissions_held_by_integration_keys';

    /** The permission keys, old to new, as the rename of a service to an item maps them. */
    private const array PERMISSIONS = [
        'members.serviceHolding.view' => 'members.recurringItem.view',
        'members.serviceHolding.list' => 'members.recurringItem.list',
        'members.serviceHolding.take' => 'members.recurringItem.take',
        'members.serviceHolding.assign' => 'members.recurringItem.assign',
        'members.serviceUnit.view' => 'members.itemUnit.view',
        'members.serviceUnit.manage' => 'members.itemUnit.manage',
        'members.serviceWaitlist.join' => 'members.itemWaitlist.join',
        'members.serviceWaitlist.view' => 'members.itemWaitlist.view',
        'members.serviceWaitlist.leave' => 'members.itemWaitlist.leave',
        'money.service.manage' => 'money.item.manage',
    ];

    /**
     * Rewrite each old key an integration key holds to its new one, and write the rename's entry.
     */
    public function up(): void
    {
        foreach (self::PERMISSIONS as $old => $new) {
            DB::update('UPDATE integration_keys SET permissions = replace(permissions::text, ?, ?)::jsonb WHERE permissions::text LIKE ?', ['"'.$old.'"', '"'.$new.'"', '%"'.$old.'"%']);
        }

        $renamed = [];
        foreach (self::PERMISSIONS as $old => $new) {
            $renamed["permission.{$old}"] = [$old, $new];
        }
        $system = new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE);
        app(ActorContext::class)->actingAs($system, static fn (): bool => app(AuditPath::class)->recordRename(self::NAME, $renamed));
    }
};
