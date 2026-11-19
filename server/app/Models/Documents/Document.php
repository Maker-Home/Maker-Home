<?php

declare(strict_types=1);

namespace App\Models\Documents;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\Documents\DocumentBook;
use App\Support\PeopleSets\PeopleSetChoice;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A document an admin writes for an audience (docs/design.md CNT-1, CNT-4, CNT-7): its id, who may read it,
 * whether it is listed in the menu, and the moment it was retired. What it says is in its numbered versions
 * ({@see DocumentVersion}), the newest of which is the document as it stands; its files are {@see DocumentFile}s.
 * Who may read it and where it is listed belong to the document and to no version, so changing either writes
 * none. A retired document is kept with its versions and shown to nobody but the admins who manage documents.
 * Written only through {@see DocumentBook}.
 *
 * @property int $id
 * @property string $public_id
 * @property ?string $audience_set The set of people it is for, a value of {@see PeopleSetKey}; null for everyone.
 * @property ?string $audience_record The public id of the plan or role the set names; null for a set that names none.
 * @property bool $in_menu Whether it is listed on the portal's Documents list.
 * @property ?CarbonImmutable $retired_at When it was retired; null while it is shown.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('documents')]
#[Fillable(['audience_set', 'audience_record', 'in_menu', 'retired_at'])]
final class Document extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: nothing of a document is a person's.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'audience_set' => AuditClass::Ordinary,
            'audience_record' => AuditClass::Ordinary,
            'in_menu' => AuditClass::Ordinary,
            'retired_at' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * The audience the document names: the set and the record it names, or null for everyone.
     *
     * @throws \ValueError When the stored set is not one the catalogue holds, which no write here makes.
     */
    public function audience(): ?PeopleSetChoice
    {
        return $this->audience_set === null ? null : new PeopleSetChoice(PeopleSetKey::from($this->audience_set), $this->audience_record);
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
            'in_menu' => 'boolean',
            'retired_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
