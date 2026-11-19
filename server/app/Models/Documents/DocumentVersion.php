<?php

declare(strict_types=1);

namespace App\Models\Documents;

use App\Contracts\AuditedRecord;
use App\Enums\AuditAction;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Documents\DocumentBook;
use App\Services\Documents\DocumentInMenuColumn;
use App\Support\Audit\AuditPathViolation;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One numbered version of a document (docs/design.md CNT-4, CNT-7): its title, its body of plain text with
 * marks as the admin wrote it, and who made it. Who may read the document is the document's and no version's
 * ({@see Document}), but for a database whose migration that moves it there is pending, where each version
 * still keeps `audience_set` and `audience_record` and is written carrying them ({@see DocumentInMenuColumn}).
 * Every change to a document is a new version, one
 * more than the last, and the newest is the document as it stands. A version is never changed and never
 * removed, but for a merge of two people moving the person who made it to the person kept (MEM-14).
 * Written only through {@see DocumentBook}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $document_id
 * @property int $number From 1, one more than the version before.
 * @property string $title
 * @property string $body Plain text with marks, its lines ended by a line feed.
 * @property ?int $made_by_person_id The person who made it; null where an integration key or the system did.
 * @property ?int $made_by_integration_key_id The integration key that made it; null where a person or the system did.
 * @property ?string $sign_again_by `Y-m-d`, the day by which everyone who signed an earlier version of an agreement
 *                                  signs this one; null for none.
 * @property CarbonImmutable $created_at When it was made.
 * @property CarbonImmutable $updated_at
 */
#[Table('document_versions')]
#[Fillable(['document_id', 'number', 'title', 'body', 'made_by_person_id', 'made_by_integration_key_id', 'sign_again_by'])]
final class DocumentVersion extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /** Whether the save under way is a merge's move of the person who made it. */
    private bool $movingMaker = false;

    /**
     * Whether the versions still keep the audience, as the database was last found by
     * {@see DocumentInMenuColumn}: true only while the migration that moves it onto the document is pending.
     */
    private static bool $keepsAudience = false;

    /**
     * Each column's audit class: nothing of a version is a person's. While the migration that moves the
     * audience onto the document is pending, the two columns of the audience a version still keeps are
     * declared too.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        $pending = self::$keepsAudience ? [
            'audience_set' => AuditClass::Ordinary,
            'audience_record' => AuditClass::Ordinary,
        ] : [];

        return [
            ...$pending,
            'public_id' => AuditClass::Ordinary,
            'document_id' => AuditClass::Ordinary,
            'number' => AuditClass::Ordinary,
            'title' => AuditClass::Ordinary,
            'body' => AuditClass::Ordinary,
            'made_by_person_id' => AuditClass::Ordinary,
            'made_by_integration_key_id' => AuditClass::Ordinary,
            'sign_again_by' => AuditClass::Ordinary,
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
        return [
            'document_id' => AuditReference::toRecord(Document::class),
            'made_by_person_id' => AuditReference::toRecord(Person::class),
            'made_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * Say whether the versions still keep the audience, as {@see DocumentInMenuColumn} finds the database, so
     * that a version written while the migration is pending declares the two columns it is written with.
     *
     * @param  bool  $keeps  Whether they keep it.
     */
    public static function keepsAudience(bool $keeps): void
    {
        self::$keepsAudience = $keeps;
    }

    /**
     * Move the person who made the version to the person kept by a merge (MEM-14), through the audit path.
     * Nothing else of the row changes.
     *
     * @param  int  $toPersonKey  The row key of the person kept.
     */
    public function moveMaker(int $toPersonKey): void
    {
        $this->made_by_person_id = $toPersonKey;
        $this->movingMaker = true;
        try {
            $this->save();
        } finally {
            $this->movingMaker = false;
        }
    }

    /**
     * Refuse an update, but for a merge's move of the person who made it, which changes that one column.
     *
     * @param  Builder<static>  $query  The model's query.
     *
     * @throws AuditPathViolation When the update is anything but that move.
     */
    #[\Override]
    protected function performUpdate(Builder $query): bool
    {
        $changed = array_values(array_diff(array_keys($this->getDirty()), [$this->getUpdatedAtColumn()]));
        if (! $this->movingMaker || $changed !== ['made_by_person_id']) {
            throw new AuditPathViolation('A version of a document is never changed (CNT-4).');
        }

        return $this->auditedConnection()->recordServices()->auditPath
            ->write($this, AuditAction::Updated, fn (): bool => parent::performUpdate($query));
    }

    /**
     * Refuse a delete.
     *
     * @throws AuditPathViolation Always: a version of a document is never removed.
     */
    #[\Override]
    protected function performDeleteOnModel(): void
    {
        throw new AuditPathViolation('A version of a document is never removed (CNT-4).');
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
            'document_id' => 'integer',
            'number' => 'integer',
            'made_by_person_id' => 'integer',
            'made_by_integration_key_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
