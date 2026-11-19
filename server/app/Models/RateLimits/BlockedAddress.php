<?php

declare(strict_types=1);

namespace App\Models\RateLimits;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\RateLimits\BlockedAddresses;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A blocked address or range (docs/design.md SEC-7, SEC-29): every request whose address is in it is
 * refused as `addressBlocked` until its end, if it has one. Made, listed and lifted only through
 * {@see BlockedAddresses}.
 *
 * @property int $id
 * @property string $public_id
 * @property string $range The canonical address or CIDR range.
 * @property string $reason Why it was blocked, as the person wrote it.
 * @property ?string $blocked_by_person The public id of the person who blocked it; null where an integration key did.
 * @property ?int $blocked_by_integration_key_id The integration key that blocked it, where a key called alone; null where a person did.
 * @property ?CarbonImmutable $ends_at When it lifts by itself; null while it holds until lifted.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('blocked_addresses')]
#[Fillable(['range', 'reason', 'blocked_by_person', 'blocked_by_integration_key_id', 'ends_at'])]
final class BlockedAddress extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;

    /**
     * How a moment is given to the database: with its microseconds and its offset, so the session's own
     * time zone cannot shift it and the columns' precision is kept.
     */
    public const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * The format the model writes its moments in.
     */
    #[\Override]
    public function getDateFormat(): string
    {
        return self::MOMENT_FORMAT;
    }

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
            'range' => AuditClass::Ordinary,
            'reason' => AuditClass::Ordinary,
            'blocked_by_person' => AuditClass::Ordinary,
            'blocked_by_integration_key_id' => AuditClass::Ordinary,
            'ends_at' => AuditClass::Ordinary,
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
            'blocked_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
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
            'blocked_by_integration_key_id' => 'integer',
            'ends_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
