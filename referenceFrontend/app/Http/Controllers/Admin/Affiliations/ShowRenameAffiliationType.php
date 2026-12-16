<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Affiliations;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/affiliation-types/{affiliationTypeId}/rename`: the form that renames an affiliation type for a lower price
 * (docs/design.md MEM-23), with the name it has now, as readAffiliationType answers it. The list opens it in a
 * modal, and it is a page of its own with script off.
 */
final readonly class ShowRenameAffiliationType
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private AdminResponses $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $affiliationTypeId  The type's id, from the path.
     */
    public function __invoke(string $affiliationTypeId): Response
    {
        $this->access->token();
        $type = $this->pool->readAffiliationType($affiliationTypeId)->answer();
        if ($type instanceof Refusal) {
            return $this->pages->refusedPage($type, 'readAffiliationType', 'Rename the affiliation type');
        }

        return new Response($this->views->make('admin.affiliations.typeRename', ['type' => $type])->render());
    }
}
