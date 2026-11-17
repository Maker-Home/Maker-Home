<?php

declare(strict_types=1);

namespace App\Models\Payments;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Enums\Integrations\PaymentMethodType;
use App\Enums\Payments\PaymentsMethodEnd;
use App\Http\Resources\Billing\BillingAccountSummary;
use App\Http\Resources\Payments\PaymentsSavedMethod;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Integrations\PluginRecord;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Payments\PaymentMethods;
use App\Support\Audit\AuditReference;
use App\Support\Audit\PersonField;
use App\Support\Audit\PersonFields;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A payment method a payment company keeps for a person (docs/design.md PAY-3, PAY-46, INT-13): the
 * payment company's token, kept encrypted under the keyring, and the hints the payment company gave with it, which are
 * all a person sees of it. It stays with the payment company that issued it. It is the person's saved method from
 * the moment it was saved until it ended, and a person has one at a time; a method handed over from
 * another payment company waits, never saved, until its plugin says the payment company holds it. Its token is a secret: no
 * audit entry holds it. Written only through {@see PaymentMethods}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id Whose it is.
 * @property int $plugin_id The plugin of the payment company that keeps it.
 * @property string $token The payment company's token, encrypted under the keyring.
 * @property PaymentMethodType $type
 * @property ?string $brand
 * @property ?string $last_four
 * @property ?int $expiry_month
 * @property ?int $expiry_year
 * @property ?int $handed_over_from_id The method it was handed over from, for one a company handed to another.
 * @property ?CarbonImmutable $saved_at When it became the saved one; null while a hand-over waits.
 * @property ?CarbonImmutable $ended_at When it stopped being one, or the hand-over was given up.
 * @property ?PaymentsMethodEnd $end_reason
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('payment_methods')]
#[Fillable(['person_id', 'plugin_id', 'token', 'type', 'brand', 'last_four', 'expiry_month', 'expiry_year', 'handed_over_from_id', 'saved_at', 'ended_at', 'end_reason'])]
final class PaymentMethod extends Model implements AuditedRecord, RecordOfPerson
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: the token is a secret, and its hints, which say something of the
     * person's card, are sensitive (AUD-9).
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'plugin_id' => AuditClass::Ordinary,
            'token' => AuditClass::Secret,
            'type' => AuditClass::Ordinary,
            'brand' => AuditClass::Sensitive,
            'last_four' => AuditClass::Sensitive,
            'expiry_month' => AuditClass::Sensitive,
            'expiry_year' => AuditClass::Sensitive,
            'handed_over_from_id' => AuditClass::Ordinary,
            'saved_at' => AuditClass::Ordinary,
            'ended_at' => AuditClass::Ordinary,
            'end_reason' => AuditClass::Ordinary,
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
        return [
            'person_id' => AuditReference::toRecord(Person::class),
            'plugin_id' => AuditReference::toRecord(PluginRecord::class),
            'handed_over_from_id' => AuditReference::toRecord(self::class),
        ];
    }

    /**
     * A saved method's hints are fields of the person who saved it, read in the trail by whoever may see
     * that person's money today: the class of the saved method's answer and of the billing summary that
     * carries its hints (AUD-7, AUD-9).
     */
    #[\Override]
    public static function auditPersonFields(): PersonFields
    {
        return new PersonFields(
            [
                'brand' => [new PersonField(PaymentsSavedMethod::class, 'brand'), new PersonField(BillingAccountSummary::class, 'savedMethod')],
                'last_four' => [new PersonField(PaymentsSavedMethod::class, 'lastFour'), new PersonField(BillingAccountSummary::class, 'savedMethod')],
                'expiry_month' => [new PersonField(PaymentsSavedMethod::class, 'expiryMonth'), new PersonField(BillingAccountSummary::class, 'savedMethod')],
                'expiry_year' => [new PersonField(PaymentsSavedMethod::class, 'expiryYear'), new PersonField(BillingAccountSummary::class, 'savedMethod')],
            ],
            'person_id',
        );
    }

    /**
     * Whether it is the person's saved method now.
     */
    public function isLive(): bool
    {
        return $this->saved_at !== null && $this->ended_at === null;
    }

    /**
     * The row key of the person it belongs to.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->person_id;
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
            'person_id' => 'integer',
            'plugin_id' => 'integer',
            'type' => PaymentMethodType::class,
            'expiry_month' => 'integer',
            'expiry_year' => 'integer',
            'handed_over_from_id' => 'integer',
            'saved_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'end_reason' => PaymentsMethodEnd::class,
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
