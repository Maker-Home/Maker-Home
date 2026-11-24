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
 * The input of listing the certifications (docs/design.md CERT-1, MEM-22, ADM-1): words to search for in
 * the name; only those that are, or are not, required to enter; only those that carry any permission, or
 * none; each if wanted, and the page.
 */
#[Describes('Words to find in the name, case ignored. A certification is listed where every word is found.', field: 'search')]
#[Describes('Only certifications that are, or are not, required to enter: marked as required by an area with no area above it.', field: 'requiredToEnter')]
#[Describes('`true` for only the certifications that carry any permission, `false` for only those that carry none. Left out for both.', field: 'carriesPermissions')]
#[Filter('search', reads: 'name')]
#[Filter('requiredToEnter', shownWith: new ShownWith(Permission::CertificationsCertificationView))]
#[Filter('carriesPermissions', reads: 'permissions')]
final class ListCertificationsRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The search and the filters, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'search' => ['sometimes', 'string', 'min:2', 'max:100'],
            'requiredToEnter' => ['sometimes', new QueryBoolean],
            'carriesPermissions' => ['sometimes', new QueryBoolean],
            ...$this->pageRules(),
        ];
    }

    /**
     * The words searched for, each to be found in the name; none for any name.
     *
     * @return list<string>
     */
    public function words(): array
    {
        $search = $this->validated('search');
        $words = is_string($search) ? preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY) : [];

        return $words === false ? [] : $words;
    }

    /**
     * Whether only those required to enter are asked for, or only those not; null for either.
     */
    public function requiredToEnter(): ?bool
    {
        return $this->has('requiredToEnter') ? $this->boolean('requiredToEnter') : null;
    }

    /**
     * Whether only those that carry any permission are asked for, or only those that carry none; null for either.
     */
    public function carriesPermissions(): ?bool
    {
        return $this->has('carriesPermissions') ? $this->boolean('carriesPermissions') : null;
    }
}
