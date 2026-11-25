<?php

declare(strict_types=1);

namespace App\Http\Requests\Registrations;

use App\Support\Registrations\WalkInCodeSent;

/**
 * The field `walkInCode` that both ways of registering take (docs/design.md EVT-40): an object of the
 * event walk-in code's id and its secret, declared once so the two operations send the same object.
 */
final class WalkInCodeFields
{
    /** The field. */
    public const string FIELD = 'walkInCode';

    /** The schema the contract names the object by. */
    public const string SCHEMA = 'walkInCodeInput';

    /** What the contract says of the object. */
    public const string WORDS = 'The event walk-in code the instructor\'s card showed, for a person let in at the door: its id and its secret. It seats the person and the people registered with them, at most the seats of any one call, and no guest comes with it. It lifts, for each of them, registration that has closed, an event that has started, a full event, a certification the course requires and an event for members. A code that is wrong, of another event, or no longer open is refused, one answer whatever the cause. Left out for none.';

    /** The most characters an id or a secret has. */
    private const int MOST_CHARACTERS = 200;

    /**
     * The rules of the field.
     *
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            self::FIELD => ['sometimes', 'array', 'min:1'],
            self::FIELD.'.id' => ['required_with:'.self::FIELD, 'string', 'max:'.self::MOST_CHARACTERS],
            self::FIELD.'.secret' => ['required_with:'.self::FIELD, 'string', 'max:'.self::MOST_CHARACTERS],
        ];
    }

    /**
     * The code as sent; null where none was.
     *
     * @param  array<string, mixed>  $validated  The request's validated input.
     */
    public static function of(array $validated): ?WalkInCodeSent
    {
        $sent = $validated[self::FIELD] ?? null;
        $id = is_array($sent) ? ($sent['id'] ?? null) : null;
        $secret = is_array($sent) ? ($sent['secret'] ?? null) : null;

        return is_string($id) && is_string($secret) ? new WalkInCodeSent($id, $secret) : null;
    }
}
