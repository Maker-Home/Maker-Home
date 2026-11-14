<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Services\Settings\SettingsStore;
use App\Support\People\PersonMerge;
use App\Support\Permissions\ShellAccessSettings;
use App\Support\Refusal;
use App\Support\SettingDeclaration;

/**
 * The list of who may have a shell on the server, for a merge (docs/design.md MEM-14, R73, OPS-31,
 * R132): it is keyed by person id, so a person on it who is merged into another record would be left
 * under an id that names nobody, and the person kept shown as not on it, though they still have the
 * shell. A merged person on the list is taken off it and the person kept put on, in place and in the
 * merge's transaction, through the settings' one path ({@see SettingsStore::patchAsStored()}): whether
 * the merged person is on it is read under the setting's lock, from the value as stored now, so another
 * admin's change to the list meanwhile stands and is never missed. Where the merged person is not on it
 * nothing is written.
 *
 * Moving the mark changes a system setting, so a merge that would move it is a system admin's, as a
 * change of the setting is (PRM-14, SEC-59, PRM-7): a caller who does not hold `system.setting.manage`
 * for every record is refused it, and a merge nobody calls for is not.
 */
final readonly class ShellAccessReferenceHolder implements PersonReferenceHolder
{
    /**
     * @param  SettingsStore  $store  Reads the list as stored now and changes it in place.
     * @param  PermissionAnswer  $permissions  Whether the caller may change system settings.
     */
    public function __construct(private SettingsStore $store, private PermissionAnswer $permissions) {}

    /**
     * Refused where the merged person is on the list and the caller does not hold `system.setting.manage`
     * for every record: with code `permissionMissing`, naming that permission, or the answer the
     * permissions part gives where the caller's roles give it and their powers are not live.
     *
     * @param  PersonMerge  $merge  The merge.
     *
     * @throws \LogicException When the setting is not declared.
     * @throws \RuntimeException When the list is stored encrypted and does not decrypt with the keys this
     *                           process holds.
     */
    #[\Override]
    public function refusalToMerge(PersonMerge $merge): ?Refusal
    {
        if ($merge->by === null || ! self::lists($this->store->storedValue($this->declaration()), $merge->from->public_id)) {
            return null;
        }
        $held = $this->permissions->holdsForEveryRecord($merge->by, Permission::SystemSettingManage);
        if ($held === true) {
            return null;
        }
        if ($held->code !== RefusalCode::PermissionMissing) {
            return $held;
        }

        return new Refusal(
            RefusalCode::PermissionMissing,
            'The record merged is on the list of who may have a shell on the server, a system setting, so a person who may change system settings merges them.',
            'A merge of a person on the setting shellAccessPersonIds moves them on it, which needs system.setting.manage (PRM-14).',
            permission: Permission::SystemSettingManage,
        );
    }

    /**
     * Put the person kept on the list in place of the person merged, where the merged person is on it as
     * stored now.
     *
     * @param  PersonMerge  $merge  The merge.
     *
     * @throws \LogicException When the setting is not declared, or the list refuses the change, which it
     *                         does only for an id stored before ids were checked that names nobody.
     */
    #[\Override]
    public function moveReferences(PersonMerge $merge): void
    {
        $from = $merge->from->public_id;
        $to = $merge->to->public_id;
        $patched = $this->store->patchAsStored(
            $this->declaration(),
            static fn (string|int|bool|array|\stdClass $listed): ?\stdClass => self::lists($listed, $from) ? (object) [$from => null, $to => true] : null,
        );
        if ($patched instanceof Refusal) {
            throw new \LogicException("The list of who may have a shell did not take the person kept: {$patched->devMessage}");
        }
    }

    /**
     * The setting's declaration.
     *
     * @throws \LogicException When it is not declared.
     */
    private function declaration(): SettingDeclaration
    {
        return $this->store->declared(ShellAccessSettings::PERSON_IDS)
            ?? throw new \LogicException('The setting of who may have a shell is declared by the permissions part.');
    }

    /**
     * Whether the list names a person.
     *
     * @param  string|int|bool|array<array-key, mixed>|\stdClass  $listed  The list as stored.
     * @param  string  $personId  The person's public id.
     */
    private static function lists(string|int|bool|array|\stdClass $listed, string $personId): bool
    {
        return $listed instanceof \stdClass && property_exists($listed, $personId);
    }
}
