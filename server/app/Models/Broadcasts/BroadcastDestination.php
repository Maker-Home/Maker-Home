<?php

declare(strict_types=1);

namespace App\Models\Broadcasts;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Integrations\PluginRecord;
use App\Models\People\WritesMoments;
use App\Services\Broadcasts\BroadcastRepository;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One destination a broadcast is posted to, as a notification's is (MSG-4, SLK-5): the message
 * transport that reaches it, the transport's own id for it, and the name the transport listed for it when
 * it was written, which never follows a later rename. Made and removed only through
 * {@see BroadcastRepository}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $broadcast_id
 * @property int $plugin_id The message transport.
 * @property string $destination
 * @property ?string $name The name the transport listed for the destination when it was written; null where it
 *                         did not list it.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('broadcast_destinations')]
#[Fillable(['broadcast_id', 'plugin_id', 'destination', 'name'])]
final class BroadcastDestination extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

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
            'broadcast_id' => AuditClass::Ordinary,
            'plugin_id' => AuditClass::Ordinary,
            'destination' => AuditClass::Ordinary,
            'name' => AuditClass::Ordinary,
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
            'broadcast_id' => AuditReference::toRecord(Broadcast::class),
            'plugin_id' => AuditReference::toRecord(PluginRecord::class),
        ];
    }

    /**
     * The trail names a destination of a broadcast through its broadcast (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'broadcast_id';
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
            'broadcast_id' => 'integer',
            'plugin_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
