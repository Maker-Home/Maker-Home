<?php

declare(strict_types=1);

namespace App\Support\Referrals;

use App\Enums\Referrals\ReferralStatus;
use App\Models\People\Person;
use App\Support\PublicId;

/**
 * What a person's record says of their referrals (REF-1, REF-4): their code, how many of the
 * referrals they made stand each way, and the referral they joined by, worked out at each read.
 */
final readonly class PersonReferralDetails
{
    /**
     * @param  ?string  $code  Their referral code; null until they asked for one.
     * @param  array<string, int>  $counts  How many referrals they made stand each way, by every value of {@see ReferralStatus}.
     * @param  ?PublicId  $referredById  The referral they joined by; null where they joined by none.
     * @param  ?Person  $referrer  The member who referred them; null where they joined by none.
     * @param  ?ReferralStatus  $referredStatus  Where that referral stands; null where they joined by none.
     * @param  ?string  $link  The frontend's join page with their code filled in; null where they have no code, or while no first-party frontend is registered.
     */
    public function __construct(
        public ?string $code,
        public array $counts,
        public ?PublicId $referredById,
        public ?Person $referrer,
        public ?ReferralStatus $referredStatus,
        public ?string $link = null,
    ) {}

    /**
     * The facts of a person with no code and no referral.
     */
    public static function none(): self
    {
        return new self(null, array_fill_keys(array_map(static fn (ReferralStatus $status): string => $status->value, ReferralStatus::cases()), 0), null, null, null);
    }
}
