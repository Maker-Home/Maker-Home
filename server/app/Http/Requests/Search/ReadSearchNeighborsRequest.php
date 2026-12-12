<?php

declare(strict_types=1);

namespace App\Http\Requests\Search;

use App\Http\Requests\ApiRequest;
use App\Services\Search\SearchResources;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of where a result stands among its group's lines of a search (docs/design.md ADM-1, ADM-13):
 * the words, as one group's lines take them, and the place among those lines that the result's link
 * carried, from 1 to the deepest a search reaches. It takes no cursor.
 */
#[Describes('The words to find, one to eight with spaces between, as given for the group\'s lines.', field: 'search')]
#[Describes('The result\'s place among the group\'s lines, from 1, as its link carried it. A result no longer among them keeps that place.', field: 'at')]
#[Filter('search', reads: 'title')]
final class ReadSearchNeighborsRequest extends ApiRequest
{
    use SearchWordsField;

    /**
     * The words and the place.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            ...$this->searchRules(),
            'at' => ['required', 'integer', 'min:1', 'max:'.SearchResources::DEEPEST],
        ];
    }

    /**
     * The place the result's link carried, from 1.
     */
    public function at(): int
    {
        $at = $this->validated('at');

        return is_numeric($at) ? (int) $at : 1;
    }
}
