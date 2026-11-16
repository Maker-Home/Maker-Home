<?php

declare(strict_types=1);

namespace App\Services\Search;

use App\Enums\Search\SearchConditionType;
use App\Support\Search\SearchCondition;

/**
 * Writes the conditions of an ask in the engine's filter syntax (docs/design.md ADM-13): each condition
 * `field:=value`, `field:=[value, value]`, `field:>number` or `field:<number`, joined by `&&`. The field's
 * name is the core's plain lowerCamelCase name. A text is written inside backticks, the engine's mark of a
 * literal, so a comma, a bracket, `&&` or `||` inside it is part of the value and says nothing; the
 * engine's documentation gives no way to write a backtick inside one, and the engine reads a backslash
 * before the closing backtick as an escape, which would run the literal on over the next values; so a
 * text that holds a backtick or a backslash is not written at all, and the ask that holds it fails alone. A whole number and yes or no are written as
 * PHP writes them, which holds nothing but digits, a minus sign, `true` or `false`.
 *
 * The words typed never pass through here: they travel in the ask's own field.
 */
final class TypesenseFilter
{
    /** The engine's mark around a literal. */
    private const string LITERAL = '`';

    /**
     * The filter for a list of conditions: empty for none; null when one holds a text that cannot be
     * written safely.
     *
     * @param  list<SearchCondition>  $conditions  The conditions, joined by and.
     */
    public static function of(array $conditions): ?string
    {
        $written = [];
        foreach ($conditions as $condition) {
            $one = self::condition($condition);
            if ($one === null) {
                return null;
            }
            $written[] = $one;
        }

        return implode(' && ', $written);
    }

    /**
     * The filter that holds the documents with these ids, which keep the plain form of a document's id.
     *
     * @param  list<string>  $ids  The ids, each plain.
     */
    public static function ids(array $ids): string
    {
        return 'id:['.implode(',', array_map(static fn (string $id): string => self::LITERAL.$id.self::LITERAL, $ids)).']';
    }

    /**
     * One condition, written; null when its value cannot be written safely.
     *
     * @param  SearchCondition  $condition  The condition.
     */
    private static function condition(SearchCondition $condition): ?string
    {
        $value = $condition->value;
        if (is_array($value)) {
            $values = [];
            foreach ($value as $one) {
                $written = self::value($one);
                if ($written === null) {
                    return null;
                }
                $values[] = $written;
            }

            return $condition->field.':=['.implode(',', $values).']';
        }
        $written = self::value($value);
        if ($written === null) {
            return null;
        }

        return $condition->field.match ($condition->type) {
            SearchConditionType::Equals, SearchConditionType::OneOf => ':=',
            SearchConditionType::Above => ':>',
            SearchConditionType::Below => ':<',
        }.$written;
    }

    /**
     * One value, written; null for a text that holds the literal's mark, or a backslash, which the engine
     * reads before the closing mark as an escape, so the literal would run on over the next values.
     *
     * @param  string|int|bool  $value  The value.
     */
    private static function value(string|int|bool $value): ?string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (str_contains($value, self::LITERAL) || str_contains($value, '\\')) {
            return null;
        }

        return self::LITERAL.$value.self::LITERAL;
    }
}
