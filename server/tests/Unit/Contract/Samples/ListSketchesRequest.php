<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\QueryBoolean;
use Illuminate\Validation\Rule;

/**
 * The query of listing sketches: three filters and the page.
 */
#[Describes('Words to find in a title.', field: 'search')]
final class ListSketchesRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The filters, then the page.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'type' => ['sometimes', Rule::enum(SketchType::class)],
            'search' => ['sometimes', 'string', 'min:2', 'max:100'],
            'shared' => ['sometimes', new QueryBoolean],
            ...$this->pageRules(),
        ];
    }
}
