<?php

declare(strict_types=1);

namespace App\Http\Resources\InstructorPay;

use App\Contracts\Includes\RecordIncludeName;
use App\Enums\Contract\StringFormat;
use App\Enums\InstructorPay\PersonPaymentInclude;
use App\Enums\Ledger\LedgerExternalMethod;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Reference;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Contract\IncludeDependent;
use App\Support\Contract\References;
use App\Support\Includes\Included;
use App\Support\PublicId;

/**
 * A person payment the treasurer made outside the system, as the API gives it (INS-6): how and when
 * it was paid, and its amount, the total of the approved lines of earnings it covers in full, which are an include
 * of its read. Who recorded
 * it is a person or an integration key. One recorded by mistake is voided and still given, with its void;
 * its lines are then owed again.
 */
#[Example(['id' => 'Bs5kD8tL', 'method' => 'check', 'reference' => '1043', 'paidOn' => '2030-05-20', 'note' => null, 'recordedAt' => '2030-05-04T18:30:00Z'])]
final readonly class PersonPayment
{
    /**
     * @param  PublicId  $id  The payment's id.
     * @param  Reference  $person  Whom it was paid to.
     * @param  LedgerExternalMethod  $method  How it was paid.
     * @param  ?string  $reference  The check's number or the transfer's reference; null for cash given none.
     * @param  string  $paidOn  The day it was paid, in the organization's time zone.
     * @param  ?string  $note  A note; null for none.
     * @param  Money  $amount  The total of its lines, above nothing: a line below nothing is netted against the others. Derived.
     * @param  \DateTimeInterface  $recordedAt  When it was recorded.
     * @param  ?Reference  $recordedBy  The person who recorded it; null to a caller not signed in, and where a key did.
     * @param  ?Reference  $recordedByIntegrationKey  The integration key that recorded it, where a key did; null where a person did.
     * @param  ?PersonPaymentVoid  $void  Its void, for one recorded by mistake and voided; null while it stands.
     * @param  ?array<string, object>  $included  Each include asked for and given, under its name: the first page of its list, in that list's own answer (API-25). Given only by a read that sent `include`, and empty where none was given.
     * @param  ?list<PersonPaymentInclude>  $includable  Every include this caller may be given for this payment, asked for or not, one that waits among them (API-25). Given only by a read that sent `include`.
     * @param  ?list<PersonPaymentInclude>  $includeWaiting  The includes asked for that are held back until the caller confirms it is them (API-25, SEC-59). Given only by a read that sent `include`.
     */
    public function __construct(
        public PublicId $id,
        #[References('person')] public Reference $person,
        public LedgerExternalMethod $method,
        public ?string $reference,
        #[Format(StringFormat::Date)] public string $paidOn,
        public ?string $note,
        #[Derived] public Money $amount,
        public \DateTimeInterface $recordedAt,
        #[References('person')] public ?Reference $recordedBy,
        #[References('integrationKey')] public ?Reference $recordedByIntegrationKey,
        public ?PersonPaymentVoid $void,
        /** @var array<string, object> */
        #[IncludeDependent(PersonPaymentInclude::class)] public ?array $included = null,
        /** @var list<PersonPaymentInclude> */
        #[IncludeDependent(PersonPaymentInclude::class)] public ?array $includable = null,
        /** @var list<PersonPaymentInclude> */
        #[IncludeDependent(PersonPaymentInclude::class)] public ?array $includeWaiting = null,
    ) {}

    /**
     * The payment with what its read gives beside it for the includes named.
     *
     * @param  Included  $included  What the reader of includes gave.
     */
    public function withIncluded(Included $included): self
    {
        return clone ($this, [
            'included' => $included->values,
            'includable' => self::recordIncludes($included->includable),
            'includeWaiting' => self::recordIncludes($included->waiting),
        ]);
    }

    /**
     * The includes of a payment among some names, in their order.
     *
     * @param  list<RecordIncludeName>  $names  The names.
     * @return list<PersonPaymentInclude>
     */
    private static function recordIncludes(array $names): array
    {
        return array_values(array_filter($names, static fn (RecordIncludeName $name): bool => $name instanceof PersonPaymentInclude));
    }
}
