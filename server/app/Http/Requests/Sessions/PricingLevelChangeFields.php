<?php

declare(strict_types=1);

namespace App\Http\Requests\Sessions;

use App\Http\Requests\ApiRequest;
use Illuminate\Validation\Validator;

/**
 * Whether and until when a person changes the pricing level of their own registration (EVT-44), as a
 * program sends it for its sessions: a number of seconds before the
 * session starts, or null to follow the organization's setting, and whether a change is allowed at all. Their
 * words, said once here, are the words of every operation that takes them.
 */
final class PricingLevelChangeFields
{
    /** The field of the seconds. */
    public const string FIELD = 'pricingLevelChangeSecondsBefore';

    /** The field of whether a change is allowed. */
    public const string ALLOWED = 'pricingLevelChangeAllowed';

    /** The most seconds: a year of 365 days. */
    public const int MOST_SECONDS = 31_536_000;

    /** What the seconds are. */
    public const string WORDS = 'Until how many seconds before the session starts a person changes the pricing level of their own registration, their child\'s, or one they registered and paid for, from 0 to 31536000; null for the setting sessionPricingLevelChangeSecondsBefore, which allows none until it is set. Sent with pricingLevelChangeAllowed false it is refused with invalidArgument, and a number sent alone allows a change. An admin who manages events, and an instructor of the session, change it until attendance is submitted whatever it says. It matters only where several levels are offered.';

    /** What the allowed field is. */
    public const string ALLOWED_WORDS = 'Whether a person changes the pricing level of their own registration at all: false allows no change, whatever the setting sessionPricingLevelChangeSecondsBefore says, and takes away the seconds; true allows it until pricingLevelChangeSecondsBefore, or follows the setting where those are null.';

    /** What is said where both are sent and disagree. */
    public const string BOTH_WORDS = 'Seconds are sent only where a change is allowed.';

    /**
     * The rules of the field.
     *
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [self::FIELD => ['sometimes', 'nullable', 'integer:strict', 'min:0', 'max:'.self::MOST_SECONDS], self::ALLOWED => ['sometimes', 'boolean:strict']];
    }

    /**
     * The check the rules cannot state: seconds are not sent with a change not allowed.
     *
     * @param  ApiRequest  $request  The request, its input as sent.
     * @return \Closure(Validator): void
     */
    public static function after(ApiRequest $request): \Closure
    {
        $seconds = $request->input(self::FIELD);
        $allowed = $request->input(self::ALLOWED);

        return static function (Validator $validator) use ($seconds, $allowed): void {
            if ($allowed === false && is_int($seconds)) {
                $validator->errors()->add(self::FIELD, self::BOTH_WORDS);
            }
        };
    }

    /**
     * Whether a change is allowed, as sent; null where not sent.
     *
     * @param  array<string, mixed>  $body  The validated input.
     */
    public static function allowed(array $body): ?bool
    {
        $sent = $body[self::ALLOWED] ?? null;

        return is_bool($sent) ? $sent : null;
    }

    /**
     * Whether the field was sent, as a number or as null.
     *
     * @param  array<string, mixed>  $body  The validated input.
     */
    public static function sent(array $body): bool
    {
        return array_key_exists(self::FIELD, $body);
    }

    /**
     * The seconds as sent; null where none were sent or null was.
     *
     * @param  array<string, mixed>  $body  The validated input.
     */
    public static function of(array $body): ?int
    {
        $sent = $body[self::FIELD] ?? null;

        return is_int($sent) ? $sent : null;
    }
}
