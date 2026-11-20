<?php

declare(strict_types=1);

namespace App\Models\Courses;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Courses\InstructorEditableField;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\ProfileField;
use App\Models\People\WritesMoments;
use App\Services\Courses\CourseEditableFields;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One field a course lets its instructors set for its students (docs/design.md EVT-1, MEM-13), at its
 * place in the course's list. A course lists a field once, and one of the organization's fields names it.
 * Written only through {@see CourseEditableFields}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $course_id
 * @property InstructorEditableField $field
 * @property ?int $profile_field_id The row key of the organization's field, exactly where the field is `profileField`.
 * @property int $position Its place in the list, from nothing.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('course_editable_fields')]
#[Fillable(['course_id', 'field', 'profile_field_id', 'position'])]
final class CourseEditableField extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'course_id' => AuditClass::Ordinary,
            'field' => AuditClass::Ordinary,
            'profile_field_id' => AuditClass::Ordinary,
            'position' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * What each reference column refers to: the course, and the organization's field it names.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return ['course_id' => AuditReference::toRecord(Course::class), 'profile_field_id' => AuditReference::toRecord(ProfileField::class)];
    }

    /**
     * The columns' PHP types.
     *
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'course_id' => 'integer',
            'field' => InstructorEditableField::class,
            'profile_field_id' => 'integer',
            'position' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
