<?php

declare(strict_types=1);

namespace App\Http\Requests\Events;

use App\Http\Requests\ApiRequest;
use Illuminate\Validation\Validator;

/**
 * The on/off for whether an event asks the agreements the place it is held in requires (docs/design.md EVT-1,
 * AGR-5), as a course sends it for its classes and a general event for itself. It is taken under its old name
 * too, `waiverAsked`, which says the same and goes; both sent and differing is refused. Its words, said once
 * here, are the words of every operation that takes it.
 */
final class AgreementsAskedFields
{
    /** The field. */
    public const string FIELD = 'agreementsAsked';

    /** The field's old name, taken beside it until the screens send the new. */
    public const string OLD_FIELD = 'waiverAsked';

    /** What a course's on/off is. */
    public const string COURSE_WORDS = 'Whether every class of the course asks the agreements the place it is held in requires: its area\'s and each area\'s above it; held elsewhere or with no place, what the areas at the top list; online, none. The course\'s own documents are asked either way, and a door asks what its area requires either way.';

    /** What a general event's on/off is. */
    public const string EVENT_WORDS = 'Whether a general event asks the agreements the place it is held in requires: its area\'s and each area\'s above it; held elsewhere or with no place, what the areas at the top list; online, none. A door asks what its area requires either way.';

    /** What the old name is. */
    public const string OLD_WORDS = 'Deprecated: the same as agreementsAsked, which replaces it. It goes. Sent beside agreementsAsked with another value, it is refused.';

    /**
     * The rules of the field and of its old name.
     *
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            self::FIELD => ['sometimes', 'boolean:strict'],
            self::OLD_FIELD => ['sometimes', 'boolean:strict'],
        ];
    }

    /**
     * The check the rules cannot state: the old name sent beside the new says the same.
     *
     * @param  ApiRequest  $request  The request, its input as sent.
     * @return \Closure(Validator): void
     */
    public static function after(ApiRequest $request): \Closure
    {
        $new = $request->input(self::FIELD);
        $old = $request->input(self::OLD_FIELD);

        return static function (Validator $validator) use ($new, $old): void {
            if (is_bool($new) && is_bool($old) && $new !== $old) {
                $validator->errors()->add(self::OLD_FIELD, 'It says otherwise than agreementsAsked, which replaces it: send agreementsAsked alone.');
            }
        };
    }

    /**
     * The on/off as sent, under either name; null where neither was sent.
     *
     * @param  array<string, mixed>  $body  The validated input.
     */
    public static function of(array $body): ?bool
    {
        $new = $body[self::FIELD] ?? null;
        $old = $body[self::OLD_FIELD] ?? null;

        return is_bool($new) ? $new : (is_bool($old) ? $old : null);
    }
}
