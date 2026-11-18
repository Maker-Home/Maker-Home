<?php

declare(strict_types=1);

namespace App\Http\Requests\Courses;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\QueryBoolean;

/**
 * The input of listing the courses (docs/design.md EVT-17): only those with a class coming, or only those
 * with none, a page at a time.
 */
#[Describes('`true` for only the courses with a class coming, `false` for only those with none. Left out for both.', field: 'scheduled')]
final class ListCoursesRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The filter, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'scheduled' => ['sometimes', new QueryBoolean],
            ...$this->pageRules(),
        ];
    }

    /**
     * Only the courses with a class coming, or only those with none; null for both.
     */
    public function scheduled(): ?bool
    {
        $value = $this->validated('scheduled');

        return match (true) {
            $value === true || $value === 'true' => true,
            $value === false || $value === 'false' => false,
            default => null,
        };
    }
}
