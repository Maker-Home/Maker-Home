<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\UnexpectedAnswer;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\FormInput;
use App\Support\Admin\Roles\UnreadableAnswer;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/roles/permissions/{permissionKey}`: who holds one permission, and through which roles
 * (docs/design.md PRM-8), a page at a time. An answer the page cannot read is shown as the refusal
 * `unexpected`, never as an error page.
 */
final readonly class ListPermissionHolders
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private Factory $views,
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
            $holders = $this->api->listPermissionHolders($permissionKey, FormInput::query($request, 'cursor'));
        } catch (UnexpectedAnswer $failure) {
            $holders = UnreadableAnswer::of($failure);
        }
        if ($holders instanceof Refusal) {
            return $this->answers->refusedPage($holders, 'listPermissionHolders', 'Who holds '.$permissionKey);
        }

        return new Response($this->views->make('admin.roles.holders', ['permissionKey' => $permissionKey, 'holders' => $holders])->render());
    }
}
