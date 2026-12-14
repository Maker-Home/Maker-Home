<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Documents;

use App\ApiClient\AgreementRequiredFor;
use App\ApiClient\RefusalCode;
use App\ApiClient\SetDocumentSigningRequest;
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
 * A document's page asks it in its Signing card, beside whether the document must be signed and what it is
 * required for ({@see self::SIGNED}, {@see self::REQUIRED_FOR}).
 *
 * The question the form that publishes a version asks as well (AGR-3): whether everyone must sign again,
 * one tick, and where it is ticked, the day by which they must. Its answer is the API's `signAgainBy`. A
 * tick with no day cannot be sent, so it is answered here on the day's field; the API judges the day.
 */
final readonly class AgreementInput
{
    /** The tick that says a document must be signed, `1` where it is ticked, after a hidden `0`. */
    public const string SIGNED = 'signing';

    /**
     * The ticks of the group Required for, each `1` where it is ticked, after a hidden `0`, by the value of the
     * API's `requiredFor` each stands for, in the order the group draws them (AGR-4).
     */
    public const array REQUIRED_FOR = [
        'membership' => 'requiredForMembership',
        'events' => 'requiredForEvents',
        'access' => 'requiredForAccess',
    ];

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
     * Signing as a new document's form asks it, as setDocumentSigning takes it once the document is made: only
     * where the group was drawn open and sent, its tick ticked, and the document is a text, since a link is
     * never signed.
     *
     * @param  Request  $request  The new document's form.
     * @param  bool  $text  Whether the document made is a text.
     * @return SetDocumentSigningRequest|ShownRefusal|null Null where it need not be signed; `invalidArgument`,
     *                                                     on the days, for a yes without a whole number.
     */
    public static function toSetOnNew(Request $request, bool $text): SetDocumentSigningRequest|ShownRefusal|null
    {
        $requiredFor = self::requiredFor($request);
        if (! $text || $requiredFor === null || FormInput::text($request, self::SIGNED) !== '1') {
            return null;
        }
        $lifetime = self::lifetime($request);

        return $lifetime instanceof ShownRefusal ? $lifetime : new SetDocumentSigningRequest($requiredFor, $lifetime);
    }

    /**
     * What the document is required for, as the group Required for answers it: each value whose tick is ticked,
     * in the group's order; null where the group was not sent, as where it was drawn disabled.
     *
     * @param  Request  $request  The form.
     * @return ?list<AgreementRequiredFor>
     */
    public static function requiredFor(Request $request): ?array
    {
        if (! $request->exists(self::REQUIRED_FOR['membership'])) {
            return null;
        }
        $ticked = [];
        foreach (self::REQUIRED_FOR as $value => $field) {
            if (FormInput::text($request, $field) === '1') {
                $ticked[] = AgreementRequiredFor::from($value);
            }
        }

        return $ticked;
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
