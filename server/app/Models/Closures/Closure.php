<?php

declare(strict_types=1);

namespace App\Models\Closures;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Announcements\Announcement;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Closures\ClosureRepository;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A closure (docs/design.md EVT-27): a period the board declares the organization closed, as for a storm,
 * with its reason, the announcement posted with it (MSG-12) and who declared it, and, once lifted, when, by
 * whom and the reopening announcement posted then. Where it stands is worked out
 * ({@see ClosureRepository::stateOf()}). Written only through {@see ClosureRepository}.
 *
 * @property int $id
 * @property string $public_id
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable $ends_at
 * @property string $reason
 * @property int $announcement_id The announcement posted with it.
 * @property ?int $declared_by_person_id Who declared it; null where a key did.
 * @property ?int $declared_by_integration_key_id The integration key that declared it, where a key called alone; null where a person did.
 * @property ?CarbonImmutable $lifted_at When it was lifted; null while it is not.
 * @property ?int $lifted_by_person_id Who lifted it; null while it is not lifted.
 * @property ?int $lifted_by_integration_key_id The integration key that lifted it, where a key called alone; null otherwise.
 * @property ?int $reopening_announcement_id The reopening announcement posted when it was lifted; null while it is not lifted.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('closures')]
#[Fillable(['starts_at', 'ends_at', 'reason', 'announcement_id', 'declared_by_person_id', 'declared_by_integration_key_id', 'lifted_at', 'lifted_by_person_id', 'lifted_by_integration_key_id', 'reopening_announcement_id'])]
final class Closure extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /** The columns that name a person, which a merge moves. */
    public const array PERSON_COLUMNS = ['declared_by_person_id', 'lifted_by_person_id'];

    /**
     * Each column's audit class: nothing here is a secret or a contact detail.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        $classes = [];
        foreach (['public_id', 'starts_at', 'ends_at', 'reason', 'announcement_id', 'declared_by_person_id', 'declared_by_integration_key_id', 'lifted_at', 'lifted_by_person_id', 'lifted_by_integration_key_id', 'reopening_announcement_id', 'created_at', 'updated_at'] as $column) {
            $classes[$column] = AuditClass::Ordinary;
        }

        return $classes;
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
            'declared_by_person_id' => AuditReference::toRecord(Person::class),
            'declared_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
            'lifted_by_person_id' => AuditReference::toRecord(Person::class),
            'lifted_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
            'announcement_id' => AuditReference::toRecord(Announcement::class),
            'reopening_announcement_id' => AuditReference::toRecord(Announcement::class),
        ];
    }

    /**
     * Move a column that names the person a merge merges away to the person it keeps (MEM-14), through the
     * audit path.
     *
     * @param  string  $column  One of {@see self::PERSON_COLUMNS}.
     * @param  int  $from  The person merged away.
     * @param  int  $to  The person kept.
     *
     * @throws \LogicException When the column names no person, or not the person merged away.
     */
    public function movePerson(string $column, int $from, int $to): void
    {
        if (! in_array($column, self::PERSON_COLUMNS, true) || $this->getAttribute($column) !== $from) {
            throw new \LogicException("The column {$column} of a closure does not name the person merged away.");
        }
        $this->setAttribute($column, $to);
        $this->save();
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
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'announcement_id' => 'integer',
            'reopening_announcement_id' => 'integer',
            'declared_by_person_id' => 'integer',
            'declared_by_integration_key_id' => 'integer',
            'lifted_at' => 'immutable_datetime',
            'lifted_by_person_id' => 'integer',
            'lifted_by_integration_key_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
