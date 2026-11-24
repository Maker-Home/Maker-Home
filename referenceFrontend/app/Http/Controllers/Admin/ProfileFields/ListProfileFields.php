<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ProfileFields;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/profileFields`: the organization's own profile fields (docs/design.md MEM-13,
 * listProfileFields), by key and paged by the API's cursor, as a table that stacks on a phone. The list
 * is public, so anyone signed in reads it here, the fields only admins see included where the API gives
 * them; New field, Edit and Delete are drawn disabled for a person the API says does not manage fields.
 */
final readonly class ListProfileFields
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $cursor = FormInput::query($request, 'cursor');
        $fields = $this->api->listProfileFields($cursor);
        if ($fields instanceof Refusal) {
            return $this->pages->refusedPage($fields, 'listProfileFields', 'Profile fields');
        }

        return new Response($this->views->make('admin.profileFields.index', [
            'fields' => $fields,
            'cursor' => $cursor,
            'mayManage' => $this->access->holds(PermissionKey::MembersProfileFieldManage),
        ])->render());
    }
}
