<?php

declare(strict_types=1);

namespace App\Http\Requests\Roles;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;

/**
 * The input of listing the catalogue of permissions (docs/design.md PRM-1, API-5): the page alone. The catalogue
 * caps the list, so its largest page is the catalogue's size, and one page holds every permission.
 */
final class ListPermissionsRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The paging fields alone.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return $this->pageRules();
    }

    /**
     * As many as the catalogue holds, in place of the paging fields' own largest.
     *
     * @return positive-int
     */
    protected function largestLimit(): int
    {
        return count(Permission::cases());
    }
}
