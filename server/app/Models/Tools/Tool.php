<?php

declare(strict_types=1);

namespace App\Models\Tools;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\LimitedRecord;
use App\Contracts\Referable;
use App\Enums\Access\ToolSessionMode;
use App\Enums\AuditClass;
use App\Models\Areas\Area;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasOutOfServiceMark;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\UnderAreaLimit;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Tools\Tools;
use App\Support\Audit\AuditReference;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A tool (docs/design.md ACC-29, ACC-12): a machine that people use and that access is controlled to,
 * such as a laser cutter, by the name an admin typed. It belongs to one area or to none, and is under
 * the limits of that area and every area above it (D284, D285); and it can be marked out of service, as
 * can each area above it. Hardware is located at it. It is retired and never deleted, since the access
 * record names it. Written only through {@see Tools}.
 *
 * @property int $id
 * @property string $public_id
 * @property string $name What the organization calls it, 1 to 100 characters.
 * @property ?int $area_id The area it belongs to; null for none.
 * @property ?ToolSessionMode $session_mode How its sessions run (ACC-9); null only on a tool read while the migration that adds it is pending.
 * @property ?int $session_seconds How long a session runs, 60 to 86400 seconds; null only on a tool read while the migration that adds it is pending.
 * @property ?CarbonImmutable $retired_at When it was retired; null while it is not.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read ?Area $area
 */
#[Table('tools')]
#[Fillable(['name', 'area_id', 'out_of_service_reason', 'out_of_service_since', 'out_of_service_by_person_id', 'out_of_service_by_integration_key_id', 'retired_at', 'session_mode', 'session_seconds'])]
final class Tool extends Model implements AuditedRecord, LimitedRecord, Referable
{
    use Audited;
    use HasOutOfServiceMark;
    use HasPublicId;
    use UnderAreaLimit;
    use WritesMoments;

    /** How long a session runs where nothing else is set, in seconds: four hours (ACC-8). */
    public const int SESSION_SECONDS = 14400;

    /** The fewest seconds a session may be set to run. */
    public const int FEWEST_SESSION_SECONDS = 60;

    /** The most seconds a session may be set to run: a day. */
    public const int MOST_SESSION_SECONDS = 86400;

    /**
     * Each column's audit class: nothing of a tool is secret, and the person who marked it is named by
     * their row alone.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'name' => AuditClass::Ordinary,
            'area_id' => AuditClass::Ordinary,
            'out_of_service_reason' => AuditClass::Ordinary,
            'out_of_service_since' => AuditClass::Ordinary,
            'out_of_service_by_person_id' => AuditClass::Ordinary,
            'out_of_service_by_integration_key_id' => AuditClass::Ordinary,
            'retired_at' => AuditClass::Ordinary,
            'session_mode' => AuditClass::Ordinary,
            'session_seconds' => AuditClass::Ordinary,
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
            'area_id' => AuditReference::toRecord(Area::class),
            'out_of_service_by_person_id' => AuditReference::toRecord(Person::class),
            'out_of_service_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * The area it belongs to.
     *
     * @return BelongsTo<Area, $this>
     */
    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class);
    }

    /**
     * Its chain starts at the area it belongs to; none where it belongs to none.
     */
    #[\Override]
    public function limitArea(): ?Area
    {
        return $this->area_id === null ? null : $this->area;
    }

    /**
     * How its sessions run, as stored: on and off for a tool read while the migration that adds it is
     * pending.
     */
    public function sessionMode(): ToolSessionMode
    {
        return $this->session_mode ?? ToolSessionMode::OnAndOff;
    }

    /**
     * How long a session runs, in seconds, as stored: {@see self::SESSION_SECONDS} for a tool read while the
     * migration that adds it is pending.
     */
    public function sessionSeconds(): int
    {
        return $this->session_seconds ?? self::SESSION_SECONDS;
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
            'area_id' => 'integer',
            'session_mode' => ToolSessionMode::class,
            'session_seconds' => 'integer',
            'out_of_service_by_person_id' => 'integer',
            'out_of_service_by_integration_key_id' => 'integer',
            'out_of_service_since' => 'immutable_datetime',
            'retired_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * The record's public id, as a reference names it.
     */
    #[\Override]
    public function referenceId(): PublicId
    {
        return $this->publicId();
    }

    /**
     * The name a reference gives it.
     */
    #[\Override]
    public function referenceName(): string
    {
        return $this->name;
    }
}
