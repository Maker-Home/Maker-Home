<?php

declare(strict_types=1);

namespace App\Http\Resources\InstructorPay;

use App\Enums\Contract\StringFormat;
use App\Enums\Ledger\LedgerOutsideMethod;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Reference;
use App\Support\Contract\Derived;
use App\Support\Contract\Format;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * A payment the treasurer made to an instructor outside the system, as the API gives it (docs/design.md
 * INS-6): how and when it was paid, the approved lines of earnings it covers in full, and its amount, their
 * total. Who recorded it is a person or an integration key. One recorded by mistake is voided and still
 * given, with its void; its lines are then owed again.
 */
final readonly class InstructorPayment
{
    /**
     * @param  PublicId  $id  The payment's id.
     * @param  Reference  $instructor  Whom it was paid to.
     * @param  LedgerOutsideMethod  $method  How it was paid.
     * @param  ?string  $reference  The check's number or the transfer's reference; null for cash given none.
     * @param  string  $paidOn  The day it was paid, in the organization's time zone.
     * @param  ?string  $note  A note; null for none.
     * @param  Money  $amount  The total of its lines, above nothing: a line below nothing is netted against the others. Derived.
     * @param  list<InstructorEarning>  $earnings  The lines it covers, the oldest first.
     * @param  \DateTimeInterface  $recordedAt  When it was recorded.
     * @param  ?Reference  $recordedBy  The person who recorded it; null to a caller not signed in, and where a key did.
     * @param  ?Reference  $recordedByIntegrationKey  The integration key that recorded it, where a key did; null where a person did.
     * @param  ?InstructorPaymentVoid  $void  Its void, where it was recorded by mistake and voided; null while it stands.
     */
    public function __construct(
        public PublicId $id,
        #[References('person')] public Reference $instructor,
        public LedgerOutsideMethod $method,
        public ?string $reference,
        #[Format(StringFormat::Date)] public string $paidOn,
        public ?string $note,
        #[Derived] public Money $amount,
        public array $earnings,
        public \DateTimeInterface $recordedAt,
        #[References('person')] public ?Reference $recordedBy,
        #[References('integrationKey')] public ?Reference $recordedByIntegrationKey,
        public ?InstructorPaymentVoid $void,
    ) {}
}
