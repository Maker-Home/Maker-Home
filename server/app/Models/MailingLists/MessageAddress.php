<?php

declare(strict_types=1);

namespace App\Models\MailingLists;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\People\WritesMoments;
use App\Services\MailingLists\ListSubscriptions;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * An email address messages go to, as the mailing lists know it (docs/design.md MSG-5, MSG-11, R56): one
 * row for an address, in lower case, whoever it belongs to and whether or not it is any person's. It is
 * what subscriptions and unsubscribes are kept by, so an unsubscribe stays with the address for ever, and
 * what a link to manage an address's subscriptions is issued for, so a link's token can stand for an
 * address with no person. Kept as written; made only through {@see ListSubscriptions}.
 *
 * @property int $id
 * @property string $public_id
 * @property string $address In lower case.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('message_addresses')]
#[Fillable(['address'])]
final class MessageAddress extends Model implements AuditedRecord
{
    use Audited, KeptAsWritten {
        KeptAsWritten::performUpdate insteadof Audited;
        KeptAsWritten::performDeleteOnModel insteadof Audited;
    }
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: the address is a way to reach somebody, kept apart in the trail.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'address' => AuditClass::Sensitive,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * An address names no person, so a merge moves nothing of it.
     *
     * @return list<string>
     */
    #[\Override]
    public static function personColumns(): array
    {
        return [];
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
}
