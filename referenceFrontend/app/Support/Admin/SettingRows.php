<?php

declare(strict_types=1);

namespace App\Support\Admin;

/**
 * A structured setting whose value is a list of objects of named text fields, as its page draws it: a
 * list of like rows the admin adds to, removes from and puts in order (<x-repeater>, `ordered`), each row
 * one object, each field a text field or a choice, in place of the JSON field (docs/design.md OPS-16,
 * docs/codingStandards.md, Pages). Save sends the rows as the setting's whole value, in the order of their
 * positions, a row left wholly empty left out; the server checks the value against the setting's own
 * definition and names what is wrong in its words. The API gives a setting no shape of its own, so the
 * settings drawn this way are named here, by key, with their fields: the questions of class reviews
 * (EVT-47) first.
 */
final readonly class SettingRows
{
    /** The rows' field in the form, each `rows[<place>][<field>]`. */
    public const string FIELD = 'rows';

    /** Each row's field of position, which sets the order with script off (public/assets/orderRows.js). */
    public const string POSITION = 'position';

    /**
     * @var array<string, array{thing: string, most: int, mostWords: string, fields: list<array{field: string, label: string, width: string, title?: bool, choices?: array<string, string>}>}>
     *                                                                                                                                                                                         The settings drawn as rows, by key.
     */
    private const array SHAPES = [
        'classReviewQuestions' => [
            'thing' => 'question',
            'most' => 10,
            'mostWords' => 'A review asks 10 questions at most.',
            'fields' => [
                ['field' => 'key', 'label' => 'Key', 'width' => 'short'],
                ['field' => 'text', 'label' => 'Question', 'width' => 'full', 'title' => true],
                ['field' => 'type', 'label' => 'Type', 'width' => 'medium', 'choices' => ['scale' => 'Scale of 1 to 5', 'yesNo' => 'Yes or No', 'text' => 'Words']],
            ],
        ],
    ];

    /**
     * @param  string  $thing  What one row is, for "+ Add" ("question").
     * @param  int  $most  The most rows the setting takes.
     * @param  string  $mostWords  What is said once it holds that many.
     * @param  list<array{field: string, label: string, width: string, title?: bool, choices?: array<string, string>}>  $fields  Each row's fields, in order.
     */
    public function __construct(
        public string $thing,
        public int $most,
        public string $mostWords,
        public array $fields,
    ) {}

    /**
     * The shape of a setting drawn as rows.
     *
     * @param  string  $key  The setting's key.
     * @return ?self Null for a setting drawn otherwise.
     */
    public static function of(string $key): ?self
    {
        $shape = self::SHAPES[$key] ?? null;

        return $shape === null ? null : new self($shape['thing'], $shape['most'], $shape['mostWords'], $shape['fields']);
    }

    /**
     * The rows the page draws from the setting's value, each numbered by its place; a value that is not a
     * list of objects draws none, so the form starts with one empty row.
     *
     * @param  string|int|float|bool|list<mixed>|\stdClass|null  $value  The setting's value, as the API gave it.
     * @return array<int, array<string, string>>
     */
    public function rowsOf(string|int|float|bool|array|\stdClass|null $value): array
    {
        $rows = [];
        foreach (is_array($value) ? $value : [] as $place => $item) {
            $fields = $item instanceof \stdClass ? get_object_vars($item) : (is_array($item) ? $item : []);
            $rows[$place] = $this->row($fields, (string) ($place + 1));
        }

        return $rows;
    }

    /**
     * The rows the page draws again from what was sent, by their places, each field as text.
     *
     * @param  array<array-key, mixed>  $sent  The rows as the last sending of the form left them.
     * @return array<int, array<string, string>>
     */
    public function rowsSent(array $sent): array
    {
        $rows = [];
        foreach ($sent as $place => $row) {
            $row = is_array($row) ? $row : [];
            $rows[(int) $place] = $this->row($row, is_string($row[self::POSITION] ?? null) ? $row[self::POSITION] : '');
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
        return $this->row([], '');
    }

    /**
     * The whole value to send from the rows sent: each row with a field filled, in the order of their
     * positions, a row with no whole number for one after those with one, rows of the same position in the
     * order they were sent; each an object of the shape's fields, as typed.
     *
     * @param  array<array-key, mixed>  $sent  The rows as the form sent them, by their places.
     * @return list<\stdClass>
     */
    public function toValue(array $sent): array
    {
        $rows = [];
        foreach (array_values($sent) as $at => $row) {
            $row = is_array($row) ? $row : [];
            $fields = $this->row($row, '');
            unset($fields[self::POSITION]);
            if (implode('', array_map(trim(...), $fields)) === '') {
                continue;
            }
            $position = is_string($row[self::POSITION] ?? null) ? FormInput::wholeNumberOf(trim($row[self::POSITION])) : null;
            $rows[] = ['fields' => $fields, 'at' => $at, 'position' => $position ?? PHP_INT_MAX];
        }
        usort($rows, static fn (array $one, array $other): int => [$one['position'], $one['at']] <=> [$other['position'], $other['at']]);

        return array_map(static fn (array $row): \stdClass => (object) $row['fields'], $rows);
    }

    /**
     * One row's fields as text, with its position.
     *
     * @param  array<array-key, mixed>  $fields  The fields as given.
     * @param  string  $position  Its position.
     * @return array<string, string>
     */
    private function row(array $fields, string $position): array
    {
        $row = [];
        foreach ($this->fields as $field) {
            $value = $fields[$field['field']] ?? null;
            $row[$field['field']] = is_string($value) ? $value : '';
        }
        $row[self::POSITION] = $position;

        return $row;
    }
}
