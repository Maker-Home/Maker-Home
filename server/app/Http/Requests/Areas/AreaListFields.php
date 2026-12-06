<?php

declare(strict_types=1);

namespace App\Http\Requests\Areas;

use App\Http\Requests\Places\PlaceFields;
use App\Http\Requests\RetiredFilter;
use App\Services\Areas\AreaListFilters;
use App\Support\Contract\QueryBoolean;

/**
 * The fields that say which areas the list of areas keeps (docs/design.md ACC-29, ACC-12, D285, ADM-1): only
 * the areas directly inside one, only those in service or out of it, only those the caller may manage, and the retired ones apart,
 * each optional, as the list and an area's place in it both read them ({@see listFilters()}).
 */
trait AreaListFields
{
    /**
     * The rules of the filters.
     *
     * @return array<string, list<mixed>>
     */
    protected function listRules(): array
    {
        return [
            'parentId' => ['sometimes', 'string', PlaceFields::ID_PATTERN],
            'inService' => ['sometimes', new QueryBoolean],
            'manageable' => ['sometimes', new QueryBoolean],
            ...RetiredFilter::rules(),
        ];
    }

    /**
     * The filters sent, as the list and an area's place in it both take them.
     */
    public function listFilters(): AreaListFilters
    {
        $parentId = $this->validated('parentId');

        return new AreaListFilters(is_string($parentId) ? $parentId : null, $this->yesOrNo('inService'), $this->yesOrNo('manageable') === true, RetiredFilter::of($this));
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
