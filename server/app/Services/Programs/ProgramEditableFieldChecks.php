<?php

declare(strict_types=1);

namespace App\Services\Programs;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Programs\InstructorEditableField;
use App\Models\People\ProfileField;
use App\Models\Programs\Program;
use App\Support\Api\Caller;
use App\Support\Programs\EditableFieldItem;
use App\Support\Refusal;

/**
 * What a caller may send as a program's list of the fields its instructors may set (docs/design.md EVT-1,
 * MEM-13, PRM-7): each of the organization's fields named in use, and each field added to the list asked
 * of the caller for every person, the permission that field's own set asks, since nobody gives what they
 * do not hold. A field the list holds already, or one removed, asks nothing more.
 */
final readonly class ProgramEditableFieldChecks
{
    /** The field of the input that sends the list. */
    public const string FIELD = ProgramEditableFields::FIELD;

    /**
     * @param  ProgramEditableFields  $fields  The lists as they stand.
     * @param  Authorizer  $permissions  Whether the caller holds, for every person, what a field's own set asks.
     */
    public function __construct(
        private ProgramEditableFields $fields,
        private Authorizer $permissions,
    ) {}

    /**
     * Check a list sent for a program, before anything is written: each organization's field in use, and
     * each field not on the program's list now asked of the caller.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  ?Program  $program  The program as it stands; null for one being made.
     * @param  list<EditableFieldItem>  $items  The list sent, each once.
     * @return list<array{0: EditableFieldItem, 1: ?int}>|Refusal Each item with the row key of its organization's
     *                                                            field; a refusal with code `unknownReference` naming the item's key for
     *                                                            an organization's field not in use, `permissionMissing` naming the field
     *                                                            and the permission for a field added that the caller may not set for
     *                                                            every person, the second factor where only their powers are not live,
     *                                                            or `unavailable` while the migration is pending.
     */
    public function checked(Caller $caller, ?Program $program, array $items): array|Refusal
    {
        if ($items !== [] && ! $this->fields->isThere()) {
            return new Refusal(RefusalCode::Unavailable, 'You can\'t choose the fields instructors can edit until the update finishes.', 'The migration that adds program_editable_fields is pending.');
        }
        $current = $program === null ? [] : array_map(static fn (EditableFieldItem $item): string => $item->identity(), $this->fields->getListsByProgram([$program->id])[$program->id] ?? []);
        $checked = [];
        foreach ($items as $index => $item) {
            $fieldKey = null;
            if ($item->field === InstructorEditableField::ProfileField) {
                $field = ProfileField::query()->where('key', (string) $item->profileFieldKey)->whereNull('retired_at')->first();
                if ($field === null) {
                    return new Refusal(RefusalCode::UnknownReference, 'That names nothing on record that is in use.', self::FIELD." names a field of the organization's that is not in use.", [self::FIELD.".{$index}.profileFieldKey" => 'No field in use has this key.']);
                }
                $fieldKey = $field->id;
            }
            if (! in_array($item->identity(), $current, true)) {
                $permission = $item->field->ownSetPermission();
                $held = $this->permissions->checkAllRecords($caller, $permission);
                if ($held !== true) {
                    return $held->code !== RefusalCode::PermissionMissing ? $held : new Refusal(
                        RefusalCode::PermissionMissing,
                        'You do not have permission to let instructors edit that field.',
                        'Adding '.$item->field->value.' to '.self::FIELD.' requires the permission '.$permission->value.' for every person, which the caller does not hold.',
                        [self::FIELD.".{$index}" => 'Needs the permission that sets this field for everyone.'],
                        permission: $permission,
                    );
                }
            }
            $checked[] = [$item, $fieldKey];
        }

        return $checked;
    }
}
