<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Agreements;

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
 */
final readonly class AgreementInput
{
    /** The field of the question, `no` or `yes`. */
    public const string EXPIRES = 'signaturesExpire';

    /** The field of the days, as the operations name it. */
    public const string DAYS = 'signatureLifetimeDays';

    /**
     * Whole days a signature counts, as the form answers the question.
     *
     * @param  Request  $request  The form.
     * @return int|ShownRefusal|null Null for signatures that never expire, chosen or left as it was;
     *                               `malformed`, on the days, for a yes without a whole number.
     */
    public static function lifetime(Request $request): int|ShownRefusal|null
    {
        if (FormInput::text($request, self::EXPIRES) !== 'yes') {
            return null;
        }
        $days = FormInput::wholeNumber($request, self::DAYS, 'Give the days a signature counts as a whole number.');

        return $days ?? new ShownRefusal(RefusalCode::Malformed->value, 'Say how many days a signature counts, or choose that signatures do not expire.', [self::DAYS => 'Give a whole number of days.']);
    }
}
