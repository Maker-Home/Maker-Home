<?php

declare(strict_types=1);

namespace App\Http\Requests\Events;

/**
 * Whether a person's cancel after the full-refund deadline keeps the materials fee whole (docs/design.md
 * EVT-7), as a course sends it for its classes and a general event for itself. Its words, said once here, are
 * the words of every operation that takes it.
 */
final class KeepsMaterialsFeeFields
{
    /** The field. */
    public const string FIELD = 'keepsMaterialsFee';

    /** What the field is. */
    public const string WORDS = 'Whether a person\'s cancel after the full-refund deadline (cancelHoursBefore) gives back nothing of the materials fee, since the supplies are bought by then; the seat is given back less the cancellation fee either way, and where this is false the materials fee is given back less the same fee. An event the organization cancels or moves still gives everything back.';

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
}
