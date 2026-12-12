<?php

declare(strict_types=1);

namespace App\Http\Requests\Events;

use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Whether a person's cancel after the time for changing the pricing level keeps the materials fee
 * (docs/design.md EVT-7), as a course sends it for its classes and a general event for itself. It is set
 * only where that time is set ({@see PricingLevelChangeFields}). Its words, said once here, are the words of
 * every operation that takes it.
 */
final class KeepsMaterialsFeeFields
{
    /** The field. */
    public const string FIELD = 'keepsMaterialsFee';

    /** What the field is. */
    public const string WORDS = 'Whether a person\'s cancel after the time for changing the pricing level (pricingLevelChangeHoursBefore) gives back nothing of the materials fee, since the supplies are bought by then; the seat is given back by the event\'s terms either way. It is true only where that time is set, and refused with invalidArgument otherwise. An event the organization cancels or moves still gives everything back.';

    /** What a person reads beside the field where no time for changing is set. */
    public const string NEEDS_TIME = 'Set until when people may change their option first.';

    /**
     * The rules of the field.
     *
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [self::FIELD => ['sometimes', 'boolean:strict']];
    }

    /**
     * Whether the field was sent.
     *
     * @param  array<string, mixed>  $body  The validated input.
     */
    public static function sent(array $body): bool
    {
        return array_key_exists(self::FIELD, $body);
    }

    /**
     * The value as sent; false where it was not sent.
     *
     * @param  array<string, mixed>  $body  The validated input.
     */
    public static function of(array $body): bool
    {
        return ($body[self::FIELD] ?? false) === true;
    }

    /**
     * The refusal of keeping the materials fee where no time for changing the pricing level is set.
     *
     * @param  bool  $keeps  Whether it keeps the fee, as it would stand.
     * @param  ?int  $hours  Until how many hours before the first meeting a person changes the level, as it would stand.
     * @return ?Refusal `invalidArgument` naming the field; null where it may stand.
     */
    public static function refusal(bool $keeps, ?int $hours): ?Refusal
    {
        return $keeps && $hours === null
            ? StandardRefusals::invalidArgument([self::FIELD => self::NEEDS_TIME], 'keepsMaterialsFee is true only where pricingLevelChangeHoursBefore is set (EVT-7).')
            : null;
    }
}
