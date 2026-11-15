<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\SearchConditionKind;

/**
 * One condition of an ask (docs/design.md ADM-13): the server's own, written by a source for its caller,
 * and never made of the words typed. A plugin writes it in its engine's own syntax with every value
 * escaped, so no value can change what the condition says.
 */
final readonly class SearchCondition
{
    /**
     * @param  string  $field  The field it is on, which its collection declares as a condition.
     * @param  SearchConditionKind  $kind  How it compares.
     * @param  string|int|bool|list<string|int>  $value  What it compares with: a list for one of, a whole
     *                                                   number for above and below, one value for equals.
     *
     * @throws \InvalidArgumentException When the value does not fit the kind.
     */
    public function __construct(
        public string $field,
        public SearchConditionKind $kind,
        public string|int|bool|array $value,
    ) {
        $fits = match ($kind) {
            SearchConditionKind::Equals => ! is_array($value),
            SearchConditionKind::OneOf => is_array($value) && $value !== [],
            SearchConditionKind::Above, SearchConditionKind::Below => is_int($value),
        };
        if (! $fits) {
            throw new \InvalidArgumentException("A condition {$kind->value} on {$field} does not take that value.");
        }
    }

    /**
     * The field holds the value.
     *
     * @param  string  $field  The field.
     * @param  string|int|bool  $value  The value.
     */
    public static function equals(string $field, string|int|bool $value): self
    {
        return new self($field, SearchConditionKind::Equals, $value);
    }

    /**
     * The field holds one of the values.
     *
     * @param  string  $field  The field.
     * @param  list<string|int>  $values  The values, at least one.
     */
    public static function oneOf(string $field, array $values): self
    {
        return new self($field, SearchConditionKind::OneOf, $values);
    }

    /**
     * The whole number in the field is greater than the value.
     *
     * @param  string  $field  The field.
     * @param  int  $value  The value.
     */
    public static function above(string $field, int $value): self
    {
        return new self($field, SearchConditionKind::Above, $value);
    }

    /**
     * The whole number in the field is less than the value.
     *
     * @param  string  $field  The field.
     * @param  int  $value  The value.
     */
    public static function below(string $field, int $value): self
    {
        return new self($field, SearchConditionKind::Below, $value);
    }

    /**
     * Whether a document's value for the field meets the condition: how every engine must read it, and how
     * the fake engine does.
     *
     * @param  string|int|bool|list<string>|null  $held  The document's value; null where it has none, which meets none.
     */
    public function metBy(string|int|bool|array|null $held): bool
    {
        if ($held === null) {
            return false;
        }
        $values = is_array($held) ? $held : [$held];

        return match ($this->kind) {
            SearchConditionKind::Equals => in_array($this->value, $values, true),
            SearchConditionKind::OneOf => is_array($this->value) && self::anyOf($values, $this->value),
            SearchConditionKind::Above => is_int($held) && $held > $this->value,
            SearchConditionKind::Below => is_int($held) && $held < $this->value,
        };
    }

    /**
     * Whether some value held and some value asked are equal, type and all.
     *
     * @param  list<string|int|bool>  $held  The values held.
     * @param  list<string|int>  $asked  The values asked.
     */
    private static function anyOf(array $held, array $asked): bool
    {
        foreach ($held as $one) {
            if (in_array($one, $asked, true)) {
                return true;
            }
        }

        return false;
    }
}
