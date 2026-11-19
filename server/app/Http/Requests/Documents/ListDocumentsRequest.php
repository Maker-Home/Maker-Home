<?php

declare(strict_types=1);

namespace App\Http\Requests\Documents;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\QueryBoolean;

/**
 * The input of listing the documents (docs/design.md CNT-1, CNT-2, CNT-7): only those listed in the menu, or only
 * those not; only those that must be signed, or only those that need not; a page at a time.
 */
#[Describes('`true` for only the documents listed on the portal\'s Documents list, `false` for only those that are not, a retired document among them. Left out for both.', field: 'inMenu')]
#[Describes('`true` for only the documents that must be signed, the agreements, `false` for only those that need not be. Left out for both.', field: 'signing')]
#[Filter('inMenu')]
#[Filter('signing')]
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
            'signing' => ['sometimes', new QueryBoolean],
            ...$this->pageRules(),
        ];
    }

    /**
     * Only the documents listed in the menu, or only those not; null for both.
     */
    public function inMenu(): ?bool
    {
        return $this->yesOrNo('inMenu');
    }

    /**
     * Only the documents that must be signed, or only those that need not; null for both.
     */
    public function signing(): ?bool
    {
        return $this->yesOrNo('signing');
    }

    /**
     * A filter that keeps the records that say yes, or those that say no, as validated; null where it was not sent.
     *
     * @param  string  $field  The filter.
     */
    private function yesOrNo(string $field): ?bool
    {
        $value = $this->validated($field);

        return match (true) {
            $value === true || $value === 'true' => true,
            $value === false || $value === 'false' => false,
            default => null,
        };
    }
}
