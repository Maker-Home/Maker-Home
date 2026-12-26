<?php

declare(strict_types=1);

namespace App\Http\Requests\Sessions;

use App\Support\Sessions\StatedTerms;

/**
 * A session's terms for registering and canceling (EVT-3, EVT-7), as a session sends them for
 * itself and a program for the sessions it starts: the seconds before the session starts until which a cancel
 * gives back everything, the cancellation fee after that, and the seconds before the session starts at which
 * registration closes. Each is a whole number, or null for the organization's setting. Their words, said
 * once here, are the words of every operation that takes them.
 */
final class SessionTermsFields
{
    /** The seconds of the full refund. */
    public const string CANCEL_SECONDS = StatedTerms::CANCEL_SECONDS;

    /** The cancellation fee after them. */
    public const string CANCELLATION_FEE = StatedTerms::CANCELLATION_FEE;

    /** The seconds registration closes before the start. */
    public const string CLOSES_SECONDS = StatedTerms::CLOSES_SECONDS;

    /** The fields, in order. */
    public const array FIELDS = [self::CANCEL_SECONDS, self::CANCELLATION_FEE, self::CLOSES_SECONDS];

    /** The most seconds: a year of 365 days. */
    public const int MOST_SECONDS = 31_536_000;

    /** What the seconds of the full refund are. */
    public const string CANCEL_WORDS = 'The seconds before the session starts until which a person who cancels is given back everything they paid, from 0 to 31536000; null for the setting sessionCancelSecondsBefore.';

    /** What the cancellation fee after them is. */
    public const string CANCELLATION_FEE_WORDS = 'The cancellation fee: the share of what was paid that is kept from a person who cancels after that and before it starts, in whole percent from 0 to 100; null for the setting sessionCancellationFeePercent.';

    /** What the seconds registration closes before the start are. */
    public const string CLOSES_WORDS = 'How many seconds before the session starts registration closes, from 0, at the start, to 31536000; null for the setting sessionRegistrationClosesSecondsBefore. A session moved moves the close with it.';

    /**
     * The rules of the fields.
     *
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            self::CANCEL_SECONDS => ['sometimes', 'nullable', 'integer:strict', 'min:0', 'max:'.self::MOST_SECONDS],
            self::CANCELLATION_FEE => ['sometimes', 'nullable', 'integer:strict', 'min:0', 'max:100'],
            self::CLOSES_SECONDS => ['sometimes', 'nullable', 'integer:strict', 'min:0', 'max:'.self::MOST_SECONDS],
        ];
    }

    /**
     * The terms sent, each as a number or null for the setting; those not sent left out.
     *
     * @param  array<string, mixed>  $body  The validated input.
     */
    public static function of(array $body): StatedTerms
    {
        $sent = [];
        foreach (self::FIELDS as $field) {
            if (array_key_exists($field, $body)) {
                $sent[$field] = is_int($body[$field]) ? $body[$field] : null;
            }
        }

        return StatedTerms::fromFields($sent);
    }
}
