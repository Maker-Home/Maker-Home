<?php

declare(strict_types=1);

namespace App\Http\Requests\Areas;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Http\Requests\Shops\PlaceFields;
use App\Support\Contract\Describes;
use App\Support\Contract\QueryBoolean;

/**
 * The input of listing the areas (docs/design.md ACC-29, ACC-12): only the areas of one shop, only the
 * outside doors or only the rest, only those in service or out of it, each if wanted, and the page.
 */
#[Describes('Only the areas of this shop, by its id.', field: 'shopId')]
#[Describes('`true` for only the areas that are outside doors of the building, `false` for only the rest. Left out for both.', field: 'outsideDoor')]
#[Describes('`true` for only the areas in service, `false` for only those out of service. Left out for both.', field: 'inService')]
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
            'shopId' => ['sometimes', 'string', PlaceFields::ID_PATTERN],
            'outsideDoor' => ['sometimes', new QueryBoolean],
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
     * Only outside doors, or only the rest; null for both.
     */
    public function outsideDoor(): ?bool
    {
        return $this->yesOrNo('outsideDoor');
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
