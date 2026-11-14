<?php

declare(strict_types=1);

namespace App\Models\Notifications;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Notifications\WordingVersion;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\Notifications\NotificationWordings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * An admin's wording of one notification in one version, the long or the short, over the default its part
 * declares (docs/design.md NTF-1, D201): at most one for each notification and version, with a subject in
 * the long version and none in the short one. With none, the default is used. Made and changed only
 * through {@see NotificationWordings}.
 *
 * @property int $id
 * @property string $public_id
 * @property string $notification_key
 * @property WordingVersion $version
 * @property ?string $subject
 * @property string $body
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('notification_wordings')]
#[Fillable(['notification_key', 'version', 'subject', 'body'])]
final class NotificationWording extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: wording is the system's own text.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'notification_key' => AuditClass::Ordinary,
            'version' => AuditClass::Ordinary,
            'subject' => AuditClass::Ordinary,
            'body' => AuditClass::Ordinary,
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
            'version' => WordingVersion::class,
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
