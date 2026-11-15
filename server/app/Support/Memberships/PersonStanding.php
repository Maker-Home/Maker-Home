<?php

declare(strict_types=1);

namespace App\Support\Memberships;

use App\Enums\Memberships\Standing;
use App\Models\Memberships\Membership;

/**
 * A person's standing at a moment (docs/design.md MEM-6, MEM-2, MEM-10): the best standing among the
 * memberships that cover them, as holder or as one of the household a family membership covers, and
 * suspended whenever the person is, whatever those say, with that membership's paid-through day. A
 * person no membership covers stands nowhere: their standing is none, and so are the membership and
 * the day. Nothing of it is stored (P6).
 */
final readonly class PersonStanding
{
    /**
     * @param  ?Standing  $standing  The standing; null for none.
     * @param  ?Membership  $membership  The membership it comes from; null for none, and for a suspended
     *                                   person no membership covers.
     * @param  ?string  $paidThrough  The last day that membership is paid for, `Y-m-d`, by its spans'
     *                                latest corrections and its end; null with no membership, or none
     *                                recorded.
     */
    public function __construct(
        public ?Standing $standing,
        public ?Membership $membership,
        public ?string $paidThrough = null,
    ) {}

    /**
     * Whether no membership covers the person and they are not suspended.
     */
    public function isNone(): bool
    {
        return $this->standing === null;
    }
}
