<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiClient;
use App\ApiClient\CreateRoleRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\Roles\RoleForm;
use App\Support\Admin\Roles\RoleNeeds;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/roles`: make a role (`createRole`, docs/design.md PRM-3, PRM-7), with the certifications it
 * needs where the form drew them ({@see RoleNeeds}), which asks for a reauthentication each time. A refusal sends the browser back to the form's own page, never to the page it was
 * opened over, so a form sent from a modal is drawn again in the modal (public/assets/modal.js).
 */
final readonly class CreateRole
{
    /** The form's name on its page. */
    public const string FORM = 'role';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  On to the role, or back to the form.
     * @param  AdminFeedback  $feedback  Keeps a fault found before the API is asked.
     * @param  UrlGenerator  $urls  The role's page and the form's.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
        private UrlGenerator $urls,
    ) {}

    /**
     * Make the role.
     *
     * @param  Request  $request  The form.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $backTo = $this->urls->route('admin.roles.new');
        $levels = RoleForm::levels($request);
        if ($levels instanceof ShownRefusal) {
            $this->feedback->refused($levels, self::FORM);
            $request->flashExcept(['_token']);

            return new RedirectResponse($backTo, 303);
        }
        $made = $this->api->createRole(new CreateRoleRequest(
            FormInput::text($request, 'name'),
            $levels,
            FormInput::values($request, RoleForm::APART),
            RoleNeeds::sent($request),
        ));
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'createRole', self::FORM, $backTo, []);
        }

        return $this->outcome->done($request, $this->urls->route('admin.roles.show', ['roleId' => $made->id]), 'The role was created.');
    }
}
