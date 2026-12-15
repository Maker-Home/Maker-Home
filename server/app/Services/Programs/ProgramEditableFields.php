<?php

declare(strict_types=1);

namespace App\Services\Programs;

use App\Contracts\People\RetiredProfileFieldUses;
use App\Contracts\Programs\ProgramFieldLists;
use App\Enums\Programs\InstructorEditableField;
use App\Models\People\ProfileField;
use App\Models\Programs\Program;
use App\Models\Programs\ProgramEditableField;
use App\Support\Programs\EditableFieldItem;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * A program's list of the fields its instructors may set for its students (docs/design.md EVT-1, MEM-13):
 * the one place it is written and read; what a caller may send is {@see ProgramEditableFieldChecks}'s. It
 * is sent whole and replaces the list; a program starts with none. A field of the organization's that is
 * retired is taken off every list in the same change ({@see handleFieldRetired()}), each removal audited as any
 * change of the list. Each row goes through the audit path. Until the list's migration has run, every
 * program lists none and nothing is written.
 */
final class ProgramEditableFields implements ProgramFieldLists, RetiredProfileFieldUses
{
    /** The most fields a program lists. */
    public const int MOST = 20;

    /** The field of the input that sends the list. */
    public const string FIELD = 'instructorEditableFields';

    /** Whether the table was found. */
    private bool $found = false;

    /**
     * @param  ConnectionResolverInterface  $connections  The database. Its default connection is asked at each call.
     */
    public function __construct(private readonly ConnectionResolverInterface $connections) {}

    /**
     * Write a program's list whole, inside the caller's transaction: each item kept at its place, each one
     * not sent removed, and each new one added. A row that does not change is not written.
     *
     * @param  Program  $program  The program, saved.
     * @param  list<array{0: EditableFieldItem, 1: ?int}>  $checked  The list, as {@see checked()} answered it.
     */
    public function set(Program $program, array $checked): void
    {
        if (! $this->isThere()) {
            return;
        }
        $identity = static fn (InstructorEditableField $field, ?int $fieldKey): string => $field->value.':'.($fieldKey ?? '');
        $wanted = [];
        foreach ($checked as $position => [$item, $fieldKey]) {
            $wanted[$identity($item->field, $fieldKey)] = [$item->field, $fieldKey, $position];
        }
        foreach (ProgramEditableField::query()->where('program_id', $program->id)->orderBy('id')->lockForUpdate()->get()->all() as $row) {
            $key = $identity($row->field, $row->profile_field_id);
            if (! isset($wanted[$key])) {
                $row->delete();

                continue;
            }
            $row->position = $wanted[$key][2];
            if ($row->isDirty()) {
                $row->save();
            }
            unset($wanted[$key]);
        }
        foreach ($wanted as [$field, $fieldKey, $position]) {
            (new ProgramEditableField(['program_id' => $program->id, 'field' => $field, 'profile_field_id' => $fieldKey, 'position' => $position]))->save();
        }
    }

    /**
     * Each program's list, in its order, the organization's fields by their keys: one statement however many.
     *
     * @param  list<int>  $programKeys  The programs' row keys.
     * @return array<int, list<EditableFieldItem>> By the program's row key; a program that lists none is left out.
     */
    #[\Override]
    public function getListsByProgram(array $programKeys): array
    {
        if ($programKeys === [] || ! $this->isThere()) {
            return [];
        }
        $rows = ProgramEditableField::query()
            ->leftJoin('profile_fields', 'profile_fields.id', '=', 'program_editable_fields.profile_field_id')
            ->whereIn('program_editable_fields.program_id', array_values(array_unique($programKeys)))
            ->orderBy('program_editable_fields.program_id')->orderBy('program_editable_fields.position')->orderBy('program_editable_fields.id')
            ->get(['program_editable_fields.program_id', 'program_editable_fields.field', 'profile_fields.key as profile_field_key'])->all();
        $lists = [];
        foreach ($rows as $row) {
            $key = $row->getAttribute('profile_field_key');
            $lists[$row->program_id][] = new EditableFieldItem($row->field, is_string($key) ? $key : null);
        }

        return $lists;
    }

    /**
     * Take a retired field of the organization's off every program's list, inside the transaction that
     * retires it: each row removed through the audit path.
     *
     * @param  ProfileField  $field  The field, retired.
     */
    #[\Override]
    public function handleFieldRetired(ProfileField $field): void
    {
        if (! $this->isThere()) {
            return;
        }
        foreach (ProgramEditableField::query()->where('profile_field_id', $field->id)->orderBy('id')->lockForUpdate()->get()->all() as $row) {
            $row->delete();
        }
    }

    /**
     * Whether the table is there, asked until it is found: a migration is never taken back.
     *
     * @throws \LogicException When the connection is not one of Laravel's.
     */
    public function isThere(): bool
    {
        if (! $this->found) {
            $connection = $this->connections->connection();
            if (! $connection instanceof Connection) {
                throw new \LogicException('The table is asked about through one of Laravel\'s connections.');
            }
            $this->found = $connection->getSchemaBuilder()->hasTable('program_editable_fields');
        }

        return $this->found;
    }
}
