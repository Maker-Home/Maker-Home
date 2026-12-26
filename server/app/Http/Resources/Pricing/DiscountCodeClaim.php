<?php

declare(strict_types=1);

namespace App\Http\Resources\Pricing;

use App\Enums\Pricing\ClaimingOrderType;
use App\Models\Pricing\DiscountRedemption;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * One use of a discount code claimed by an order, as the API gives it (PAY-17): the code,
 * the payer, the order by its type and its own reference, when it was claimed, whether it was released,
 * and whether it counts as a use now.
 */
#[Example(['id' => 'Bs5kD8tL', 'discountCodeId' => 'Hn6bT2sW', 'payerId' => 'Lt4wQ9zN', 'orderType' => 'purchase', 'orderReference' => 'Vc9hM4pQ', 'counts' => true, 'claimedAt' => '2030-05-04T18:30:00Z', 'releasedAt' => null])]
final readonly class DiscountCodeClaim
{
    /**
     * @param  PublicId  $id  The claim's id.
     * @param  string  $discountCodeId  The id of the code it is a use of.
     * @param  ?string  $payerId  The id of the person who pays; null for a purchase's buyer who is not on record until the purchase is completed.
     * @param  ?ClaimingOrderType  $orderType  The type of the order that claimed it; null for a claim with no type recorded, which always counts.
     * @param  string  $orderReference  The order's own reference, within its type.
     * @param  bool  $counts  Whether it counts as a use now: not released, and its order still live.
     * @param  \DateTimeInterface  $claimedAt  When it was claimed.
     * @param  ?\DateTimeInterface  $releasedAt  When it was released, by its order's end or by an admin; null while it stands.
     */
    public function __construct(
        public PublicId $id,
        public string $discountCodeId,
        public ?string $payerId,
        public ?ClaimingOrderType $orderType,
        public string $orderReference,
        #[Derived] public bool $counts,
        public \DateTimeInterface $claimedAt,
        public ?\DateTimeInterface $releasedAt,
    ) {}

    /**
     * The answer for a claim.
     *
     * @param  DiscountRedemption  $claim  The claim, saved.
     * @param  array{payer: ?string, code: string}  $publicIds  The public ids of its payer and its code.
     * @param  bool  $counts  Whether it counts as a use now.
     */
    public static function of(DiscountRedemption $claim, array $publicIds, bool $counts): self
    {
        return new self(
            $claim->publicId(),
            $publicIds['code'],
            $publicIds['payer'],
            $claim->order_type,
            $claim->order_reference,
            $counts && $claim->released_at === null,
            $claim->created_at,
            $claim->released_at,
        );
    }
}
