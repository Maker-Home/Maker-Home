<?php

declare(strict_types=1);

namespace App\Models\Courses;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\EventCategories\EventCategory;
use App\Models\People\WritesMoments;
use App\Services\Courses\Courses;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One category a course names (docs/design.md EVT-1, EVT-29): every class of the course is listed under
 * it. A course names up to eight. Written only through {@see Courses}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $course_id
 * @property int $event_category_id The row key of the category.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('course_category_links')]
#[Fillable(['course_id', 'event_category_id'])]
final class CourseCategoryLink extends Model implements AuditedRecord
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
            'event_category_id' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * What each reference column refers to: the course, and the category it names.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return ['course_id' => AuditReference::toRecord(Course::class), 'event_category_id' => AuditReference::toRecord(EventCategory::class)];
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
            'event_category_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
