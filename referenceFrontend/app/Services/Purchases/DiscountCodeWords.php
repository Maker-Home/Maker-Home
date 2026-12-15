<?php

declare(strict_types=1);

namespace App\Services\Purchases;

use App\ApiClient\RefusalCode;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;

/**
 * What a purchase's discount code says and takes on a public page (docs/design.md PAY-17, R622), for the
 * part <x-feature::billing.discount-code> on the join page and on a session's held seats: the field the code is typed in,
 * the two sentences a press leaves, and what is said where a press's outcome is not known. Whether a code
 * can be used, what it takes off and why one is refused are the server's alone: nothing here looks at a
 * code, counts a guess or keeps one.
 */
final class DiscountCodeWords
{
    /** The field the code is typed in. */
    public const string FIELD = 'discountCode';

    /** The most characters a code has, as the operation takes it. */
    public const int MOST_CHARACTERS = 40;

    /** What the press that applies a code leaves. */
    public const string APPLIED = 'Discount code applied';

    /** What the press that removes it leaves. */
    public const string REMOVED = 'Discount code removed';

    /** What the part says where the server gave no answer it could stand by, so the press may have gone through. */
    public const string MAY_HAVE_GONE_THROUGH = 'This may have gone through. The price shown is as it stands now.';

    /** The refusals after which a press's outcome is not known. */
    private const array UNSURE = [RefusalCode::Unavailable, RefusalCode::Unexpected];

    /**
     * The code as typed, without the spaces around it; the server reads it in any case.
     *
     * @param  Request  $request  The press.
     */
    public static function typed(Request $request): string
    {
        return trim(FormInput::text($request, self::FIELD));
    }

    /**
     * What the last press left where it was a press of the part: one of its two sentences; null otherwise.
     *
     * @param  ?string  $done  What the last press of the page did.
     */
    public static function doneOf(?string $done): ?string
    {
        return in_array($done, [self::APPLIED, self::REMOVED], true) ? $done : null;
    }

    /**
     * Whether a refusal leaves the press's outcome unknown, so the part says it may have gone through.
     *
     * @param  ShownRefusal  $refusal  The refusal.
     */
    public static function unsure(ShownRefusal $refusal): bool
    {
        return in_array($refusal->knownCode(), self::UNSURE, true);
    }
}
