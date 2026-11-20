<?php

declare(strict_types=1);

namespace Plugins\WildApricot;

/**
 * Where one of the import's fields comes from in a contact ({@see FieldMap}): one place or several,
 * joined with spaces, and what is made of the value: the value itself, whether it is one text, the
 * import's value for it, or the value only where the whole of it has a shape the entry states, and
 * nothing otherwise.
 */
final readonly class FieldSource
{
    /**
     * @param  list<string>  $paths  Where the value is: a property, a dotted path into one, or a field value's name or system code.
     * @param  ?string  $equals  The text that makes the value yes; null when the value is taken as it is.
     * @param  ?array<string, string>  $values  The import's value for each of the account's; null when the value is taken as it is.
     * @param  ?string  $matches  The shape, a regular expression, the whole value must have to be given; null for any.
     * @param  ?list<string>  $falseValues  Beside `equals`, the texts that are a confirmed no; null where the entry names none.
     */
    public function __construct(
        public array $paths,
        public ?string $equals = null,
        public ?array $values = null,
        public ?string $matches = null,
        public ?array $falseValues = null,
    ) {}

    /**
     * Read an entry of the map.
     *
     * @param  string|int|float|bool|array<array-key, mixed>|null  $entry  The entry as decoded.
     * @return ?self The source; null for an entry that is none of the forms the map takes.
     */
    public static function read(mixed $entry): ?self
    {
        if (is_string($entry) && trim($entry) !== '') {
            return new self([$entry]);
        }
        if (! is_array($entry) || $entry === []) {
            return null;
        }
        if (array_is_list($entry)) {
            $paths = array_values(array_filter($entry, static fn (mixed $path): bool => is_string($path) && trim($path) !== ''));

            return count($paths) === count($entry) ? new self($paths) : null;
        }
        $from = $entry['from'] ?? null;
        if (is_string($from) && trim($from) !== '' && is_string($entry['equals'] ?? null) && count($entry) === 3 && array_key_exists('falseValues', $entry)) {
            $falseValues = self::falseValuesOf($entry['falseValues'], $entry['equals']);

            return $falseValues === null ? null : new self([$from], equals: $entry['equals'], falseValues: $falseValues);
        }
        if (! is_string($from) || trim($from) === '' || count($entry) !== 2) {
            return null;
        }
        if (is_string($entry['equals'] ?? null)) {
            return new self([$from], equals: $entry['equals']);
        }
        if (array_key_exists('matches', $entry)) {
            $shape = $entry['matches'];

            return is_string($shape) && $shape !== '' && @preg_match(self::wholly($shape), '') !== false ? new self([$from], matches: $shape) : null;
        }
        $values = $entry['values'] ?? null;
        if (! is_array($values) || $values === [] || array_is_list($values)) {
            return null;
        }
        $translated = [];
        foreach ($values as $theirs => $ours) {
            if (! is_string($ours)) {
                return null;
            }
            $translated[(string) $theirs] = $ours;
        }

        return new self([$from], values: $translated);
    }

    /**
     * The value in a contact.
     *
     * @param  array<array-key, mixed>  $contact  The contact as the API gives it.
     */
    public function valueIn(array $contact): string|bool|null
    {
        $parts = [];
        foreach ($this->paths as $path) {
            $value = self::plain(self::at($contact, $path));
            if (is_bool($value) && count($this->paths) === 1 && $this->equals === null && $this->values === null && $this->matches === null) {
                return $value;
            }
            if (is_string($value) && trim($value) !== '') {
                $parts[] = trim($value);
            }
        }
        $text = $parts === [] ? null : implode(' ', $parts);
        if ($this->equals !== null) {
            return $text === $this->equals;
        }
        if ($this->values !== null) {
            return $text === null ? null : ($this->values[$text] ?? null);
        }
        if ($this->matches !== null && $text !== null && preg_match(self::wholly($this->matches), $text) !== 1) {
            return null;
        }

        return $text;
    }

    /**
     * Whether the value in a contact is withheld for its shape: there is a value, and the whole of it does
     * not have the shape the entry states. Such a value is not given at all, never given as empty.
     *
     * @param  array<array-key, mixed>  $contact  The contact as the API gives it.
     */
    public function withheldIn(array $contact): bool
    {
        if ($this->matches === null) {
            return false;
        }
        $value = self::plain(self::at($contact, $this->paths[0]));

        return is_string($value) && trim($value) !== '' && preg_match(self::wholly($this->matches), trim($value)) !== 1;
    }

    /**
     * The text at the one place this reads, exactly as the API gives it, untrimmed; null where it is no
     * text or this reads more than one place.
     *
     * @param  array<array-key, mixed>  $contact  The record as the API gives it.
     */
    public function textIn(array $contact): ?string
    {
        $value = count($this->paths) === 1 ? self::at($contact, $this->paths[0]) : null;

        return is_string($value) ? $value : null;
    }

    /**
     * The value at the one place this reads as plain text, exactly as the API gives it, untrimmed: a
     * choice as its label, a number as its digits; null where there is none, it is a yes or no, or this
     * reads more than one place.
     *
     * @param  array<array-key, mixed>  $contact  The record as the API gives it.
     */
    public function plainTextIn(array $contact): ?string
    {
        $value = count($this->paths) === 1 ? self::plain(self::at($contact, $this->paths[0])) : null;

        return is_string($value) ? $value : null;
    }

    /**
     * The list at the one place this reads, as the API gives it, each item that is itself a record; null
     * where there is no list there or this reads more than one place.
     *
     * @param  array<array-key, mixed>  $contact  The record as the API gives it.
     * @return ?list<array<array-key, mixed>>
     */
    public function listIn(array $contact): ?array
    {
        $value = count($this->paths) === 1 ? self::at($contact, $this->paths[0]) : null;
        if (! is_array($value) || ! array_is_list($value)) {
            return null;
        }

        return array_values(array_filter($value, is_array(...)));
    }

    /**
     * The texts an entry names as a confirmed no: a list of one or more texts that are not empty, none of
     * them the text that makes the value yes; null for anything else.
     *
     * @param  string|int|float|bool|array<array-key, mixed>|null  $given  The entry's `falseValues` as decoded.
     * @param  string  $equals  The text that makes the value yes.
     * @return ?list<string>
     */
    private static function falseValuesOf(mixed $given, string $equals): ?array
    {
        if (! is_array($given) || $given === [] || ! array_is_list($given)) {
            return null;
        }
        $texts = [];
        foreach ($given as $text) {
            if (! is_string($text) || trim($text) === '' || $text === $equals) {
                return null;
            }
            $texts[] = $text;
        }

        return $texts;
    }

    /**
     * A shape as a pattern the whole of a value must match.
     *
     * @param  string  $shape  The shape as the map states it.
     */
    private static function wholly(string $shape): string
    {
        return '~\A(?:'.str_replace('~', '\~', $shape).')\z~u';
    }

    /**
     * Whether a contact carries every place this reads, whatever their values: a property, a dotted path
     * into one, or a field value by name or system code. A field the contact does not carry is not given,
     * which is not the same as given empty.
     *
     * @param  array<array-key, mixed>  $contact  The contact as the API gives it.
     */
    public function carriedBy(array $contact): bool
    {
        foreach ($this->paths as $path) {
            if (! self::carries($contact, $path)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a contact carries one path.
     *
     * @param  array<array-key, mixed>  $contact  The contact.
     * @param  string  $path  The path.
     */
    private static function carries(array $contact, string $path): bool
    {
        if (array_key_exists($path, $contact)) {
            return true;
        }
        if (str_contains($path, '.')) {
            $value = $contact;
            foreach (explode('.', $path) as $step) {
                if (! is_array($value) || ! array_key_exists($step, $value)) {
                    return false;
                }
                $value = $value[$step];
            }

            return true;
        }

        return in_array($path, self::fieldNamesOf($contact), true);
    }

    /**
     * The names and system codes of the field values a contact carries.
     *
     * @param  array<array-key, mixed>  $contact  The contact.
     * @return list<string>
     */
    public static function fieldNamesOf(array $contact): array
    {
        $names = [];
        $fieldValues = $contact['FieldValues'] ?? [];
        if (is_array($fieldValues)) {
            foreach ($fieldValues as $field) {
                foreach (['FieldName', 'SystemCode'] as $key) {
                    if (is_array($field) && is_string($field[$key] ?? null)) {
                        $names[] = $field[$key];
                    }
                }
            }
        }

        return $names;
    }

    /**
     * What is at a path in a contact: a property, a dotted path into one, or else the value of the field
     * whose name or system code it is.
     *
     * @param  array<array-key, mixed>  $contact  The contact.
     * @param  string  $path  The path.
     * @return string|int|float|bool|array<array-key, mixed>|null Any JSON value.
     */
    private static function at(array $contact, string $path): string|int|float|bool|array|null
    {
        if (array_key_exists($path, $contact)) {
            return $contact[$path];
        }
        if (str_contains($path, '.')) {
            $value = $contact;
            foreach (explode('.', $path) as $step) {
                if (! is_array($value) || ! array_key_exists($step, $value)) {
                    return null;
                }
                $value = $value[$step];
            }

            return $value;
        }
        $fieldValues = $contact['FieldValues'] ?? [];
        if (is_array($fieldValues)) {
            foreach ($fieldValues as $field) {
                if (is_array($field) && (($field['FieldName'] ?? null) === $path || ($field['SystemCode'] ?? null) === $path)) {
                    return $field['Value'] ?? null;
                }
            }
        }

        return null;
    }

    /**
     * A value as plain text or a yes or no: a number as its digits, a choice as its label, a record named
     * by id as its id; anything else as nothing.
     *
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  The value as the API gives it.
     */
    private static function plain(string|int|float|bool|array|null $value): string|bool|null
    {
        return match (true) {
            is_string($value), is_bool($value) => $value,
            is_int($value) => (string) $value,
            is_float($value) => (string) $value,
            is_array($value) && is_string($value['Label'] ?? null) => $value['Label'],
            is_array($value) && (is_int($value['Id'] ?? null) || is_string($value['Id'] ?? null)) => (string) $value['Id'],
            default => null,
        };
    }
}
