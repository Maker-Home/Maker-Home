<?php

declare(strict_types=1);

namespace App\Models\HardwareReleases;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\LimitedRecord;
use App\Enums\AuditAction;
use App\Enums\AuditClass;
use App\Enums\Catalogue\HardwareType;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\HardwareReleases\HardwareReleases;
use App\Support\Audit\AuditPathViolation;
use App\Support\Audit\AuditReference;
use App\Support\HardwareReleases\ReleaseVersion;
use App\Support\Permissions\HoldingLimit;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A release (docs/design.md HW-15): the program a type of hardware runs at one version, kept through the
 * stored files under the purpose {@see HardwareReleases::PURPOSE}, whose record supplies its size and its
 * SHA-256. Who uploaded it and when are its own. It is never changed once made, but for a merge moving who
 * uploaded it to the person kept: a corrected program is a new release at a new version. It can be
 * deleted, its file first ({@see HardwareReleases::remove()}).
 *
 * A type has one release at each version as the hardware orders versions: `comparable_version` is the
 * version written the one way ({@see ReleaseVersion::comparable()}), set by the model from `version` as the
 * release is first saved and by nothing else, and the
 * database holds the type and it unique.
 *
 * It belongs to no area, so no limit of a holding reaches it: a permission held only in some areas gives
 * nothing on a release, and an act on one asks the permission for every record (PRM-5).
 *
 * @property int $id
 * @property string $public_id
 * @property string $hardware_type A key of the catalogue of hardware types, of a type that takes releases.
 * @property string $version Its version as it was uploaded, numbered, such as 0.4.0.
 * @property string $comparable_version Its version written the one way every version it equals is written.
 * @property ?int $uploaded_by_person_id Who uploaded it; null where an integration key called alone, or nobody on record did.
 * @property ?int $uploaded_by_integration_key_id The integration key that uploaded it, where a key called alone; null otherwise.
 * @property CarbonImmutable $created_at When it was uploaded.
 * @property CarbonImmutable $updated_at
 */
#[Table('hardware_releases')]
#[Fillable(['hardware_type', 'version', 'uploaded_by_person_id', 'uploaded_by_integration_key_id'])]
final class HardwareRelease extends Model implements AuditedRecord, LimitedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: every one is ordinary.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'hardware_type' => AuditClass::Ordinary,
            'version' => AuditClass::Ordinary,
            'comparable_version' => AuditClass::Ordinary,
            'uploaded_by_person_id' => AuditClass::Ordinary,
            'uploaded_by_integration_key_id' => AuditClass::Ordinary,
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
            'uploaded_by_person_id' => AuditReference::toRecord(Person::class),
            'uploaded_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * Write the version the one way as the release is first saved, from its version, so no caller writes
     * the two apart.
     */
    #[\Override]
    protected static function booted(): void
    {
        self::creating(static function (self $release): void {
            $release->comparable_version = ReleaseVersion::comparable($release->version);
        });
    }

    /**
     * Refuse an update, but for a merge's move of who uploaded it, which changes that column alone and goes
     * through the audit path.
     *
     * @param  Builder<static>  $query  The model's query.
     *
     * @throws AuditPathViolation When anything but who uploaded it is changed.
     */
    #[\Override]
    protected function performUpdate(Builder $query): bool
    {
        $changed = array_values(array_diff(array_keys($this->getDirty()), [$this->getUpdatedAtColumn()]));
        if ($changed !== ['uploaded_by_person_id']) {
            throw new AuditPathViolation('A release is never changed: a corrected program is a new release at a new version.');
        }

        return $this->auditedConnection()->recordServices()->auditPath
            ->write($this, AuditAction::Updated, fn (): bool => parent::performUpdate($query));
    }

    /**
     * Never: a release belongs to no area, and so is under no limit.
     *
     * @param  list<HoldingLimit>  $limits  The limits the caller's holdings carry.
     */
    #[\Override]
    public function isUnderLimits(array $limits): bool
    {
        return false;
    }

    /**
     * Its type.
     *
     * @throws \LogicException When the column holds a type the catalogue does not, which nothing writes.
     */
    public function typeOf(): HardwareType
    {
        return HardwareType::tryFrom($this->hardware_type) ?? throw new \LogicException('A release is of a type the catalogue holds.');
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
            'uploaded_by_person_id' => 'integer',
            'uploaded_by_integration_key_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
