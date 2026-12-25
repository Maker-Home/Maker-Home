<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\SettingType;

/**
 * A structured setting whose value is a list of plain values, text or whole numbers (`itemType`), as its
 * page draws it: a table of like rows the admin adds to and removes from (<x-repeater> with `columns`), one
 * value to a row, in place of the JSON field (OPS-16; docs/reference/frontend.md, Rows a person adds). Save
 * sends the rows as the setting's whole value, in the order they stand, a row left empty left out; a whole
 * number goes as a number, and a line that does not read as one goes as the text typed, so the server names
 * what is wrong in its words.
 */
final readonly class SettingItems
{
    /** The rows' field in the form, each `items[<place>][value]`. */
    public const string FIELD = 'items';

    /** Each row's one field. */
    public const string VALUE = 'value';

    /**
     * @param  SettingType  $type  The type of each value, text or a whole number.
     */
    public function __construct(public SettingType $type) {}

    /**
     * The shape of a setting drawn as a list of values: its declared type of each value, where it is text
     * or a whole number.
     *
     * @param  SettingType|string|null  $itemType  The setting's `itemType`, as the API answers it.
     * @return ?self Null for a setting drawn otherwise.
     */
    public static function of(SettingType|string|null $itemType): ?self
    {
        return in_array($itemType, [SettingType::Text, SettingType::Integer], true) ? new self($itemType) : null;
    }

    /**
     * The rows the page draws from the setting's value, each numbered by its place; a value that is not a
     * list draws none.
     *
     * @param  string|int|float|bool|list<mixed>|\stdClass|null  $value  The setting's value, as the API gave it.
     * @return array<int, array<string, string>>
     */
    public function rowsOf(string|int|float|bool|array|\stdClass|null $value): array
    {
        $rows = [];
        foreach (is_array($value) ? $value : [] as $place => $item) {
            $rows[$place] = [self::VALUE => is_scalar($item) ? (string) $item : ''];
        }

        return $rows;
    }

    /**
     * The rows the page draws again from what was sent, by their places.
     *
     * @param  array<array-key, mixed>  $sent  The rows as the last sending of the form left them.
     * @return array<int, array<string, string>>
     */
    public function rowsSent(array $sent): array
    {
        $rows = [];
        foreach ($sent as $place => $row) {
            $value = is_array($row) ? ($row[self::VALUE] ?? null) : null;
            $rows[(int) $place] = [self::VALUE => is_string($value) ? $value : ''];
        }

        return $rows;
    }

    /**
     * The values of an empty row.
     *
     * @return array<string, string>
     */
    public function blank(): array
    {
        return [self::VALUE => ''];
    }

    /**
     * The whole value to send from the rows sent, in the order they stand, a row left empty left out: text
     * as typed, trimmed, and a whole number as a number where it reads as one.
     *
     * @param  array<array-key, mixed>  $sent  The rows as the form sent them, by their places.
     * @return list<string|int>
     */
    public function toValue(array $sent): array
    {
        $values = [];
        foreach ($sent as $row) {
            $value = is_array($row) ? ($row[self::VALUE] ?? null) : null;
            $text = is_string($value) ? trim($value) : '';
            if ($text === '') {
                continue;
            }
            $values[] = $this->type === SettingType::Integer && FormInput::wholeNumberOf($text) !== null ? (int) $text : $text;
        }

        return $values;
    }
}
