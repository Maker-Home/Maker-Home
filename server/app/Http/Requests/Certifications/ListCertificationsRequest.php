<?php

declare(strict_types=1);

namespace App\Http\Requests\Certifications;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\QueryBoolean;
use App\Support\Contract\ShownWith;

/**
 * The input of listing the certifications (docs/design.md CERT-1, MEM-22): only those that are, or are
 * not, required to enter, if wanted, and the page.
 */
#[Describes('Only certifications that are, or are not, required to enter: marked as required by an area with no area above it.', field: 'requiredToEnter')]
#[Filter('requiredToEnter', shownWith: new ShownWith(Permission::CertificationsCertificationView))]
final class ListCertificationsRequest extends ApiRequest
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
            'requiredToEnter' => ['sometimes', new QueryBoolean],
            ...$this->pageRules(),
        ];
    }

    /**
     * Whether only those required to enter are asked for, or only those not; null for either.
     */
    public function requiredToEnter(): ?bool
    {
        return $this->has('requiredToEnter') ? $this->boolean('requiredToEnter') : null;
    }
}
