<?php

declare(strict_types=1);

namespace App\Models\Violations;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\LimitedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Resources\Violations\Violation as ViolationResource;
use App\Models\Areas\Area;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\UnderAreaLimit;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Models\Tools\Tool;
use App\Services\Violations\Violations;
use App\Support\Audit\AuditReference;
use App\Support\Audit\PersonField;
use App\Support\Audit\PersonFields;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A violation (docs/design.md VIO-2 to VIO-9): a record that a person broke a rule of the organization, of one
 * violation type, with what happened, the words for the person, what follows, where it happened, links and
 * files, who recorded it and when. It keeps the points, the days it counts and whether the person is told as
 * its type had them when it was recorded. Whether it counts is worked out when asked, from when it happened,
 * its days and whether it was withdrawn ({@see Violations::countsAt()}), and never stored (P6). It is
 * withdrawn with a reason and never deleted, and carries the board's review once.
 *
 * It is a record of its person (the relationship own), and is under the area of its place for a holding limited
 * to an area (PRM-5, VIO-9): its area, or its tool's area. One that names no place is under no limit.
 *
 * The texts written about the person are sensitive in the audit trail (AUD-9). Written only through
 * {@see Violations}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id Whose it is.
 * @property int $violation_type_id Its type.
 * @property int $points Its type's points when it was recorded.
 * @property int $counts_for_days Its type's days when it was recorded.
 * @property bool $person_is_told Whether its type told the person when it was recorded.
 * @property CarbonImmutable $occurred_at When it happened.
 * @property ?string $happened What happened, the admins' words.
 * @property ?string $words_for_person The words for the person; null for none.
 * @property ?string $consequence What follows; null for none.
 * @property ?int $area_id Where it happened, an area; null for none.
 * @property ?int $tool_id Where it happened, a tool; null for none.
 * @property list<string> $links Up to ten https addresses.
 * @property ?int $recorded_by_person_id Who recorded it; null where a key or the system did.
 * @property ?int $recorded_by_integration_key_id The key that recorded it; null otherwise.
 * @property CarbonImmutable $recorded_at When it was recorded.
 * @property ?CarbonImmutable $withdrawn_at When it was withdrawn; null while it is not.
 * @property ?int $withdrawn_by_person_id Who withdrew it.
 * @property ?int $withdrawn_by_integration_key_id The key that withdrew it.
 * @property ?string $withdraw_reason Why it was withdrawn.
 * @property ?CarbonImmutable $reviewed_at When the board recorded its review; null for none.
 * @property ?int $reviewed_by_person_id Who recorded the review.
 * @property ?int $reviewed_by_integration_key_id The key that recorded the review.
 * @property ?string $review The board's words.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read ?Area $area
 * @property-read ?Tool $tool
 */
#[Table('violations')]
#[Fillable(['person_id', 'violation_type_id', 'points', 'counts_for_days', 'person_is_told', 'occurred_at', 'happened', 'words_for_person', 'consequence', 'area_id', 'tool_id', 'links', 'recorded_by_person_id', 'recorded_by_integration_key_id', 'recorded_at', 'withdrawn_at', 'withdrawn_by_person_id', 'withdrawn_by_integration_key_id', 'withdraw_reason', 'reviewed_at', 'reviewed_by_person_id', 'reviewed_by_integration_key_id', 'review'])]
final class Violation extends Model implements AuditedRecord, LimitedRecord, RecordOfPerson
{
    use Audited;
    use HasPublicId;
    use UnderAreaLimit;
    use WritesMoments;

