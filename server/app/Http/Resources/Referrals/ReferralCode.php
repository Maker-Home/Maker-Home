<?php

declare(strict_types=1);

namespace App\Http\Resources\Referrals;

use App\Support\Contract\Example;

/**
 * A member's referral code, as the API gives it to them (REF-1, SEC-10): the code and the
 * link to the join page that carries it, which the member hands to a person who may join. It tells nothing
 * of its member.
 */
#[Example(['code' => '7KQ2M9XD', 'link' => 'https://frontend.example.org/join?referral=7KQ2M9XD'])]
final readonly class ReferralCode
{
    /**
     * @param  string  $code  Eight characters of Crockford's base32, upper case. A person who types it may use either case, and I, L and O read as 1, 1 and 0.
     * @param  ?string  $link  The frontend's join page with the code filled in; null while no first-party frontend is registered.
     */
    public function __construct(
        public string $code,
        public ?string $link,
    ) {}
}
