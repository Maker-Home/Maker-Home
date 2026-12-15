<?php

declare(strict_types=1);

namespace App\Models\Purchases;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Purchases\PurchaseSubjectType;
use App\Enums\Purchases\PurchaseType;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Ledger\Invoice;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Models\Pricing\DiscountCode;
use App\Services\Purchases\Purchases;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A purchase (docs/design.md PAY-2, MEM-4, EVT-3): what a person buys before any invoice exists, from an
 * session or a plan, paid at a checkout or completed with nothing to pay. It is named outside by its public
 * id with a secret of its own, of which only the fingerprint is kept: the id is no credential. It holds no
 * person's details. What was typed waits beside it as working state, under the keyring, until it is
 * completed.
 *
 * Where it stands is worked out ({@see Purchases::stateOf()}) and never stored. A merge moves its buyer
 * and the person who started it.
 *
 * @property int $id
 * @property string $public_id
 * @property PurchaseType $type
 * @property string $secret_fingerprint The fingerprint of its secret.
 * @property ?int $buyer_person_id The buyer, where on record; null until completing it makes them.
 * @property ?int $started_by_person_id The person who started it; null for a caller with no person.
 * @property PurchaseSubjectType $subject_type
 * @property string $subject_reference The public id of the session, the plan or the item.
 * @property string $subject_name The session's title, or the plan's or the item's name, when it was made.
 * @property int $quantity Seats, or 1.
 * @property ?string $email_digest A keyed digest of the email typed; null where none was typed.
 * @property string $address_digest A keyed digest of the caller's address.
 * @property ?int $discount_code_id The discount code kept with it; null for none.
 * @property bool $saves_method Whether the card entered is saved for later charges.
 * @property string $currency
 * @property int $total_amount What its lines cost in all, in minor units, as last priced.
 * @property int $credit_applied What of its buyer's credit it holds, in minor units, written at its first
 *                               checkout or its completion; it holds no more than its total.
 * @property CarbonImmutable $expires_at When it stops being payable.
 * @property ?CarbonImmutable $completed_at When its records were made.
 * @property ?CarbonImmutable $canceled_at When the buyer canceled it.
 * @property ?string $unfulfilled_reason Why what it bought could not be given, in plain words.
 * @property ?int $invoice_id The invoice completing it raised.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('purchases')]
#[Fillable(['type', 'secret_fingerprint', 'buyer_person_id', 'started_by_person_id', 'subject_type', 'subject_reference', 'subject_name', 'quantity', 'email_digest', 'address_digest', 'discount_code_id', 'saves_method', 'currency', 'total_amount', 'credit_applied', 'expires_at', 'completed_at', 'canceled_at', 'unfulfilled_reason', 'invoice_id'])]
final class Purchase extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: the secret's fingerprint is a secret, the two digests are ways of
     * finding a person, and the rest is ordinary.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'type' => AuditClass::Ordinary,
            'secret_fingerprint' => AuditClass::Secret,
            'buyer_person_id' => AuditClass::Ordinary,
            'started_by_person_id' => AuditClass::Ordinary,
            'subject_type' => AuditClass::Ordinary,
            'subject_reference' => AuditClass::Ordinary,
            'subject_name' => AuditClass::Ordinary,
            'quantity' => AuditClass::Ordinary,
            'email_digest' => AuditClass::Secret,
            'address_digest' => AuditClass::Secret,
            'discount_code_id' => AuditClass::Ordinary,
            'saves_method' => AuditClass::Ordinary,
            'currency' => AuditClass::Ordinary,
            'total_amount' => AuditClass::Ordinary,
            'credit_applied' => AuditClass::Ordinary,
            'expires_at' => AuditClass::Ordinary,
            'completed_at' => AuditClass::Ordinary,
            'canceled_at' => AuditClass::Ordinary,
            'unfulfilled_reason' => AuditClass::Ordinary,
            'invoice_id' => AuditClass::Ordinary,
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
            'buyer_person_id' => AuditReference::toRecord(Person::class),
            'started_by_person_id' => AuditReference::toRecord(Person::class),
            'discount_code_id' => AuditReference::toRecord(DiscountCode::class),
            'invoice_id' => AuditReference::toRecord(Invoice::class),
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
            'type' => PurchaseType::class,
            'buyer_person_id' => 'integer',
            'started_by_person_id' => 'integer',
            'subject_type' => PurchaseSubjectType::class,
            'quantity' => 'integer',
            'discount_code_id' => 'integer',
            'saves_method' => 'boolean',
            'total_amount' => 'integer',
            'credit_applied' => 'integer',
            'expires_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'canceled_at' => 'immutable_datetime',
            'invoice_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
