<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\SearchFieldType;

/**
 * One ask of a search (docs/design.md ADM-13): a collection, the words typed, the fields they are matched
 * against with their weights, the conditions every document answered must meet (joined by and), and how
 * many documents to answer from which place in the order of best match.
 *
 * The words travel apart from the conditions, and a plugin sends them to its engine as the words of a
 * search and never as part of a condition: whatever the words hold, an answer holds only documents that
 * meet every condition. The conditions are the server's own, written by a source for its caller.
 */
final readonly class SearchAsk
{
    /** The most characters the words have. */
    public const int WORDS_MAX_LENGTH = 100;

    /** The most documents one ask answers. */
    public const int MOST_LIMIT = 100;

    /** The deepest place in the order of best match an ask starts from: no search reaches further. */
    public const int MOST_OFFSET = 250;

    /**
     * @param  SearchCollection  $collection  The collection asked.
     * @param  string  $words  The words typed, as typed.
     * @param  list<SearchWeight>  $weights  The fields matched, each once, each searched in the collection.
     * @param  list<SearchCondition>  $conditions  What every document answered meets, each on a field the
     *                                             collection declares as a condition and of its type.
     * @param  int  $limit  The most documents to answer, from 1 to {@see MOST_LIMIT}.
     * @param  int  $offset  How many of the best to pass over first, from 0 to {@see MOST_OFFSET}.
     *
     * @throws \InvalidArgumentException When the words are empty or too long, a field is not searched or
     *                                   is given twice, a condition is on a field that is no condition or
     *                                   of another type, or the limit or the offset is out of its range.
     */
    public function __construct(
        public SearchCollection $collection,
        public string $words,
        public array $weights,
        public array $conditions,
        public int $limit,
        public int $offset = 0,
    ) {
        if (trim($words) === '' || mb_strlen($words) > self::WORDS_MAX_LENGTH) {
            throw new \InvalidArgumentException('The words of an ask are 1 to '.self::WORDS_MAX_LENGTH.' characters.');
        }
        if ($weights === []) {
            throw new \InvalidArgumentException('An ask matches its words against at least one field.');
        }
        $seen = [];
        foreach ($weights as $weight) {
            if ($collection->field($weight->field)?->searched !== true || isset($seen[$weight->field])) {
                throw new \InvalidArgumentException("The field {$weight->field} is not searched in {$collection->name}, or is given twice.");
            }
            $seen[$weight->field] = true;
        }
        foreach ($conditions as $condition) {
            $field = $collection->field($condition->field);
            if ($field === null || ! $field->condition) {
                throw new \InvalidArgumentException("A condition on {$condition->field} is not one {$collection->name} declares.");
            }
            foreach (is_array($condition->value) ? $condition->value : [$condition->value] as $value) {
                $fits = match ($field->type) {
                    SearchFieldType::Text, SearchFieldType::TextList => is_string($value),
                    SearchFieldType::Integer => is_int($value),
                    SearchFieldType::Boolean => is_bool($value),
                };
                if (! $fits) {
                    throw new \InvalidArgumentException("A condition on {$condition->field} is not of its field's type.");
                }
            }
        }
        if ($limit < 1 || $limit > self::MOST_LIMIT || $offset < 0 || $offset > self::MOST_OFFSET) {
            throw new \InvalidArgumentException('An ask answers 1 to '.self::MOST_LIMIT.' documents from a place 0 to '.self::MOST_OFFSET.'.');
        }
    }
}
