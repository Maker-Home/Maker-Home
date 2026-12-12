<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\RefusalCode;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;

/**
 * The fields of an admin form as text, read as they were sent: a field that is missing, or is not of
 * the shape asked for, reads as empty, and the API then says what is wrong with it (docs/design.md
 * SEC-17). Nothing here trims or corrects a value.
 */
final class FormInput
{
    /**
     * A field of text.
     *
     * @param  Request  $request  The form.
     * @param  string  $field  The field's name.
     */
    public static function text(Request $request, string $field): string
    {
        $value = $request->request->all()[$field] ?? null;

        return is_string($value) ? $value : '';
    }

    /**
     * A field of text, told apart from one not sent.
     *
     * @param  Request  $request  The form.
     * @param  string  $field  The field's name.
     * @return ?string Null when it was not sent as text.
     */
    public static function sent(Request $request, string $field): ?string
    {
        $value = $request->request->all()[$field] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * A field of text that was sent and is not empty.
     *
     * @param  Request  $request  The form.
     * @param  string  $field  The field's name.
     * @return ?string Null when it was not sent, or sent empty.
     */
    public static function filled(Request $request, string $field): ?string
    {
        $value = self::sent($request, $field);

        return $value === null || $value === '' ? null : $value;
    }

    /**
     * A group of fields as `name[...]` sends them, nested as sent, for the caller to read each by its shape.
     *
     * @param  Request  $request  The form.
     * @param  string  $field  The group's name.
     * @return array<array-key, mixed> Empty when it was not sent as a group.
     */
    public static function group(Request $request, string $field): array
    {
        $value = $request->request->all()[$field] ?? null;

        return is_array($value) ? $value : [];
    }

    /**
     * A field sent as several values, such as a set of boxes ticked.
     *
     * @param  Request  $request  The form.
     * @param  string  $field  The field's name.
     * @return list<string>
     */
    public static function values(Request $request, string $field): array
    {
        $values = $request->request->all()[$field] ?? [];
        if (! is_array($values)) {
            return [];
        }

        return array_values(array_filter($values, is_string(...)));
    }

    /**
     * A field sent as named values, such as a choice for each area.
     *
     * @param  Request  $request  The form.
     * @param  string  $field  The field's name.
     * @return array<string, string>
     */
    public static function named(Request $request, string $field): array
    {
        $values = $request->request->all()[$field] ?? [];
        if (! is_array($values)) {
            return [];
        }
        $named = [];
        foreach ($values as $name => $value) {
            if (is_string($value)) {
                $named[(string) $name] = $value;
            }
        }

        return $named;
    }

    /**
     * A box of text with one value on each line; empty lines are left out.
     *
     * @param  Request  $request  The form.
     * @param  string  $field  The field's name.
     * @return list<string>
     */
    public static function lines(Request $request, string $field): array
    {
        $lines = preg_split('/\r\n|\r|\n/', self::text($request, $field)) ?: [];

        return array_values(array_filter($lines, static fn (string $line): bool => trim($line) !== ''));
    }

    /**
     * A field of the address's query, such as a list's cursor or a search.
     *
     * @param  Request  $request  The request.
     * @param  string  $field  The field's name.
     * @return ?string Null when it is missing, empty or not text.
     */
    public static function query(Request $request, string $field): ?string
    {
        $value = $request->query->all()[$field] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * A field that holds a whole number.
     *
     * @param  Request  $request  The form.
     * @param  string  $field  The field's name, as the operation names it, which a refusal marks.
     * @param  string  $sentence  What the refusal says, for the person: what the field holds.
     * @return int|ShownRefusal|null Null for an empty field; `invalidArgument`, marking the field, for one that
     *                               is not a whole number.
     */
    public static function wholeNumber(Request $request, string $field, string $sentence): int|ShownRefusal|null
    {
        $value = self::text($request, $field);
        if ($value === '') {
            return null;
        }

        return preg_match('/^[0-9]{1,18}$/', $value) === 1
            ? (int) $value
            : new ShownRefusal(RefusalCode::InvalidArgument->value, $sentence, [$field => 'Give a whole number, or leave it empty.']);
    }

    /**
     * What was typed as a whole number, where it reads as one PHP can hold exactly: an optional minus and
     * at most 18 digits. Anything longer is never cast, since a cast would turn it into the largest number
     * PHP holds; the caller sends the text typed and the API says what is wrong with it.
     *
     * @param  string  $text  What was typed.
     * @return ?int Null where it is not such a number.
     */
    public static function wholeNumberOf(string $text): ?int
    {
        return preg_match('/^-?[0-9]{1,18}$/', $text) === 1 ? (int) $text : null;
    }

    /**
     * A filter of the address's query that is `yes` or `no`.
     *
     * @param  Request  $request  The request.
     * @param  string  $field  The field's name.
     * @return ?bool Null when it is neither, which filters nothing.
     */
    public static function yesOrNo(Request $request, string $field): ?bool
    {
        return match (self::query($request, $field)) {
            'yes' => true,
            'no' => false,
            default => null,
        };
    }

    /**
     * Whether a box was ticked.
     *
     * @param  Request  $request  The form.
     * @param  string  $field  The field's name.
     */
    public static function ticked(Request $request, string $field): bool
    {
        return self::text($request, $field) === '1';
    }
}
