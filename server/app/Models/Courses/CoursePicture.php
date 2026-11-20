<?php

declare(strict_types=1);

namespace App\Models\Courses;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\Courses\CoursePictures;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * The picture of a course (docs/design.md EVT-1, EVT-38, SEC-17): the record the picture belongs to, kept
 * through the stored files under the purpose {@see CoursePictures::PURPOSE}, and shown for every class of
 * the course. A course has at most one. Its bytes never change under its id: a picture set in place of
 * another is a new record, and the earlier one is removed, its file first ({@see CoursePictures::set()}).
 * It is no person's, and is given to whoever may read the course, and at a class's address to whoever may
 * read the class whole.
 *
 * @property int $id
 * @property string $public_id
 * @property int $course_id Whose picture it is.
 * @property int $width Its width in pixels, as its header gave it.
 * @property int $height Its height in pixels, as its header gave it.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('course_pictures')]
#[Fillable(['course_id', 'width', 'height'])]
final class CoursePicture extends Model implements AuditedRecord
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
            'width' => AuditClass::Ordinary,
            'height' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * What each reference column refers to.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return ['course_id' => AuditReference::toRecord(Course::class)];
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
            'width' => 'integer',
            'height' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
