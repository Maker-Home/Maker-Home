<?php

declare(strict_types=1);

namespace App\Models\Notifications;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\People\SuppressionReason;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\Notifications\SuppressionListService;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One address on the do-not-send list (docs/design.md MSG-6): an email address, or a chat transport's id
 * for an account, that a transport reported as failing for good or whose owner complained, with the
 * message the report was about. At most one row for an address, ignoring case. Every later send obeys
 * it. Made only through {@see SuppressionListService}.
 *
 * @property int $id
 * @property string $public_id
 * @property string $address
 * @property SuppressionReason $reason
 * @property ?int $message_id The message the report was about; null when the report named none known here.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('suppressed_addresses')]
#[Fillable(['address', 'reason', 'message_id'])]
final class SuppressedAddress extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: the address is a person's contact detail.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'address' => AuditClass::Sensitive,
            'reason' => AuditClass::Ordinary,
            'message_id' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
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
        return ['message_id' => AuditReference::toRecord(Message::class)];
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
            'reason' => SuppressionReason::class,
            'message_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
