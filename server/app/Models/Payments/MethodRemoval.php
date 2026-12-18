<?php

declare(strict_types=1);

namespace App\Models\Payments;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Payments\PaymentsRemovalState;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Integrations\PluginRecord;
use App\Models\People\WritesMoments;
use App\Services\Payments\PaymentMethods;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * The removal of a saved method's token at its payment company (docs/design.md PAY-9, PAY-16, PAY-47): ordered
 * in the transaction that ends the method, one for each method, or for a token the company saved at a
 * checkout that was refused here and never kept as a method, and carried out by a worker, which sends
 * it again until the plugin says the payment company no longer holds the token. Written only through
 * {@see PaymentMethods} and its worker.
 *
 * @property int $id
 * @property string $public_id
 * @property ?int $payment_method_id The saved method whose token is removed; null for a token refused here and never saved.
 * @property ?int $plugin_id The plugin of a token never saved; null for a saved method's.
 * @property ?string $encrypted_token A token never saved, encrypted under the keyring; null for a saved method's.
 * @property PaymentsRemovalState $state
 * @property CarbonImmutable $ordered_at
 * @property ?CarbonImmutable $sent_at When it was last sent.
 * @property ?CarbonImmutable $done_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('method_removals')]
#[Fillable(['payment_method_id', 'plugin_id', 'encrypted_token', 'state', 'ordered_at', 'sent_at', 'done_at'])]
final class MethodRemoval extends Model implements AuditedRecord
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
            'payment_method_id' => AuditClass::Ordinary,
            'plugin_id' => AuditClass::Ordinary,
            'encrypted_token' => AuditClass::Secret,
            'state' => AuditClass::Ordinary,
            'ordered_at' => AuditClass::Ordinary,
            'sent_at' => AuditClass::Ordinary,
            'done_at' => AuditClass::Ordinary,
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
            'payment_method_id' => AuditReference::toRecord(PaymentMethod::class),
            'plugin_id' => AuditReference::toRecord(PluginRecord::class),
        ];
    }

    /**
     * The trail names a removal of a saved payment method through its method (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'payment_method_id';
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
            'payment_method_id' => 'integer',
            'plugin_id' => 'integer',
            'state' => PaymentsRemovalState::class,
            'ordered_at' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
            'done_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