    /**
     * Each column's audit class: the words written about the person are sensitive, the rest ordinary.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'violation_type_id' => AuditClass::Ordinary,
            'points' => AuditClass::Ordinary,
            'counts_for_days' => AuditClass::Ordinary,
            'person_is_told' => AuditClass::Ordinary,
            'occurred_at' => AuditClass::Ordinary,
            'happened' => AuditClass::Sensitive,
            'words_for_person' => AuditClass::Sensitive,
            'consequence' => AuditClass::Sensitive,
            'area_id' => AuditClass::Ordinary,
            'tool_id' => AuditClass::Ordinary,
            'links' => AuditClass::Sensitive,
            'recorded_by_person_id' => AuditClass::Ordinary,
            'recorded_by_integration_key_id' => AuditClass::Ordinary,
            'recorded_at' => AuditClass::Ordinary,
            'withdrawn_at' => AuditClass::Ordinary,
            'withdrawn_by_person_id' => AuditClass::Ordinary,
            'withdrawn_by_integration_key_id' => AuditClass::Ordinary,
            'withdraw_reason' => AuditClass::Sensitive,
            'reviewed_at' => AuditClass::Ordinary,
            'reviewed_by_person_id' => AuditClass::Ordinary,
            'reviewed_by_integration_key_id' => AuditClass::Ordinary,
            'review' => AuditClass::Sensitive,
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
            'person_id' => AuditReference::toRecord(Person::class),
            'violation_type_id' => AuditReference::toRecord(ViolationType::class),
            'area_id' => AuditReference::toRecord(Area::class),
            'tool_id' => AuditReference::toRecord(Tool::class),
            'recorded_by_person_id' => AuditReference::toRecord(Person::class),
            'recorded_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
            'withdrawn_by_person_id' => AuditReference::toRecord(Person::class),
            'withdrawn_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
            'reviewed_by_person_id' => AuditReference::toRecord(Person::class),
            'reviewed_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * The words written about the person are fields of that person, read in the trail under the violations
     * class by whoever reads violations for every person (AUD-7, VIO-8). A holding limited to an area reads
     * them on the violation alone, so the trail shows it none.
     */
    #[\Override]
    public static function auditPersonFields(): PersonFields
    {
        $read = static fn (string $property): array => [new PersonField(ViolationResource::class, $property, readAs: VisibilityClass::Violations)];

        return new PersonFields(
            [
                'happened' => $read('happened'),
                'words_for_person' => $read('wordsForPerson'),
                'consequence' => $read('consequence'),
                'links' => $read('links'),
                'withdraw_reason' => $read('withdrawReason'),
                'review' => $read('review'),
            ],
            'person_id',
        );
    }

    /**
     * The columns that name a person, which a merge moves (MEM-14).
     *
     * @return list<string>
     */
    public static function personColumns(): array
    {
        return ['person_id', 'recorded_by_person_id', 'withdrawn_by_person_id', 'reviewed_by_person_id'];
    }

    /**
     * The row key of the person it belongs to.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->person_id;
    }

    /**
     * The area its place is under: its area, or its tool's; null where it names no place, or its tool none.
     */
    #[\Override]
    public function limitArea(): ?Area
    {
        if ($this->area_id !== null) {
            return $this->area;
        }

        return $this->tool_id === null ? null : $this->tool?->limitArea();
    }

    /**
     * The area it names as its place.
     *
     * @return BelongsTo<Area, $this>
     */
    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class, 'area_id');
    }

    /**
     * The tool it names as its place.
     *
     * @return BelongsTo<Tool, $this>
     */
    public function tool(): BelongsTo
    {
        return $this->belongsTo(Tool::class, 'tool_id');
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
            'person_id' => 'integer',
            'violation_type_id' => 'integer',
            'points' => 'integer',
            'counts_for_days' => 'integer',
            'person_is_told' => 'boolean',
            'occurred_at' => 'immutable_datetime',
            'area_id' => 'integer',
            'tool_id' => 'integer',
            'links' => 'array',
            'recorded_by_person_id' => 'integer',
            'recorded_by_integration_key_id' => 'integer',
            'recorded_at' => 'immutable_datetime',
            'withdrawn_at' => 'immutable_datetime',
            'withdrawn_by_person_id' => 'integer',
            'withdrawn_by_integration_key_id' => 'integer',
            'reviewed_at' => 'immutable_datetime',
            'reviewed_by_person_id' => 'integer',
            'reviewed_by_integration_key_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
