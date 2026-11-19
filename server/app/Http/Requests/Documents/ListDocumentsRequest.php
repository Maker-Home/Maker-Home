<?php

declare(strict_types=1);

namespace App\Http\Requests\Documents;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\QueryBoolean;

/**
 * The input of listing the documents (docs/design.md CNT-1, CNT-2): only those listed in the menu, or only
 * those not; a page at a time.
 */
#[Describes('`true` for only the documents listed on the portal\'s Documents list, `false` for only those that are not, a retired document among them. Left out for both.', field: 'inMenu')]
#[Filter('inMenu')]
final class ListDocumentsRequest extends ApiRequest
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
            'inMenu' => ['sometimes', new QueryBoolean],
            ...$this->pageRules(),
        ];
    }

    /**
     * Only the documents listed in the menu, or only those not; null for both.
     */
    public function inMenu(): ?bool
    {
        $value = $this->validated('inMenu');

        return match (true) {
            $value === true || $value === 'true' => true,
            $value === false || $value === 'false' => false,
            default => null,
        };
    }
}
