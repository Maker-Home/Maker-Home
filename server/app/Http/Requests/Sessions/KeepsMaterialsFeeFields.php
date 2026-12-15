<?php

declare(strict_types=1);

namespace App\Http\Requests\Sessions;

/**
 * Whether a person's cancel after the full-refund deadline keeps the materials fee whole (docs/design.md
 * EVT-7), as a program sends it for its sessions. Its words, said once here, are
 * the words of every operation that takes it.
 */
final class KeepsMaterialsFeeFields
{
    /** The field. */
    public const string FIELD = 'keepsMaterialsFee';

    /** What the field is. */
    public const string WORDS = 'Whether a person\'s cancel after the full-refund deadline (cancelHoursBefore) gives back nothing of the materials fee, since the supplies are bought by then; the seat is given back less the cancellation fee either way, and where this is false the materials fee is given back less the same fee. A session the organization cancels or moves still gives everything back. Null for the organization\'s setting sessionKeepsMaterialsFee.';

    /**
     * The rules of the field.
     *
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [self::FIELD => ['sometimes', 'nullable', 'boolean:strict']];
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
     * The value as sent; null for the setting, and where it was not sent.
     *
     * @param  array<string, mixed>  $body  The validated input.
     */
    public static function of(array $body): ?bool
    {
        $value = $body[self::FIELD] ?? null;

        return is_bool($value) ? $value : null;
    }
}
