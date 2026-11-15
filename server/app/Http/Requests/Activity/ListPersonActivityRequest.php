<?php

declare(strict_types=1);

namespace App\Http\Requests\Activity;

use App\Enums\Activity\ActivityKind;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\InputDefault;

/**
 * The input of listing a person's activity (docs/design.md ADM-2, R525, API-5): the kinds to show, each
 * optional, and the page, of 50 lines at most.
 */
#[Describes('Only lines of these kinds, by their values with a comma between, as `scan,payment`. Left out for every kind offered. A kind the caller is not offered gives no line.', field: 'kinds')]
#[Describes('How many lines at most, from 1 to 50.', field: 'limit')]
#[InputDefault('limit', self::MOST_LINES)]
final class ListPersonActivityRequest extends ApiRequest
{
    /** The most lines one page holds, and how many when the caller does not say. */
    public const int MOST_LINES = 50;

    /**
     * The kinds, the cursor and the limit.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        $kind = '(?:'.implode('|', array_map(static fn (ActivityKind $kind): string => $kind->value, ActivityKind::cases())).')';

        return [
            'kinds' => ['sometimes', 'string', 'max:512', 'regex:/^'.$kind.'(?:,'.$kind.')*$/'],
            'cursor' => ['sometimes', 'string', 'max:512'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.self::MOST_LINES],
        ];
    }

    /**
     * The kinds asked for, each once, in the order of the kinds; null for every kind.
     *
     * @return ?list<ActivityKind>
     */
    public function kinds(): ?array
    {
        $kinds = $this->validated('kinds');
        if (! is_string($kinds)) {
            return null;
        }
        $named = explode(',', $kinds);

        return array_values(array_filter(ActivityKind::cases(), static fn (ActivityKind $kind): bool => in_array($kind->value, $named, true)));
    }

    /**
     * The `nextCursor` of the page before; null for the first page.
     */
    public function cursor(): ?string
    {
        $cursor = $this->validated('cursor');

        return is_string($cursor) ? $cursor : null;
    }

    /**
     * How many lines at most.
     */
    public function limit(): int
    {
        $limit = $this->validated('limit');

        return is_numeric($limit) ? (int) $limit : (int) InputDefault::of(self::class, 'limit');
    }
}
