<?php

declare(strict_types=1);

namespace App\Models\Settings;

use App\Contracts\AuditedRecord;
use App\Contracts\Referable;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Services\Settings\SettingsStore;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One stored setting (docs/design.md OPS-16): the value a declared setting has been given, as JSON text,
 * or, for a secret, the same JSON encrypted through the keyring. Exactly one of the two columns holds
 * it, and a row that holds an encrypted value keeps holding one on every later write (SEC-4). Written
 * only through {@see SettingsStore}.
 *
 * @property int $id
 * @property string $public_id
 * @property string $name The setting's lowerCamelCase name, as it is declared.
 * @property ?string $value The value as JSON text; null for a secret.
 * @property ?string $encrypted_value The value as JSON text, encrypted; null for a setting that is not secret.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('settings')]
#[Fillable(['name', 'value', 'encrypted_value'])]
final class Setting extends Model implements AuditedRecord, Referable
{
    use Audited;
    use HasPublicId;

    /**
     * How a moment is given to the database: with its microseconds and its offset, so the session's own
     * time zone cannot shift it.
     */
    public const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /** The column that names a setting in every entry of the trail, as the trail names it. */
    public const string NAMING_FIELD = 'name';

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
            'name' => AuditClass::Ordinary,
            'value' => AuditClass::Ordinary,
            'encrypted_value' => AuditClass::Secret,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * The setting's name names it in every entry: a setting put back to its default loses its row, and
     * its next value is a row with an id of its own, so the name is what one setting's history is read by
     * (AUD-7).
     *
     * @return list<string>
     */
    #[\Override]
    public static function auditNamingFields(): array
    {
        return [self::NAMING_FIELD];
    }

    /**
     * Whether the stored value is encrypted.
     */
    public function isEncrypted(): bool
    {
        return $this->encrypted_value !== null;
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
     * The name a reference gives it: its name, as it is declared.
     */
    #[\Override]
    public function referenceName(): string
    {
        return $this->name;
    }
}
