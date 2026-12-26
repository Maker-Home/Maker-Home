<?php

declare(strict_types=1);

namespace App\Http\Requests\Activity;

use App\Enums\Activity\ActivityType;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\InputDefault;
use App\Support\Contract\LargestLimit;
use App\Support\Contract\QueryBoolean;

/**
 * The input of listing a person's activity (ADM-2, API-5): the types to show, each
 * optional, and the page, of 50 lines at most.
 */
#[Describes('Only lines of these types, by their values with a comma between, as `scan,payment`. Left out for every type offered. A type the caller is not offered gives no line.', field: 'types')]
#[Describes('How many lines at most, from 1 to 50; more is brought down to 50.', field: 'limit')]
#[Describes('`true` for how many lines every page gives together, as `totalSize` and `totalSizeIsMore`; left out, nothing is counted.', field: 'returnTotalSize')]
#[InputDefault('limit', self::MOST_LINES)]
#[Filter('types', reads: 'type')]
final class ListPersonActivityRequest extends ApiRequest
{
    /** The most lines one page holds, and how many when the caller does not say. */
    public const int MOST_LINES = 50;

    /**
     * The types, the cursor, the limit and whether the total is asked.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        $type = '(?:'.implode('|', array_map(static fn (ActivityType $type): string => $type->value, ActivityType::cases())).')';

        return [
            'types' => ['sometimes', 'string', 'max:512', 'regex:/^'.$type.'(?:,'.$type.')*$/'],
            'cursor' => ['sometimes', 'string', 'max:512'],
            'limit' => ['sometimes', 'integer', 'min:1', new LargestLimit(self::MOST_LINES)],
            'returnTotalSize' => ['sometimes', new QueryBoolean],
        ];
    }

    /**
     * The types asked for, each once, in the order of the types; null for every type.
     *
     * @return ?list<ActivityType>
     */
    public function types(): ?array
    {
        $types = $this->validated('types');
        if (! is_string($types)) {
            return null;
        }
        $named = explode(',', $types);

        return array_values(array_filter(ActivityType::cases(), static fn (ActivityType $type): bool => in_array($type->value, $named, true)));
    }

    /** The `nextCursor` of the page before; null for the first page. */
    public function cursor(): ?string
    {
        $cursor = $this->validated('cursor');

        return is_string($cursor) ? $cursor : null;
    }

    /** How many lines at most: a limit over the largest is brought down to the largest (AIP-158). */
    public function limit(): int
    {
        $limit = $this->validated('limit');

        return is_numeric($limit) ? min((int) $limit, self::MOST_LINES) : (int) InputDefault::of(self::class, 'limit');
    }

    /** Whether the page carries the list's total. */
    public function returnTotalSize(): bool
    {
        $total = $this->validated('returnTotalSize');

        return $total === true || $total === 'true';
    }
}
