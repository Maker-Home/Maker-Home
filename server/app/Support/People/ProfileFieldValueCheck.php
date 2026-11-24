<?php

declare(strict_types=1);

namespace App\Support\People;

use App\Enums\People\ProfileFieldType;
use App\Models\People\ProfileField;
use App\Services\People\ProfileFields;

/**
 * The one check of a value of a field the organization defines against the field's type (docs/design.md
 * MEM-13), made by {@see ProfileFields::set()} for every value, whoever sets it: the value as it is stored,
 * or the words of its refusal. Each type is sent, stored and answered in one JSON form: a line of text and a
 * date (`YYYY-MM-DD`) as a string, a number as a number, yes or no as true or false, one choice as its
 * text and several as a list of their texts. A choice the person has now is taken though the field no
 * longer offers it, so a value is never lost by a change of the field's choices. Null clears a value of
 * any type; an empty string, an empty list and a value of another JSON type are refused.
 */
final readonly class ProfileFieldValueCheck
{
    /** The most characters a line of text has, its ends trimmed. */
    public const int TEXT_MAX = 1000;

    /** The most digits a number has before its point. */
    public const int WHOLE_DIGITS_MAX = 9;

    /** The most digits a number has after its point. */
    public const int DECIMAL_DIGITS_MAX = 4;

    /** The most choices one value of a multiple choice field holds. */
    public const int CHOSEN_MAX = 100;

    /** The refusal of each type, by its value. */
    private const array REFUSALS = [
        'text' => 'Enter one line of text, up to 1,000 characters.',
        'number' => 'Enter a number, such as 12 or 3.5.',
        'date' => 'Enter a date.',
        'boolean' => 'Choose Yes or No.',
        'choice' => 'Choose one of the choices offered.',
        'multipleChoice' => 'Choose only from the choices offered.',
    ];

    /**
     * @param  string|int|float|bool|list<string>|null  $value  The value as it is stored; null clears it. Null where it is refused.
     * @param  ?string  $refusal  The words of the refusal; null where the value is taken.
     */
    private function __construct(
        public string|int|float|bool|array|null $value,
        public ?string $refusal,
    ) {}

    /**
     * Hold a value sent to the field's type.
     *
     * @param  ProfileField  $field  The field, in use.
     * @param  string|int|float|bool|array<array-key, mixed>|null  $sent  The value as sent; null clears it.
     * @param  string|int|float|bool|list<string>|null  $held  The person's value of the field now; null where they have none.
     */
    public static function of(ProfileField $field, string|int|float|bool|array|null $sent, string|int|float|bool|array|null $held): self
    {
        if ($sent === null) {
            return new self(null, null);
        }
        $value = match ($field->type) {
            ProfileFieldType::Text => self::text($sent),
            ProfileFieldType::Number => self::number($sent),
            ProfileFieldType::Date => self::date($sent),
            ProfileFieldType::Boolean => is_bool($sent) ? $sent : null,
            ProfileFieldType::Choice => self::choice($sent, $field->choices ?? [], $held),
            ProfileFieldType::MultipleChoice => self::choices($sent, $field->choices ?? [], $held),
        };

        return $value === null ? new self(null, self::REFUSALS[$field->type->value]) : new self($value, null);
    }

    /**
     * Whether the value is refused.
     */
    public function refused(): bool
    {
        return $this->refusal !== null;
    }

    /**
     * One line of text, its ends trimmed, of one to the most characters, with no control character.
     *
     * @param  string|int|float|bool|array<array-key, mixed>  $sent  The value sent.
     * @return ?string The text as stored; null for a value refused.
     */
    private static function text(string|int|float|bool|array $sent): ?string
    {
        if (! is_string($sent)) {
            return null;
        }
        $text = trim($sent);
        $length = mb_strlen($text);

        return $length >= 1 && $length <= self::TEXT_MAX && preg_match('/\p{Cc}/u', $text) === 0 ? $text : null;
    }

    /**
     * A number of at most the most digits before its point and after it: a whole number as an integer, a
     * decimal as sent.
     *
     * @param  string|int|float|bool|array<array-key, mixed>  $sent  The value sent.
     * @return int|float|null The number as stored; null for a value refused.
     */
    private static function number(string|int|float|bool|array $sent): int|float|null
    {
        if (is_float($sent) && is_finite($sent) && floor($sent) === $sent && abs($sent) < 10 ** self::WHOLE_DIGITS_MAX) {
            $sent = (int) $sent;
        }
        if (is_int($sent)) {
            return abs($sent) < 10 ** self::WHOLE_DIGITS_MAX ? $sent : null;
        }
        if (! is_float($sent) || ! is_finite($sent)) {
            return null;
        }
        $pattern = '/^-?\d{1,'.self::WHOLE_DIGITS_MAX.'}\.\d{1,'.self::DECIMAL_DIGITS_MAX.'}$/';

        return preg_match($pattern, (string) json_encode($sent)) === 1 ? $sent : null;
    }

    /**
     * A real day, written `YYYY-MM-DD`.
     *
     * @param  string|int|float|bool|array<array-key, mixed>  $sent  The value sent.
     * @return ?string The day as stored; null for a value refused.
     */
    private static function date(string|int|float|bool|array $sent): ?string
    {
        if (! is_string($sent) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $sent, $parts) !== 1) {
            return null;
        }

        return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) ? $sent : null;
    }

    /**
     * One of the field's choices, or the one the person has now.
     *
     * @param  string|int|float|bool|array<array-key, mixed>  $sent  The value sent.
     * @param  list<string>  $choices  The field's choices.
     * @param  string|int|float|bool|list<string>|null  $held  The person's value now.
     * @return ?string The choice as stored; null for a value refused.
     */
    private static function choice(string|int|float|bool|array $sent, array $choices, string|int|float|bool|array|null $held): ?string
    {
        return is_string($sent) && (in_array($sent, $choices, true) || $sent === $held) ? $sent : null;
    }

    /**
     * One to the most of the field's choices, none twice, each offered or among those the person has now,
     * in the order sent.
     *
     * @param  string|int|float|bool|array<array-key, mixed>  $sent  The value sent.
     * @param  list<string>  $choices  The field's choices.
     * @param  string|int|float|bool|list<string>|null  $held  The person's value now.
     * @return ?list<string> The choices as stored; null for a value refused.
     */
    private static function choices(string|int|float|bool|array $sent, array $choices, string|int|float|bool|array|null $held): ?array
    {
        if (! is_array($sent) || ! array_is_list($sent) || $sent === [] || count($sent) > self::CHOSEN_MAX) {
            return null;
        }
        $kept = is_array($held) ? $held : [];
        $chosen = [];
        foreach ($sent as $one) {
            if (! is_string($one) || in_array($one, $chosen, true) || (! in_array($one, $choices, true) && ! in_array($one, $kept, true))) {
                return null;
            }
            $chosen[] = $one;
        }

        return $chosen;
    }
}
