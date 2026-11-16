<?php

declare(strict_types=1);

namespace App\Http\Requests\Tools;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Http\Requests\Shops\PlaceFields;
use App\Support\Contract\Describes;
use App\Support\Contract\QueryBoolean;

/**
 * The input of listing the tools (docs/design.md ACC-29, ACC-12): only the tools of one shop, only those
 * standing in one area, only those in service or out of it, each if wanted, and the page.
 */
#[Describes('Only the tools of this shop, by its id.', field: 'shopId')]
#[Describes('Only the tools standing in this area, by its id.', field: 'areaId')]
#[Describes('`true` for only the tools in service, `false` for only those out of service. Left out for both.', field: 'inService')]
final class ListToolsRequest extends ApiRequest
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
            'shopId' => ['sometimes', 'string', PlaceFields::ID_PATTERN],
            'areaId' => ['sometimes', 'string', PlaceFields::ID_PATTERN],
            'inService' => ['sometimes', new QueryBoolean],
            ...$this->pageRules(),
        ];
    }

    /**
     * The shop asked for; null for any.
     */
    public function shopId(): ?string
    {
        $id = $this->validated('shopId');

        return is_string($id) ? $id : null;
    }

    /**
     * The area asked for; null for any.
     */
    public function areaId(): ?string
    {
        $id = $this->validated('areaId');

        return is_string($id) ? $id : null;
    }

    /**
     * Only those in service, or only those out of it; null for both.
     */
    public function inService(): ?bool
    {
        $value = $this->validated('inService');

        return match (true) {
            $value === true || $value === 'true' => true,
            $value === false || $value === 'false' => false,
            default => null,
        };
    }
}
