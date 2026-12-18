<?php

declare(strict_types=1);

namespace App\Models\Notifications;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Integrations\PluginRecord;
use App\Models\People\WritesMoments;
use App\Services\Notifications\NotificationWordings;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One destination a notification to a destination is posted to, as an admin chose it (docs/design.md
 * SLK-5): the message transport that reaches it and the transport's own name for it. Only a notification
 * whose audience is a destination has any (SLK-9). Made and removed only through
 * {@see NotificationWordings}.
 *
 * @property int $id
 * @property string $public_id
 * @property string $notification_key
 * @property int $plugin_id The message transport.
 * @property string $destination
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('notification_destinations')]
#[Fillable(['notification_key', 'plugin_id', 'destination'])]
final class NotificationDestination extends Model implements AuditedRecord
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
            'notification_key' => AuditClass::Ordinary,
            'plugin_id' => AuditClass::Ordinary,
            'destination' => AuditClass::Ordinary,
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
        return ['plugin_id' => AuditReference::toRecord(PluginRecord::class)];
    }

    /**
     * The trail names a chat channel of a notification through its plugin (AUD-7).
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
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
