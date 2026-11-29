<?php

declare(strict_types=1);

namespace App\Models\Hooks;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Hardware\Hardware;
use App\Services\Hooks\WebhookSubscriptions;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * An outgoing webhook subscription (docs/design.md INT-8): an outside address and the hooks it chose,
 * whether its deliveries carry personal data, and the secret each delivery is signed with. Made, changed,
 * listed and removed only through {@see WebhookSubscriptions}.
 *
 * The signing secret is kept encrypted through the keyring and is a secret to the audit trail, which
 * says only that it changed. Removing a subscription ends it now and erases its secret; the row stays,
 * beside its deliveries.
 *
 * @property int $id
 * @property string $public_id
 * @property ?string $address The outside address, an HTTPS URL as it was given; for a hardware's own
 *                            subscription, `http://{address}:{port}/hook` as its report placed it, null
 *                            until it reports a port.
 * @property ?int $hardware_id The piece of hardware whose own subscription it is (HW-7); null for one an admin made.
 * @property list<string> $hooks The names of the hooks it chose.
 * @property bool $carries_personal_data Whether a delivery carries the hook's facts, and not only its ids.
 * @property ?string $encrypted_signing_secret The signing secret, encrypted for the purpose `webhookSigning`;
 *                                             null once the subscription was removed, which erases it.
 * @property ?CarbonImmutable $removed_at When it was removed; null while it holds.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('webhook_subscriptions')]
#[Fillable(['address', 'hardware_id', 'hooks', 'carries_personal_data', 'encrypted_signing_secret', 'removed_at'])]
final class WebhookSubscription extends Model implements AuditedRecord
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
     * Each column's audit class: the encrypted secret is a secret, so the trail never holds it (AUD-9).
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'address' => AuditClass::Ordinary,
            'hardware_id' => AuditClass::Ordinary,
            'hooks' => AuditClass::Ordinary,
            'carries_personal_data' => AuditClass::Ordinary,
            'encrypted_signing_secret' => AuditClass::Secret,
            'removed_at' => AuditClass::Ordinary,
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
        return ['hardware_id' => AuditReference::toRecord(Hardware::class)];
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
            'hardware_id' => 'integer',
            'hooks' => 'array',
            'carries_personal_data' => 'boolean',
            'removed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
