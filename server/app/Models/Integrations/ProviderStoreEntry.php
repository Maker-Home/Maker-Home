<?php

declare(strict_types=1);

namespace App\Models\Integrations;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Services\Integrations\ProviderStores;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One value a provider keeps in its own store (docs/design.md INT-6, SEC-4), as JSON text, or, for a
 * secret, as text encrypted through the keyring. Exactly one of the two columns holds it. Its shape is the
 * provider's own. Written only through {@see ProviderStores}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $provider_id The provider's record.
 * @property string $key The provider's own key.
 * @property ?string $value The value, as JSON text; null for a secret.
 * @property ?string $encrypted_value The secret, encrypted; null for a value that is not secret.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('provider_store_entries')]
#[Fillable(['provider_id', 'key', 'value', 'encrypted_value'])]
final class ProviderStoreEntry extends Model implements AuditedRecord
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
