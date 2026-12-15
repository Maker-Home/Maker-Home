<?php

declare(strict_types=1);

namespace App\Http\Requests\Sessions;

use App\Support\Sessions\StatedTerms;

/**
 * A session's terms for registering and canceling (docs/design.md EVT-3, EVT-7), as a session sends them for
 * itself and a program for the sessions it starts: the hours before the session starts until which a cancel
 * gives back everything, the cancellation fee after that, and the hours before the session starts at which
 * registration closes. Each is a whole number, or null for the organization's setting. Their words, said
 * once here, are the words of every operation that takes them.
 */
final class SessionTermsFields
{
    /** The hours of the full refund. */
    public const string CANCEL_HOURS = StatedTerms::CANCEL_HOURS;

    /** The cancellation fee after them. */
    public const string CANCELLATION_FEE = StatedTerms::CANCELLATION_FEE;

    /** The hours registration closes before the start. */
    public const string CLOSES_HOURS = StatedTerms::CLOSES_HOURS;

    /** The fields, in order. */
    public const array FIELDS = [self::CANCEL_HOURS, self::CANCELLATION_FEE, self::CLOSES_HOURS];

    /** The most hours: a year. */
    public const int MOST_HOURS = 8760;

    /** What the hours of the full refund are. */
    public const string CANCEL_WORDS = 'The hours before the session starts until which a person who cancels is given back everything they paid, from 0 to 8760; null for the setting sessionCancelHoursBefore.';

    /** What the cancellation fee after them is. */
    public const string CANCELLATION_FEE_WORDS = 'The cancellation fee: the share of what was paid that is kept from a person who cancels after that and before it starts, in whole percent from 0 to 100; null for the setting sessionCancellationFeePercent.';

    /** What the hours registration closes before the start are. */
    public const string CLOSES_WORDS = 'How many hours before the session starts registration closes, from 0, at the start, to 8760; null for the setting sessionRegistrationClosesHoursBefore. A session moved moves the close with it.';

    /**
     * The rules of the fields.
     *
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            self::CANCEL_HOURS => ['sometimes', 'nullable', 'integer:strict', 'min:0', 'max:'.self::MOST_HOURS],
            self::CANCELLATION_FEE => ['sometimes', 'nullable', 'integer:strict', 'min:0', 'max:100'],
            self::CLOSES_HOURS => ['sometimes', 'nullable', 'integer:strict', 'min:0', 'max:'.self::MOST_HOURS],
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
