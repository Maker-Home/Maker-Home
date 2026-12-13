<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Roles;

use App\ApiClient\ApiClient;
use App\ApiClient\CreateRoleRequest;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RespondsWith;
use App\Support\Admin\Roles\RoleForm;
use App\Support\Admin\Roles\RoleNeeds;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/roles`: make a role (`createRole`, docs/design.md PRM-3, PRM-7), with the certifications it
 * needs where the form drew them ({@see RoleNeeds}), which asks for a reauthentication each time. A refusal sends the browser back to the form's own page, never to the page it was
 * opened over, so a form sent from a modal is drawn again in the modal (public/assets/modal.js).
 */
#[RespondsWith(PageReason::OtherAddress)]
final readonly class CreateRole
{
    /** The form's name on its page. */
    public const string FORM = 'role';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  On to the role, or back to the form.
     * @param  UrlGenerator  $urls  The role's page and the form's.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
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
        // A press of a line of pills with script off draws the form again, or opens its search, making nothing.
        $pills = $this->outcome->rowsChanged($request, self::FORM, $backTo);
        if ($pills !== null) {
            return $pills;
        }
        $made = $this->api->createRole(new CreateRoleRequest(
            FormInput::text($request, 'name'),
            RoleForm::permissions($request),
            RoleNeeds::sent($request),
        ));
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'createRole', self::FORM, $backTo, []);
        }

        return $this->outcome->to($this->urls->route('admin.roles.show', ['roleId' => $made->id]));
    }
}
