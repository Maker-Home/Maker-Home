<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\ProfileFieldType;

/**
 * A person's value of a field the organization defines, between its form and the API (docs/design.md
 * MEM-13), by the field's type. Every form that sets one (the profile, the Details section of the admin's page of a person,
 * onboarding's step) draws the one input `admin.shared.profileFieldInput`, named `{name}[value]` beside a
 * hidden `{name}[type]`, and reads what it sent back here ({@see fromForm()}). A value is never guessed
 * from its shape: the type sent with it says what it is. Nothing is checked here that the API checks, so a
 * value at fault is sent on as typed and answered in the API's words.
 */
final class ProfileFieldInput
{
    /** The part of a field's input that holds its value. */
    public const string VALUE = 'value';

    /** The part of a field's input that holds its type. */
    public const string TYPE = 'type';

    /** The types whose values are taken from the field's choices. */
    public const array WITH_CHOICES = [ProfileFieldType::Choice, ProfileFieldType::MultipleChoice];

    /** What a select or Confirm sends for yes. */
    public const string YES = 'true';

    /** What a select or Confirm sends for no. */
    public const string NO = 'false';

    /**
     * A field's type, as the API gave it; a type this frontend does not know is drawn and sent as text.
     *
     * @param  ProfileFieldType|string  $type  The type, as the client decoded it.
     */
    public static function typeOf(ProfileFieldType|string $type): ProfileFieldType
    {
        return $type instanceof ProfileFieldType ? $type : (ProfileFieldType::tryFrom($type) ?? ProfileFieldType::Text);
    }

    /**
     * The value a form sent, in its type's form as the API takes it, or null to clear it: a text trimmed;
     * a number read as a whole number or a decimal, and anything else sent on as typed for the API to
     * refuse; a day as typed; true or false; a choice's text; the choices ticked, as a list. Empty, No
     * answer and no tick are each null.
     *
     * @param  array<array-key, mixed>  $sent  The field's input as the form sent it: `type` and `value`.
     * @return string|int|float|bool|list<string>|null
     */
    public static function fromForm(array $sent): string|int|float|bool|array|null
    {
        $type = self::typeOf(is_string($sent[self::TYPE] ?? null) ? $sent[self::TYPE] : '');
        $value = $sent[self::VALUE] ?? null;
        if ($type === ProfileFieldType::MultipleChoice) {
            $ticked = is_array($value) ? self::listOf($value) : [];

            return $ticked === [] ? null : $ticked;
        }
        $typed = is_string($value) ? trim($value) : '';
        if ($typed === '') {
            return null;
        }

        return match ($type) {
            ProfileFieldType::Number => self::number($typed),
            ProfileFieldType::Boolean => $typed === self::YES ? true : ($typed === self::NO ? false : null),
            default => $typed,
        };
    }

    /**
     * A value on record as its input draws it: the text, the number, the day, `true` or `false`, the
     * choice, each as text and empty for none; the choices as a list.
     *
     * @param  ProfileFieldType  $type  The field's type.
     * @param  string|int|float|bool|array<array-key, mixed>|\stdClass|null  $value  The value on record, as the API answered it; null for none.
     * @return string|list<string>
     */
    public static function forForm(ProfileFieldType $type, string|int|float|bool|array|\stdClass|null $value): string|array
    {
        return match ($type) {
            ProfileFieldType::Number => self::numberText($value),
            ProfileFieldType::Boolean => is_bool($value) ? ($value ? self::YES : self::NO) : '',
            ProfileFieldType::MultipleChoice => is_array($value) ? self::listOf($value) : [],
            default => is_string($value) ? $value : '',
        };
    }

    /**
     * A value as hidden fields send it, by each field's name: `{name}[type]`, and `{name}[value]`, or
     * `{name}[value][0]` and on for a list. Confirm sends the value on record so, and the Details section carries
     * the value it was drawn with so.
     *
     * @param  string  $name  The field's input's name, as the form names it (`drawn[profileFields][skills]`).
     * @param  ProfileFieldType  $type  The field's type.
     * @param  string|int|float|bool|array<array-key, mixed>|\stdClass|null  $value  The value, as the API answered it; null for none.
     * @return array<string, string>
     */
    public static function hidden(string $name, ProfileFieldType $type, string|int|float|bool|array|\stdClass|null $value): array
    {
        $fields = [$name.'['.self::TYPE.']' => $type->value];
        $drawn = self::forForm($type, $value);
        if (is_string($drawn)) {
            return [...$fields, $name.'['.self::VALUE.']' => $drawn];
        }
        foreach ($drawn as $place => $choice) {
            $fields[$name.'['.self::VALUE.']['.$place.']'] = $choice;
        }

        return $fields;
    }

    /**
     * A number as the API gives it, written as text; empty where the value is not a number.
     *
     * @param  string|int|float|bool|array<array-key, mixed>|\stdClass|null  $value  The value, as the API answered it.
     */
    public static function numberText(string|int|float|bool|array|\stdClass|null $value): string
    {
        return match (true) {
            is_int($value) => (string) $value,
            is_float($value) => (string) json_encode($value),
            default => '',
        };
    }

    /**
     * The texts of a list, in its order, leaving out anything that is not text or is empty.
     *
     * @param  array<array-key, mixed>  $value  The list, as the API answered it or a form sent it.
     * @return list<string>
     */
    public static function listOf(array $value): array
    {
        $texts = [];
        foreach ($value as $one) {
            if (is_string($one) && $one !== '') {
                $texts[] = $one;
            }
        }

        return $texts;
    }

    /**
     * A number typed: a whole number as an integer and a decimal as a float, where it is written as one
     * and fits; anything else as typed, for the API to refuse in its words.
     *
     * @param  string  $typed  The text typed, trimmed and not empty.
     */
    private static function number(string $typed): int|float|string
    {
        if (preg_match('/^-?\d{1,18}$/', $typed) === 1) {
            return (int) $typed;
        }
        if (preg_match('/^-?(\d+\.\d*|\.\d+)$/', $typed) === 1) {
            return (float) $typed;
        }

        return $typed;
    }
}
