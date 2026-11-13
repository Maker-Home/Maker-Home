<?php

declare(strict_types=1);

namespace App\Models\Integrations;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Services\Integrations\ProviderSettingValues;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One value a provider's setting was given (docs/design.md INT-6, SEC-4): as JSON text, or, for a
 * secret, the same JSON encrypted through the keyring. Exactly one of the two columns holds it, and a row
 * that holds an encrypted value keeps holding one on every later write. Written only through
 * {@see ProviderSettingValues}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $provider_id The provider's record.
 * @property string $key The setting's key, as the manifest declares it.
 * @property ?string $value The value as JSON text; null for a secret.
 * @property ?string $encrypted_value The value as JSON text, encrypted; null for a setting that is not secret.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('provider_settings')]
#[Fillable(['provider_id', 'key', 'value', 'encrypted_value'])]
final class ProviderSetting extends Model implements AuditedRecord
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
     * Each column's audit class: the encrypted value is a secret, so the trail says it changed and never
     * holds it (AUD-9).
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'provider_id' => AuditClass::Ordinary,
            'key' => AuditClass::Ordinary,
            'value' => AuditClass::Ordinary,
            'encrypted_value' => AuditClass::Secret,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * The provider is named by its record's public id in the trail.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return ['provider_id' => AuditReference::toRecord(ProviderRecord::class)];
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
            'provider_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
