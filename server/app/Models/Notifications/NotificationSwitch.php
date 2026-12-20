<?php

declare(strict_types=1);

namespace App\Models\Notifications;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\Notifications\RecordedNotificationSwitches;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Whether one notification is on for the whole organization (docs/design.md NTF-1, MIG-42): at most one for
 * each notification. With none, the notification is off. A notification that is always enabled has none.
 * Made and changed only through {@see RecordedNotificationSwitches}.
 *
 * @property int $id
 * @property string $public_id
 * @property string $notification_key
 * @property bool $enabled
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('notification_switches')]
#[Fillable(['notification_key', 'enabled'])]
final class NotificationSwitch extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: a switch is the system's own setting.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'notification_key' => AuditClass::Ordinary,
            'enabled' => AuditClass::Ordinary,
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
            'enabled' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
