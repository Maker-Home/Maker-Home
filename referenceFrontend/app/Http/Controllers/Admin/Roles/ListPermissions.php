<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\PermissionCatalogue;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;
use Illuminate\Support\HtmlString;

/**
 * `GET /admin/roles/permissions`: the catalogue of permissions (docs/design.md PRM-1, PRM-8), whole, in the
 * permissions component read only: a neutral mark where a permission is, Advanced shown, and at the right
 * of each opened permission a link, "Who has it", to who holds it.
 */
final readonly class ListPermissions
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  PermissionCatalogue  $catalogue  The grid.
     * @param  AdminResponses  $responses  The page when the API refuses.
     * @param  Factory  $views  Blade.
     * @param  UrlGenerator  $urls  The page of who holds each permission.
     */
    public function __construct(
        private CurrentPerson $access,
        private PermissionCatalogue $catalogue,
        private AdminResponses $responses,
        private Factory $views,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        $this->access->token();
        $this->catalogue->askAll();
        $grid = $this->catalogue->grid();
        if ($grid instanceof Refusal) {
            return $this->responses->refusedPage($grid, 'listPermissions', 'Permissions');
        }
        $aside = [];
        foreach ($grid->keys() as $key) {
            $aside[$key] = new HtmlString('<a href="'.e($this->urls->route('admin.roles.holders', ['permissionKey' => $key])).'" data-testid="whoHasIt">Who has it</a>');
        }

        return new Response($this->views->make('admin.roles.permissions', ['grid' => $grid, 'aside' => $aside])->render());
    }
}
