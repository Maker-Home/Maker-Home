<?php

declare(strict_types=1);

namespace App\Http\Requests\Areas;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Http\Requests\Places\PlaceFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\QueryBoolean;

/**
 * The input of listing the areas (docs/design.md ACC-29, ACC-12, D285): only the areas directly inside
 * one, only those in service or out of it, each if wanted, and the page.
 */
#[Describes('Only the areas directly inside this one, by its id.', field: 'parentId')]
#[Describes('`true` for only the areas in service, `false` for only those out of service, by their own mark or a mark of an area above them. Left out for both.', field: 'inService')]
#[Filter('parentId', reads: 'parent')]
#[Filter('inService')]
final class ListAreasRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The filters, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'parentId' => ['sometimes', 'string', PlaceFields::ID_PATTERN],
            'inService' => ['sometimes', new QueryBoolean],
            ...$this->pageRules(),
        ];
    }

    /**
     * The area whose areas are asked for; null for any.
     */
    public function parentId(): ?string
    {
        $id = $this->validated('parentId');

        return is_string($id) ? $id : null;
    }

    /**
     * Only those in service, or only those out of it; null for both.
     */
    public function inService(): ?bool
    {
        return $this->yesOrNo('inService');
    }

    /**
     * A query's yes or no, as {@see QueryBoolean} passed it: the text or a boolean; null when not sent.
     *
     * @param  string  $field  The query field.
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
