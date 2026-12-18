<?php

declare(strict_types=1);

namespace App\Models\Programs;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\Programs\ProgramPictures;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * The picture of a program (docs/design.md EVT-1, EVT-38, SEC-17): the record the picture belongs to, kept
 * through the stored files under the purpose {@see ProgramPictures::PURPOSE}, and shown for every class of
 * the program. A program has at most one. Its bytes never change under its id: a picture set in place of
 * another is a new record, and the earlier one is removed, its file first ({@see ProgramPictures::set()}).
 * It is no person's, and is given to whoever may read the program, and at a class's address to whoever may
 * read the class whole.
 *
 * @property int $id
 * @property string $public_id
 * @property int $program_id Whose picture it is.
 * @property int $width Its width in pixels, as its header gave it.
 * @property int $height Its height in pixels, as its header gave it.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('program_pictures')]
#[Fillable(['program_id', 'width', 'height'])]
final class ProgramPicture extends Model implements AuditedRecord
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
            'program_id' => AuditClass::Ordinary,
            'width' => AuditClass::Ordinary,
            'height' => AuditClass::Ordinary,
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
        return ['program_id' => AuditReference::toRecord(Program::class)];
    }

    /**
     * The trail names the row through its program (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'program_id';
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
            'program_id' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
