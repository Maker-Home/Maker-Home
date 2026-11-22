<?php

declare(strict_types=1);

namespace App\Http\Requests\Hardware;

use App\Enums\Catalogue\HardwareType;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use Illuminate\Validation\Rule;

/**
 * The input of listing the releases (docs/design.md HW-15): only those of one type, if wanted, and the page.
 */
#[Describes('Only releases for this type of hardware.', field: 'type')]
#[Filter('type')]
final class ListHardwareReleasesRequest extends ApiRequest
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
            'type' => ['sometimes', Rule::enum(HardwareType::class)],
            ...$this->pageRules(),
        ];
    }

    /**
     * Only releases for this type; null for every type.
     */
    public function type(): ?HardwareType
    {
        $type = $this->validated('type');

        return is_string($type) ? HardwareType::from($type) : null;
    }
}
