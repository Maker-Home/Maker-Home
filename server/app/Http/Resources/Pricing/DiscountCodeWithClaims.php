<?php

declare(strict_types=1);

namespace App\Http\Resources\Pricing;

use App\Enums\Catalogue\Permission;
use App\Enums\Contract\StringFormat;
use App\Enums\Ledger\InvoiceLineType;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Reference;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Contract\References;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * A discount code with its claims that stand, as reading one code gives it (PAY-17): every
 * fact of {@see DiscountCode}, and each claim not released, the newest first, at most 200, with whether it
 * counts as a use, so an admin can see which orders hold its uses and free one an order holds for good. A write
 * that answers the code gives the claims only to a caller who may view them.
 */
#[Example(['id' => 'Bs5kD8tL', 'code' => 'OPENHOUSE', 'words' => 'Open house: 10% off the first month', 'lineType' => 'membershipTerm', 'shareOffMillionths' => 100000, 'forPersonId' => null, 'usesAllowed' => 50, 'usesPerPerson' => 1, 'uses' => 12, 'startsOn' => '2030-05-01', 'endsOn' => '2030-06-30', 'endedAt' => null, 'appliesByItself' => false, 'createdAt' => '2030-01-15T14:05:00Z', 'updatedAt' => '2030-03-02T19:40:00Z'])]
final readonly class DiscountCodeWithClaims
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
     * @param  ?Reference  $affiliationType  The affiliation type it is limited to, by id and name; null for anyone.
     * @param  bool  $appliesByItself  Whether it applies to people with that affiliation with no code typed.
     * @param  \DateTimeInterface  $createdAt  When it was made.
     * @param  \DateTimeInterface  $updatedAt  When it last changed.
     * @param  list<DiscountCodeClaim>  $claims  Its claims not released, the newest first, at most 200: given to a caller who may view the code or its claims, and left out for one who may only change or end it.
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
        #[ShownWith(Permission::MoneyDiscountCodeView, Permission::MoneyDiscountCodeClaimView)] #[Derived] public array $claims,
    ) {}

    /**
     * The answer for a code and its claims.
     *
     * @param  DiscountCode  $code  The code's own answer.
     * @param  list<DiscountCodeClaim>  $claims  Its claims that stand, the newest first.
     */
    public static function of(DiscountCode $code, array $claims): self
    {
        return new self(
            $code->id, $code->code, $code->words, $code->lineType, $code->amountOff, $code->shareOffMillionths, $code->forPersonId,
            $code->usesAllowed, $code->usesPerPerson, $code->uses, $code->startsOn, $code->endsOn, $code->endedAt, $code->affiliationType, $code->appliesByItself, $code->createdAt,
            $code->updatedAt, $claims,
        );
    }
}
