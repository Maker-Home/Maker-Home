<?php

declare(strict_types=1);

namespace App\Models\Pages;

use App\Contracts\AuditedRecord;
use App\Enums\AuditAction;
use App\Enums\AuditClass;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Pages\PageBook;
use App\Support\Audit\AuditPathViolation;
use App\Support\Audit\AuditReference;
use App\Support\PeopleSets\PeopleSetChoice;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One numbered version of a page (docs/design.md CNT-1, CNT-4): its title, its body of plain text with
 * marks as the admin wrote it, its audience and who made it. Every change to a page is a new version, one
 * more than the last, and the newest is the page as it stands. A version is never changed and never
 * removed, but for a merge of two people moving the person who made it to the person kept (MEM-14).
 * Written only through {@see PageBook}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $page_id
 * @property int $number From 1, one more than the version before.
 * @property string $title
 * @property string $body Plain text with marks, its lines ended by a line feed.
 * @property ?string $audience_set The set of people it is for, a value of {@see PeopleSetKey}; null for everyone.
 * @property ?string $audience_record The public id of the plan or role the set names; null for a set that names none.
 * @property ?int $made_by_person_id The person who made it; null where an integration key did.
 * @property CarbonImmutable $created_at When it was made.
 * @property CarbonImmutable $updated_at
 */
#[Table('page_versions')]
#[Fillable(['page_id', 'number', 'title', 'body', 'audience_set', 'audience_record', 'made_by_person_id'])]
final class PageVersion extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /** Whether the save under way is a merge's move of the person who made it. */
    private bool $movingMaker = false;

    /**
     * Each column's audit class: nothing of a version is a person's.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'page_id' => AuditClass::Ordinary,
            'number' => AuditClass::Ordinary,
            'title' => AuditClass::Ordinary,
            'body' => AuditClass::Ordinary,
            'audience_set' => AuditClass::Ordinary,
            'audience_record' => AuditClass::Ordinary,
            'made_by_person_id' => AuditClass::Ordinary,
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
            'page_id' => AuditReference::toRecord(Page::class),
            'made_by_person_id' => AuditReference::toRecord(Person::class),
        ];
    }

    /**
     * The audience the version names: the set and the record it names, or null for everyone.
     *
     * @throws \ValueError When the stored set is not one the catalogue holds, which no write here makes.
     */
    public function audience(): ?PeopleSetChoice
    {
        return $this->audience_set === null ? null : new PeopleSetChoice(PeopleSetKey::from($this->audience_set), $this->audience_record);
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
            throw new AuditPathViolation('A version of a page is never changed (CNT-4).');
        }

        return $this->auditedConnection()->recordServices()->auditPath
            ->write($this, AuditAction::Updated, fn (): bool => parent::performUpdate($query));
    }

    /**
     * Refuse a delete.
     *
     * @throws AuditPathViolation Always: a version of a page is never removed.
     */
    #[\Override]
    protected function performDeleteOnModel(): void
    {
        throw new AuditPathViolation('A version of a page is never removed (CNT-4).');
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
            'page_id' => 'integer',
            'number' => 'integer',
            'made_by_person_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
