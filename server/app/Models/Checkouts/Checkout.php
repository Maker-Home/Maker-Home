<?php

declare(strict_types=1);

namespace App\Models\Checkouts;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Checkouts\CheckoutMethodSaving;
use App\Enums\Checkouts\CheckoutPurpose;
use App\Enums\Integrations\PaymentFailureReason;
use App\Enums\Payments\PaymentPluginUse;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Integrations\PluginRecord;
use App\Models\Payments\PaymentMethod;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Models\Purchases\Purchase;
use App\Services\Checkouts\Checkouts;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A checkout (docs/design.md PAY-2, PAY-24, PAY-25, section 8.2; decisions 23 and 24 of the plan): a
 * payer's way to pay, or to save a method, through a payment plugin's own fields or pages. It is begun at
 * the plugin under the id of the charge it orders once the payer's entry completes it, so the charge is
 * found by that one reference, and it is named outside by its public id with a secret of its own, of
 * which only the fingerprint is kept: the id is no credential (decision 24).
 *
 * Where it stands is derived ({@see Checkouts::stateOf()}): from the charge under its reference, or, for a
 * checkout that saves a method and charges nothing, from the outcome it records itself. The payer's entry
 * waits for the worker under the keyring and is cleared once what it was given for is settled (PAY-1).
 * What the checkout guard's attempt is rebuilt from is kept with it: the caller's address, the link the
 * payment came through and whether the payer paid while signed in (SEC-12). Its payer's name is never in
 * a public answer, so it is no person's record to the permission function; a merge moves it. One that
 * pays a purchase names the purchase, and names no payer until the purchase's buyer is on record.
 *
 * @property int $id
 * @property string $public_id
 * @property ?int $person_id The payer; null for a checkout of a purchase whose buyer is not on record yet.
 * @property ?int $purchase_id The purchase it pays; null for one that pays invoices or saves a method.
 * @property int $plugin_id The plugin it is begun at.
 * @property CheckoutPurpose $purpose
 * @property string $charge_reference The id of the charge it orders, under which it was begun at the plugin.
 * @property int $amount In minor units; nothing only for one that saves a method and charges nothing.
 * @property string $currency
 * @property string $description What it is for, as the payer's statement may show it.
 * @property CheckoutMethodSaving $method_saving
 * @property string $secret_fingerprint The fingerprint of its secret.
 * @property ?string $company_reference The payment company's own id for it, as its beginning answered.
 * @property ?string $return_state The value that names it on a payer's way back from the company's page.
 * @property ?string $return_address Where a payer sent away comes back after going through with it.
 * @property ?string $cancel_address Where a payer sent away comes back after turning back.
 * @property ?CarbonImmutable $expires_at When the plugin lets it run out; null where it did not say.
 * @property string $attempt_address The caller's address, as the checkout guard counts it.
 * @property ?string $attempt_link The public id of the link the payment came through; null for none.
 * @property bool $attempt_signed_in Whether the payer paid their own invoice while signed in.
 * @property ?int $started_by_person_id The person who started it; null for a caller with no person.
 * @property ?int $started_by_integration_key_id The integration key that started it, where a key called alone; null otherwise.
 * @property ?PaymentPluginUse $plugin_use The column of the payment settings it asked as it was begun, which a retry asks again; null only for one that had finished before it was recorded.
 * @property ?string $encrypted_entry What the payer's entry gave, as JSON under the keyring; null once settled, or before it is completed.
 * @property ?CarbonImmutable $completed_at When the payer's entry completed it.
 * @property ?CarbonImmutable $sent_at When a checkout that only saves a method was last sent to the plugin.
 * @property ?CarbonImmutable $settled_at When a checkout that only saves a method came to stand where it does for good.
 * @property ?int $saved_payment_method_id The method a checkout that only saves a method saved.
 * @property ?PaymentFailureReason $failure_reason Why a checkout that only saves a method saved none.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('checkouts')]
#[Fillable(['person_id', 'purchase_id', 'plugin_id', 'purpose', 'charge_reference', 'amount', 'currency', 'description', 'method_saving', 'secret_fingerprint', 'company_reference', 'return_state', 'return_address', 'cancel_address', 'expires_at', 'attempt_address', 'attempt_link', 'attempt_signed_in', 'started_by_person_id', 'encrypted_entry', 'completed_at', 'sent_at', 'settled_at', 'saved_payment_method_id', 'failure_reason', 'started_by_integration_key_id', 'plugin_use'])]
final class Checkout extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: the secret's fingerprint and the payer's entry are secrets, the
     * caller's address is a person's way of being found, and the rest is ordinary.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'purchase_id' => AuditClass::Ordinary,
            'plugin_id' => AuditClass::Ordinary,
            'purpose' => AuditClass::Ordinary,
            'charge_reference' => AuditClass::Ordinary,
            'amount' => AuditClass::Ordinary,
            'currency' => AuditClass::Ordinary,
            'description' => AuditClass::Ordinary,
            'method_saving' => AuditClass::Ordinary,
            'secret_fingerprint' => AuditClass::Secret,
            'company_reference' => AuditClass::Ordinary,
            'return_state' => AuditClass::Secret,
            'return_address' => AuditClass::Ordinary,
            'cancel_address' => AuditClass::Ordinary,
            'expires_at' => AuditClass::Ordinary,
            'attempt_address' => AuditClass::Sensitive,
            'attempt_link' => AuditClass::Ordinary,
            'attempt_signed_in' => AuditClass::Ordinary,
            'started_by_person_id' => AuditClass::Ordinary,
            'encrypted_entry' => AuditClass::Secret,
            'completed_at' => AuditClass::Ordinary,
            'sent_at' => AuditClass::Ordinary,
            'settled_at' => AuditClass::Ordinary,
            'saved_payment_method_id' => AuditClass::Ordinary,
            'failure_reason' => AuditClass::Ordinary,
            'started_by_integration_key_id' => AuditClass::Ordinary,
            'plugin_use' => AuditClass::Ordinary,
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
            'purchase_id' => AuditReference::toRecord(Purchase::class),
            'plugin_id' => AuditReference::toRecord(PluginRecord::class),
            'started_by_person_id' => AuditReference::toRecord(Person::class),
            'saved_payment_method_id' => AuditReference::toRecord(PaymentMethod::class),
            'started_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * Whether it only saves a method, charging nothing.
     */
    public function savesOnly(): bool
    {
        return $this->amount === 0;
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
            'purchase_id' => 'integer',
            'plugin_id' => 'integer',
            'purpose' => CheckoutPurpose::class,
            'amount' => 'integer',
            'method_saving' => CheckoutMethodSaving::class,
            'expires_at' => 'immutable_datetime',
            'attempt_signed_in' => 'boolean',
            'started_by_person_id' => 'integer',
            'started_by_integration_key_id' => 'integer',
            'completed_at' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
            'settled_at' => 'immutable_datetime',
            'saved_payment_method_id' => 'integer',
            'failure_reason' => PaymentFailureReason::class,
            'plugin_use' => PaymentPluginUse::class,
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
