<?php

declare(strict_types=1);

namespace App\Services\Courses;

use App\Contracts\Courses\CourseFieldLists;
use App\Contracts\People\RetiredProfileFieldUses;
use App\Enums\Courses\InstructorEditableField;
use App\Models\Courses\Course;
use App\Models\Courses\CourseEditableField;
use App\Models\People\ProfileField;
use App\Support\Courses\EditableFieldItem;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * A course's list of the fields its instructors may set for its students (docs/design.md EVT-1, MEM-13):
 * the one place it is written and read; what a caller may send is {@see CourseEditableFieldChecks}'s. It
 * is sent whole and replaces the list; a course starts with none. A field of the organization's that is
 * retired is taken off every list in the same change ({@see handleFieldRetired()}), each removal audited as any
 * change of the list. Each row goes through the audit path. Until the list's migration has run, every
 * course lists none and nothing is written.
 */
final class CourseEditableFields implements CourseFieldLists, RetiredProfileFieldUses
{
    /** The most fields a course lists. */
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
     * Write a course's list whole, inside the caller's transaction: each item kept at its place, each one
     * not sent removed, and each new one added. A row that does not change is not written.
     *
     * @param  Course  $course  The course, saved.
     * @param  list<array{0: EditableFieldItem, 1: ?int}>  $checked  The list, as {@see checked()} answered it.
     */
    public function set(Course $course, array $checked): void
    {
        if (! $this->isThere()) {
            return;
        }
        $identity = static fn (InstructorEditableField $field, ?int $fieldKey): string => $field->value.':'.($fieldKey ?? '');
        $wanted = [];
        foreach ($checked as $position => [$item, $fieldKey]) {
            $wanted[$identity($item->field, $fieldKey)] = [$item->field, $fieldKey, $position];
        }
        foreach (CourseEditableField::query()->where('course_id', $course->id)->orderBy('id')->lockForUpdate()->get()->all() as $row) {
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
            (new CourseEditableField(['course_id' => $course->id, 'field' => $field, 'profile_field_id' => $fieldKey, 'position' => $position]))->save();
        }
    }

    /**
     * Each course's list, in its order, the organization's fields by their keys: one statement however many.
     *
     * @param  list<int>  $courseKeys  The courses' row keys.
     * @return array<int, list<EditableFieldItem>> By the course's row key; a course that lists none is left out.
     */
    #[\Override]
    public function getListsByCourse(array $courseKeys): array
    {
        if ($courseKeys === [] || ! $this->isThere()) {
            return [];
        }
        $rows = CourseEditableField::query()
            ->leftJoin('profile_fields', 'profile_fields.id', '=', 'course_editable_fields.profile_field_id')
            ->whereIn('course_editable_fields.course_id', array_values(array_unique($courseKeys)))
            ->orderBy('course_editable_fields.course_id')->orderBy('course_editable_fields.position')->orderBy('course_editable_fields.id')
            ->get(['course_editable_fields.course_id', 'course_editable_fields.field', 'profile_fields.key as profile_field_key'])->all();
        $lists = [];
        foreach ($rows as $row) {
            $key = $row->getAttribute('profile_field_key');
            $lists[$row->course_id][] = new EditableFieldItem($row->field, is_string($key) ? $key : null);
        }

        return $lists;
    }

    /**
     * Take a retired field of the organization's off every course's list, inside the transaction that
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
        foreach (CourseEditableField::query()->where('profile_field_id', $field->id)->orderBy('id')->lockForUpdate()->get()->all() as $row) {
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
            $this->found = $connection->getSchemaBuilder()->hasTable('course_editable_fields');
        }

        return $this->found;
    }
}
