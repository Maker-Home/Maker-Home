<?php

declare(strict_types=1);

namespace App\Http\Requests\Tools;

use App\Http\Requests\Places\PlaceFields;
use App\Http\Requests\RetiredFilter;
use App\Services\Tools\ToolListFilters;
use App\Support\Contract\QueryBoolean;

/**
 * The fields that say which tools the list of tools keeps (docs/design.md ACC-29, ACC-12, D285, ADM-1): only
 * the tools in one area and every area inside it, and only those in service or out of it, each optional, as
 * the list and a tool's place in it both read them ({@see listFilters()}).
 */
trait ToolListFields
{
    /**
     * The rules of the filters.
     *
     * @return array<string, list<mixed>>
     */
    protected function listRules(): array
    {
        return [
            'areaId' => ['sometimes', 'string', PlaceFields::ID_PATTERN],
            'inService' => ['sometimes', new QueryBoolean],
            ...RetiredFilter::rules(),
        ];
    }

    /**
     * The filters sent, as the list and a tool's place in it both take them.
     */
    public function listFilters(): ToolListFilters
    {
        $areaId = $this->validated('areaId');
        $inService = $this->validated('inService');

        return new ToolListFilters(is_string($areaId) ? $areaId : null, match (true) {
            $inService === true || $inService === 'true' => true,
            $inService === false || $inService === 'false' => false,
            default => null,
        }, RetiredFilter::of($this));
    }
}
