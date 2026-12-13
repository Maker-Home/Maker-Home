<?php

declare(strict_types=1);

namespace App\Models\Integrations;

use App\Contracts\AuditedRecord;
use App\Contracts\Referable;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Services\Integrations\PluginSettingValues;
use App\Support\Audit\AuditReference;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One value a plugin's setting was given (docs/design.md INT-6, SEC-4): as JSON text, or, for a
 * secret, the same JSON encrypted through the keyring. Exactly one of the two columns holds it, and a row
 * that holds an encrypted value keeps holding one on every later write. Written only through
 * {@see PluginSettingValues}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $plugin_id The plugin's record.
 * @property string $key The setting's key, as the manifest declares it.
 * @property ?string $value The value as JSON text; null for a secret.
 * @property ?string $encrypted_value The value as JSON text, encrypted; null for a setting that is not secret.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('plugin_settings')]
#[Fillable(['plugin_id', 'key', 'value', 'encrypted_value'])]
final class PluginSetting extends Model implements AuditedRecord, Referable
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
            'plugin_id' => AuditClass::Ordinary,
            'key' => AuditClass::Ordinary,
            'value' => AuditClass::Ordinary,
            'encrypted_value' => AuditClass::Secret,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * The plugin is named by its record's public id in the trail.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return ['plugin_id' => AuditReference::toRecord(PluginRecord::class)];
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
            'plugin_id' => 'integer',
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
     * The name a reference gives it: the setting's key.
     */
    #[\Override]
    public function referenceName(): string
    {
        return $this->key;
    }
}
