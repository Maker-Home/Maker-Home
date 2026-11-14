<?php

declare(strict_types=1);

namespace App\Models\CheckoutGuard;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\CheckoutGuard\CheckoutGuardPauseCause;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Services\CheckoutGuard\CheckoutPauses;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A pause of public checkout (docs/design.md SEC-12, SEC-29): from its moment until it is resumed, no
 * public payment form starts a checkout, and a signed-in member paying their own invoice still can. At
 * most one holds at a time. Made and resumed only through {@see CheckoutPauses}; who made it and who
 * resumed it are in the audit trail, which names the actor of every change.
 *
 * @property int $id
 * @property string $public_id
 * @property CheckoutGuardPauseCause $cause What paused it.
 * @property string $reason Why, in the words of the admin, or of the guard for a pause it made itself.
 * @property CarbonImmutable $paused_at When it began.
 * @property ?CarbonImmutable $resumed_at When checkout was resumed; null while the pause holds.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('checkout_pauses')]
#[Fillable(['cause', 'reason', 'paused_at', 'resumed_at'])]
final class CheckoutPause extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;

    /**
     * How a moment is given to the database: with its microseconds and its offset, so the session's own
     * time zone cannot shift it and the columns' precision is kept.
     */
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
            'cause' => AuditClass::Ordinary,
            'reason' => AuditClass::Ordinary,
            'paused_at' => AuditClass::Ordinary,
            'resumed_at' => AuditClass::Ordinary,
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
            'cause' => CheckoutGuardPauseCause::class,
            'paused_at' => 'immutable_datetime',
            'resumed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
