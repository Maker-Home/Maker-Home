<?php

declare(strict_types=1);

namespace App\Models\Integrations;

use App\Contracts\AuditedRecord;
use App\Contracts\Referable;
use App\Enums\AuditClass;
use App\Enums\Integrations\PluginState;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Services\Integrations\PluginRecords;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * An installed plugin's record (docs/design.md INT-2, INT-15, SEC-25): its name, which is its folder's,
 * whether an admin switched it on or off, and the manifest it runs with, kept from the first time an admin
 * enables it and again each time an update changes it ({@see PluginRecords::keepManifest()}):
 * its version, its fingerprint, and the keys of its abilities and services. It is made the first time an
 * admin changes the plugin's state, its settings or runs its test, so enabling a plugin is in the audit trail. Its public id is the one the
 * plugin was listed under before it had a record. Written only through {@see PluginRecords}.
 *
 * @property int $id
 * @property string $public_id
 * @property string $name The plugin's name.
 * @property PluginState $state On or off.
 * @property ?string $manifest_version The version its kept manifest gives; null until it keeps one.
 * @property ?string $manifest_hash The SHA-256 of its kept manifest's text, in hex; null until it keeps one.
 * @property ?string $manifest_abilities The keys of the abilities its kept manifest declares, in order, apart by a comma and a space.
 * @property ?string $manifest_services The core services its kept manifest names, in order, apart by a comma and a space.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('plugins')]
#[Fillable(['public_id', 'name', 'state', 'manifest_version', 'manifest_hash', 'manifest_abilities', 'manifest_services'])]
final class PluginRecord extends Model implements AuditedRecord, Referable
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
            'manifest_version' => AuditClass::Ordinary,
            'manifest_hash' => AuditClass::Ordinary,
            'manifest_abilities' => AuditClass::Ordinary,
            'manifest_services' => AuditClass::Ordinary,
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
            'state' => PluginState::class,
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
     * The name a reference gives it: the plugin's name.
     */
    #[\Override]
    public function referenceName(): string
    {
        return $this->name;
    }
}
