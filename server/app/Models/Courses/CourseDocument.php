<?php

declare(strict_types=1);

namespace App\Models\Courses;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Documents\Document;
use App\Models\People\WritesMoments;
use App\Services\Documents\AttachedDocuments;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One document a course carries (docs/design.md CNT-7), at its place in the course's list: a document about
 * taking the class, such as a handout, which a person finds on the event's page and on their registration. A
 * course carries a document once. Written only through {@see AttachedDocuments}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $course_id
 * @property int $document_id
 * @property int $position Its place in the list, from 1.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('course_documents')]
#[Fillable(['course_id', 'document_id', 'position'])]
final class CourseDocument extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: nothing of it is a person's.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'course_id' => AuditClass::Ordinary,
            'document_id' => AuditClass::Ordinary,
            'position' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * What each reference column refers to: the course, and the document it carries.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return ['course_id' => AuditReference::toRecord(Course::class), 'document_id' => AuditReference::toRecord(Document::class)];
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
            'document_id' => 'integer',
            'position' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
