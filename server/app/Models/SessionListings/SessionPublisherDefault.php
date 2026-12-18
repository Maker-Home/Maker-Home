<?php

declare(strict_types=1);

namespace App\Models\SessionListings;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Sessions\ProgramType;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Integrations\PluginRecord;
use App\Models\People\WritesMoments;
use App\Services\SessionListings\SessionPublisherDefaultRepository;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Whether a place a session is posted to posts one type of session by default (docs/design.md EVT-38): the
 * place is a plugin, the type a class or an event. A place with no row for a type posts it. Written
 * only through {@see SessionPublisherDefaultRepository}, when an admin sets the place's defaults.
 *
 * @property int $id
 * @property string $public_id
 * @property int $plugin_id The place's plugin.
 * @property ProgramType $program_type The type of session.
 * @property bool $posted Whether the place posts that type by default.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('session_publisher_defaults')]
#[Fillable(['plugin_id', 'program_type', 'posted'])]
final class SessionPublisherDefault extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: nothing here is a secret or a contact detail.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        $classes = [];
        foreach (['public_id', 'plugin_id', 'program_type', 'posted'] as $column) {
            $classes[$column] = AuditClass::Ordinary;
        }

        return $classes;
    }

    /**
     * What each reference column refers to.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return ['plugin_id' => AuditReference::toRecord(PluginRecord::class)];
    }

    /**
     * The trail names a publisher's default through its plugin (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'plugin_id';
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
            'program_type' => ProgramType::class,
            'posted' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
