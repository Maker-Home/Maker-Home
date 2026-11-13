<?php

declare(strict_types=1);

namespace App\Models\Integrations;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Integrations\ProviderState;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Services\Integrations\ProviderRecords;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * An installed provider's record (docs/design.md INT-2, INT-15, SEC-25): its name, which is its folder's,
 * and the state an admin gave it. It is made the first time an admin changes the provider's state, its
 * settings or runs its test, so enabling a provider is in the audit trail. Its public id is the one the
 * provider was listed under before it had a record. Written only through {@see ProviderRecords}.
 *
 * @property int $id
 * @property string $public_id
 * @property string $name The provider's name.
 * @property ProviderState $state Its state.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('providers')]
#[Fillable(['public_id', 'name', 'state'])]
final class ProviderRecord extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;

    /** How a moment is given to the database: with its microseconds and its offset. */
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
            'name' => AuditClass::Ordinary,
            'state' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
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
            'state' => ProviderState::class,
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
