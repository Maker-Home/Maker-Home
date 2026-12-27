<?php

declare(strict_types=1);

namespace App\Http\Resources\Pricing;

use App\Contracts\Includes\RecordIncludeName;
use App\Enums\Contract\StringFormat;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Pricing\DiscountCodeInclude;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Reference;
use App\Models\People\AffiliationType;
use App\Models\Pricing\DiscountCode as DiscountCodeRecord;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Contract\IncludeDependent;
use App\Support\Contract\References;
use App\Support\Includes\Included;
use App\Support\PublicId;

/**
 * A discount code, as the API gives it (PAY-17): what it takes off, which never changes, its
 * limits, the affiliation type it is limited to and whether it applies by itself, whether it
 * was ended at once, and how many times it is used, counted from its claims that count.
 */
#[Example(['id' => 'Bs5kD8tL', 'code' => 'OPENHOUSE', 'words' => 'Open house: 10% off the first month', 'lineType' => 'membershipTerm', 'shareOffMillionths' => 100000, 'forPersonId' => null, 'usesAllowed' => 50, 'usesPerPerson' => 1, 'uses' => 12, 'startsOn' => '2030-05-01', 'endsOn' => '2030-06-30', 'endedAt' => null, 'appliesByItself' => false, 'createdAt' => '2030-01-15T14:05:00Z', 'updatedAt' => '2030-03-02T19:40:00Z'])]
final readonly class DiscountCode
{
    /**
     * @param  PublicId  $id  The code's id.
     * @param  string  $code  The code a payer types, in capitals.
     * @param  string  $words  What it is, as a line it takes something off says it.
     * @param  ?InvoiceLineType  $lineType  The type of line it applies to; null for any type but a donation.
     * @param  ?Money  $amountOff  The amount it takes off; null where it takes a share.
     * @param  ?int  $shareOffMillionths  The share it takes off, in millionths; null where it takes an amount.
     * @param  ?string  $forPersonId  The id of the one person who may use it; null for anyone.
     * @param  ?int  $usesAllowed  How many uses it has in all; null for no limit.
     * @param  ?int  $usesPerPerson  How many uses one person has; null for no limit.
     * @param  int  $uses  How many times it is used: the uses claimed by orders, less those released and those of an order that is not live.
     * @param  string  $startsOn  The first day it may be used, in the organization's time zone.
     * @param  ?string  $endsOn  The last day it may be used; null for no end.
     * @param  ?\DateTimeInterface  $endedAt  When it was ended at once, after which it is never usable; null for a code not ended.
     * @param  bool  $appliesByItself  Whether it applies to people with that affiliation with no code typed.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  \DateTimeInterface  $updatedAt  When it last changed.
     * @param  ?array<string, object>  $included  Each include asked for and given, under its name: the first page of its list, in that list's own answer (API-25). Given only by a read that sent `include`, and empty where none was given.
     * @param  ?list<DiscountCodeInclude>  $includable  Every include this caller may be given for this code, asked for or not, one that waits among them (API-25). Given only by a read that sent `include`.
     * @param  ?list<DiscountCodeInclude>  $includeWaiting  The includes asked for that are held back until the caller confirms it is them (API-25, SEC-59). Given only by a read that sent `include`.
     */
    public function __construct(
        public PublicId $id,
        public string $code,
        public string $words,
        public ?InvoiceLineType $lineType,
        public ?Money $amountOff,
        public ?int $shareOffMillionths,
        public ?string $forPersonId,
        public ?int $usesAllowed,
        public ?int $usesPerPerson,
        #[Derived] public int $uses,
        #[Format(StringFormat::Date)] public string $startsOn,
        #[Format(StringFormat::Date)] public ?string $endsOn,
        public ?\DateTimeInterface $endedAt,
        #[References('affiliationType')] public ?Reference $affiliationType,
        public bool $appliesByItself,
        public \DateTimeInterface $createdAt,
        public \DateTimeInterface $updatedAt,
        /** @var array<string, object> */
        #[IncludeDependent(DiscountCodeInclude::class)] public ?array $included = null,
        /** @var list<DiscountCodeInclude> */
        #[IncludeDependent(DiscountCodeInclude::class)] public ?array $includable = null,
        /** @var list<DiscountCodeInclude> */
        #[IncludeDependent(DiscountCodeInclude::class)] public ?array $includeWaiting = null,
    ) {}

    /**
     * The code with what its read gives beside it for the includes named.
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
     * The includes of a code among some names, in their order.
     *
     * @param  list<RecordIncludeName>  $names  The names.
     * @return list<DiscountCodeInclude>
     */
    private static function recordIncludes(array $names): array
    {
        return array_values(array_filter($names, static fn (RecordIncludeName $name): bool => $name instanceof DiscountCodeInclude));
    }

    /**
     * The answer for a code.
     *
     * @param  DiscountCodeRecord  $code  The code, saved.
     * @param  int  $uses  How many times it is used.
     * @param  ?string  $forPersonId  The public id of the person it is for; null for anyone.
     * @param  ?AffiliationType  $affiliationType  The affiliation type it is limited to; null for anyone.
     */
    public static function of(DiscountCodeRecord $code, int $uses, ?string $forPersonId, ?AffiliationType $affiliationType): self
    {
        $amountOff = $code->amountOff();

        return new self(
            $code->publicId(),
            $code->code,
            $code->words,
            $code->line_type,
            $amountOff === null ? null : Money::of($amountOff),
            $code->share_off_millionths,
            $forPersonId,
            $code->uses_allowed,
            $code->uses_per_person,
            $uses,
            $code->starts_on,
            $code->ends_on,
            $code->ended_at,
            $affiliationType === null ? null : Reference::byId($affiliationType->publicId(), $affiliationType->name),
            $code->applies_by_itself,
            $code->created_at,
            $code->updated_at,
        );
    }
}
