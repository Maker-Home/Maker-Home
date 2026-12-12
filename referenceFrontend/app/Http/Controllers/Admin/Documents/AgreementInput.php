<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\RefusalCode;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;

/**
 * The question every agreement form asks (docs/design.md AGR-3, W-18): whether signatures expire with
 * time, with "no" chosen to start with, and where they do, the whole days a signature counts. Its answer
 * is the API's `signatureLifetimeDays`. A form that says yes with no number, or with one that is not a
 * whole number, cannot be sent at all, so it is answered here as the API answers a malformed field, on
 * that field; the API judges the number itself.
 *
 * A document's page asks it in its Signing card, beside whether the document must be signed and whether it
 * holds a membership until it is ({@see self::SIGNED}, {@see self::HOLDS}).
 *
 * The question the form that publishes a version asks as well (AGR-3): whether everyone must sign again,
 * one tick, and where it is ticked, the day by which they must. Its answer is the API's `signAgainBy`. A
 * tick with no day cannot be sent, so it is answered here on the day's field; the API judges the day.
 */
final readonly class AgreementInput
{
    /** The tick that says a document must be signed, `1` where it is ticked, after a hidden `0`. */
    public const string SIGNED = 'signing';

    /** The tick that holds a membership until the document is signed, `1` where it is ticked, after a hidden `0`. */
    public const string HOLDS = 'holdsMemberships';

    /** The field of the question, `no` or `yes`. */
    public const string EXPIRES = 'signaturesExpire';

    /** The field of the days, as the operations name it. */
    public const string DAYS = 'signatureLifetimeDays';

    /** The tick that asks everyone to sign again, `yes` where it is ticked. */
    public const string SIGN_AGAIN = 'signAgain';

    /** The field of the day by which everyone must sign again, as the operation names it. */
    public const string SIGN_AGAIN_BY = 'signAgainBy';

    /**
     * Whole days a signature counts, as the form answers the question.
     *
     * @param  Request  $request  The form.
     * @return int|ShownRefusal|null Null for signatures that never expire, chosen or left as it was;
     *                               `invalidArgument`, on the days, for a yes without a whole number.
     */
    public static function lifetime(Request $request): int|ShownRefusal|null
    {
        if (FormInput::text($request, self::EXPIRES) !== 'yes') {
            return null;
        }
        $days = FormInput::wholeNumber($request, self::DAYS, 'Give the days a signature counts as a whole number.');

        return $days ?? new ShownRefusal(RefusalCode::InvalidArgument->value, 'Say how many days a signature counts, or choose that signatures do not expire.', [self::DAYS => 'Give a whole number of days.']);
    }

    /**
     * The day by which everyone must sign again, as the form answers the question.
     *
     * @param  Request  $request  The form.
     * @return string|ShownRefusal|null Null where the tick is not ticked, whatever the day's field holds;
     *                                  the day as typed (`Y-m-d`) where it is; `invalidArgument`, on the day, for
     *                                  a tick with no day.
     */
    public static function signAgainBy(Request $request): string|ShownRefusal|null
    {
        if (FormInput::text($request, self::SIGN_AGAIN) !== 'yes') {
            return null;
        }
        $sentence = 'Choose the day by which everyone must sign again.';

        return FormInput::filled($request, self::SIGN_AGAIN_BY) ?? new ShownRefusal(RefusalCode::InvalidArgument->value, $sentence, [self::SIGN_AGAIN_BY => $sentence]);
    }
}
