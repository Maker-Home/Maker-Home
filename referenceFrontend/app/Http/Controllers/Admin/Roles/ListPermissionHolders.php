<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\ApiClient\UnexpectedAnswer;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\PermissionCatalogue;
use App\Support\Admin\FormInput;
use App\Support\Admin\Roles\PermissionMeanings;
use App\Support\Admin\Roles\UnreadableResponse;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/roles/permissions/{permissionKey}`: who holds one permission, and through which roles
 * (docs/design.md PRM-8), a page at a time, with the permission named by its meaning in the catalogue,
 * or by its key where the catalogue cannot be read. An answer the page cannot read is shown as the refusal
 * `unexpected`, never as an error page.
 */
final readonly class ListPermissionHolders
{
    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $responses  The page when the API refuses.
     * @param  Factory  $views  Blade.
     * @param  PermissionCatalogue  $catalogue  What the permission lets a person do.
     */
    public function __construct(
        private ApiPool $pool,
        private AdminResponses $responses,
        private Factory $views,
        private PermissionCatalogue $catalogue,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the list's cursor in its query.
     * @param  string  $permissionKey  The permission's key.
     */
    public function __invoke(Request $request, string $permissionKey): Response
    {
        try {
            $holders = $this->pool->listPermissionHolders($permissionKey, FormInput::query($request, 'cursor'), returnTotalSize: true)->answer();
        } catch (UnexpectedAnswer $failure) {
            $holders = UnreadableResponse::of($failure);
        }
        if ($holders instanceof Refusal) {
            return $this->responses->refusedPage($holders, 'listPermissionHolders', 'Who has this permission');
        }

        return new Response($this->views->make('admin.roles.holders', [
            'permissionKey' => $permissionKey,
            'meaning' => PermissionMeanings::of($this->catalogue->all())[$permissionKey] ?? null,
            'holders' => $holders,
        ])->render());
    }
}
